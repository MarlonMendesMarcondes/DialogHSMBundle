<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PointBundle\Model\PointModel;
use Mautic\WebhookBundle\Model\WebhookModel;
use MauticPlugin\DialogHSMBundle\DialogHSMEvents;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumberRepository;
use MauticPlugin\DialogHSMBundle\Event\WebhookMessageFailedEvent;
use MauticPlugin\DialogHSMBundle\Exception\WebhookRetryLaterException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class WebhookProcessor
{
    private const REPLIED_CACHE_TTL    = 86_400;

    /** Depois de o número ganhar token, a URL antiga ainda vale por este tempo (reentregas já agendadas pela 360dialog). */
    public const WEBHOOK_LEGACY_GRACE = 'PT24H';

    /** Teto de eventos (status + mensagens) por corpo de webhook: a 360dialog manda poucos por vez. */
    public const MAX_EVENTS_PER_BODY = 1000;
    private const REPLIED_CACHE_PREFIX = 'dialoghsm:replied:';

    private ?\Redis $redis = null;

    public function __construct(
        private readonly WhatsAppNumberRepository $numberRepository,
        private readonly MessageLogRepository $logRepository,
        private readonly EntityManagerInterface $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LeadModel $leadModel,
        private readonly LeadEventLogWriter $eventLogWriter,
        private readonly PointModel $pointModel,
        private readonly RedisContactCache $contactCache,
        private readonly RealTimeExecutioner $realTimeExecutioner,
        private readonly ContactTracker $contactTracker,
        private readonly LoggerInterface $logger,
        private readonly WebhookModel $webhookModel,
        private readonly string $redisDsn = '',
        private readonly ?\Redis $redisOverride = null,
    ) {}

    /**
     * @param array<mixed> $payload
     *
     * @param string|null $token segredo do número que vem na URL; null = URL antiga, sem token
     *
     * @return int 200 em sucesso, 404 se o número não existir ou o token não conferir, 413 com eventos demais
     */
    public function process(string $phoneNumber, array $payload, ?string $token = null): int
    {
        $number = $this->numberRepository->findByPhoneNumber($phoneNumber);
        if (!$number) {
            return 404;
        }

        // Mesma resposta de número inexistente: quem tenta adivinhar o token não aprende nada.
        if (!$this->isAuthorized($number, $token)) {
            $this->logger->warning('DialogHSM: webhook recusado (token ausente ou inválido)', [
                'phone'      => $phoneNumber,
                'with_token' => null !== $token,
            ]);

            return 404;
        }

        $events = 0;
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $events += count($change['value']['statuses'] ?? []) + count($change['value']['messages'] ?? []);
            }
        }
        if ($events > self::MAX_EVENTS_PER_BODY) {
            $this->logger->warning('DialogHSM: webhook com eventos demais recusado', ['phone' => $phoneNumber, 'events' => $events]);

            return 413;
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['statuses'] ?? [] as $statusData) {
                    $this->processStatus($statusData);
                }
                foreach ($change['value']['messages'] ?? [] as $messageData) {
                    $this->processInbound($messageData);
                }
            }
        }

        return 200;
    }

    /**
     * Número com token: só a URL com o token certo, ou a URL antiga dentro do prazo de transição.
     * Número sem token (ainda não registrado de novo na 360dialog): a URL antiga, como antes.
     */
    private function isAuthorized(WhatsAppNumber $number, ?string $token): bool
    {
        $expected = $number->getWebhookToken();

        if (null !== $token) {
            return null !== $expected && hash_equals($expected, $token);
        }

        if (null === $expected) {
            return true;
        }

        $since = $number->getWebhookTokenDate();

        return null !== $since
            && \DateTimeImmutable::createFromInterface($since)->add(new \DateInterval(self::WEBHOOK_LEGACY_GRACE)) > new \DateTimeImmutable();
    }

    /**
     * @param array<string, mixed> $statusData
     */
    private function processStatus(array $statusData): void
    {
        $wamid  = $statusData['id'] ?? '';
        $status = $statusData['status'] ?? '';

        $allowed = [
            MessageLog::STATUS_SENT,
            MessageLog::STATUS_DELIVERED,
            MessageLog::STATUS_READ,
            MessageLog::STATUS_FAILED,
        ];
        if (!$wamid || !in_array($status, $allowed, true)) {
            return;
        }

        $log = $this->logRepository->findByWamid($wamid);
        if (!$log) {
            return;
        }

        if (in_array($status, [MessageLog::STATUS_DELIVERED, MessageLog::STATUS_READ], true) && $this->isActionStillBeingExecuted($log)) {
            throw new WebhookRetryLaterException(sprintf('Ação de campanha do contato #%d ainda em execução — webhook %s reentregue depois.', (int) $log->getLeadId(), $status));
        }

        if (!$this->claimTransition($log, $status)) {
            return;
        }

        // read sem delivered registrado (a Meta não garante a ordem dos webhooks, e o delivered
        // que chega depois do read é rejeitado pela transição): ler implica ter recebido, então
        // a entrega é registrada junto — senão o nó "Entregue" nunca dispara para quem leu.
        // O status anterior também é checado: logs antigos podem estar 'delivered' sem date_delivered.
        $impliedDelivered = MessageLog::STATUS_READ === $status
            && MessageLog::STATUS_DELIVERED !== $log->getStatus()
            && null === $log->getDateDelivered();

        $log->setStatus($status);

        $now = new \DateTime();
        if (MessageLog::STATUS_DELIVERED === $status) {
            $log->setDateDelivered($now);
        } elseif (MessageLog::STATUS_READ === $status) {
            $log->setDateRead($now);
            if ($impliedDelivered) {
                $log->setDateDelivered($now);
            }
        } elseif (MessageLog::STATUS_FAILED === $status) {
            // failed via webhook = rejeição da Meta (ex: janela 24h, número inválido).
            // Distinto de failed por erro de API (que não tem webhookErrorCode).
            $errors = $statusData['errors'] ?? [];
            if (!empty($errors)) {
                $first = $errors[0];
                $log->setWebhookErrorCode((int) ($first['code'] ?? 0) ?: null);
                $log->setErrorMessage($first['title'] ?? null);
            }
        }

        $this->em->persist($log);
        $this->em->flush();

        $eventDate = match ($status) {
            MessageLog::STATUS_DELIVERED => $log->getDateDelivered() ?? $now,
            MessageLog::STATUS_READ      => $log->getDateRead()      ?? $now,
            // Para "sent": usa date_sent gravado pelo worker no momento exato do API call.
            // Garante que "Enviada" sempre precede "Entregue" no timeline, independente de
            // quando o campaign_lead_event_log.date_triggered foi commitado.
            MessageLog::STATUS_SENT      => $log->getDateSent() ?? $now,
            default                      => $log->getDateSent() ?? $now,
        };

        try {
            // Garante que "sent" sempre precede "delivered"/"read" no timeline,
            // mesmo quando o webhook "sent" da 360dialog chega depois ou não chega.
            if (in_array($status, [MessageLog::STATUS_DELIVERED, MessageLog::STATUS_READ], true)) {
                $this->eventLogWriter->write($log, MessageLog::STATUS_SENT, $log->getDateSent() ?? $now);
            }
            if ($impliedDelivered) {
                $this->eventLogWriter->write($log, MessageLog::STATUS_DELIVERED, $now);
            }
            $this->eventLogWriter->write($log, $status, $eventDate);
        } catch (\Throwable) {
            // falha silenciosa — não interrompe o fluxo do webhook
        }

        $this->updateCampaignActionMetadata($log);
        $this->updateLeadStatus($log, $status);
        $this->triggerPointAction($log, $status);

        if (MessageLog::STATUS_DELIVERED === $status || $impliedDelivered) {
            $this->triggerCampaignDecision($log, 'dialoghsm.decision_delivered');
        }

        if (MessageLog::STATUS_READ === $status) {
            $this->triggerCampaignDecision($log, 'dialoghsm.decision_read');
        }

        if (MessageLog::STATUS_FAILED === $status) {
            // Se a marcação falhasse com exceção, o webhook voltaria 503 e o retry seria
            // rejeitado pela transição failed→failed: a marca e o webhook do Mautic "failed"
            // nunca aconteceriam. O status já está gravado; a marcação é complementar.
            try {
                $this->dispatcher->dispatch(new WebhookMessageFailedEvent($log));
            } catch (\Throwable $e) {
                $this->logger->error('DialogHSM: falha ao marcar a falha na ação da campanha', [
                    'logId' => $log->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $webhookEventKey = match ($status) {
            MessageLog::STATUS_SENT      => DialogHSMEvents::WEBHOOK_MESSAGE_SENT,
            MessageLog::STATUS_DELIVERED => DialogHSMEvents::WEBHOOK_MESSAGE_DELIVERED,
            MessageLog::STATUS_READ      => DialogHSMEvents::WEBHOOK_MESSAGE_READ,
            MessageLog::STATUS_FAILED    => DialogHSMEvents::WEBHOOK_MESSAGE_FAILED,
            default                      => null,
        };
        if ($impliedDelivered) {
            $this->queueMessageWebhook(DialogHSMEvents::WEBHOOK_MESSAGE_DELIVERED, $log);
        }

        if (null !== $webhookEventKey) {
            $this->queueMessageWebhook($webhookEventKey, $log);
        }
    }

    private function updateLeadStatus(MessageLog $log, string $status): void
    {
        $leadId = $log->getLeadId();
        if (!$leadId) {
            return;
        }

        try {
            // dialoghsm_status reflete o envio mais recente do contato: um webhook atrasado de
            // um envio antigo (ex.: read de dias atrás) não pode sobrescrever o status atual.
            if (null !== $log->getId() && null !== $log->getDateSent()
                && $this->logRepository->hasNewerSendForLead($leadId, $log->getId(), $log->getDateSent())) {
                return;
            }

            $lead = $this->leadModel->getEntity($leadId);
            if (null === $lead) {
                return;
            }

            if (MessageLog::STATUS_FAILED === $status) {
                $code         = $log->getWebhookErrorCode();
                $message      = $log->getErrorMessage() ?? '';
                $lastResponse = $code ? "[Meta {$code}] {$message}" : $message;

                $this->leadModel->setFieldValues($lead, [
                    'dialoghsm_status'          => 'failed_meta',
                    'dialoghsm_last_response'   => mb_substr($lastResponse, 0, 255),
                    'dialoghsm_meta_error_code' => $code,
                ]);
            } else {
                // sent, delivered, read — valor do select coincide com o status do webhook
                $this->leadModel->setFieldValues($lead, [
                    'dialoghsm_status' => $status,
                ]);
            }

            $this->leadModel->saveEntity($lead);
        } catch (\Throwable) {
            // falha silenciosa — não interrompe o fluxo do webhook
        }
    }

    private function updateCampaignActionMetadata(MessageLog $log): void
    {
        if ($log->getCampaignEventId() === null || $log->getLeadId() === null) {
            return;
        }

        try {
            $conn = $this->em->getConnection();
            $row  = $conn->fetchAssociative(
                // A ação HSM é concluída (is_scheduled=0) ao entregar a mensagem à fila, antes
                // do webhook chegar — filtrar por is_scheduled=1 não acharia o log. A execução
                // certa é a mais recente iniciada até o envio: um webhook atrasado de um envio
                // antigo não pode sobrescrever a metadata de uma rotação nova do contato.
                'SELECT id, metadata FROM campaign_lead_event_log
                 WHERE event_id = :eventId AND lead_id = :leadId
                   AND (date_triggered IS NULL OR date_triggered <= :sentAt)
                 ORDER BY id DESC LIMIT 1',
                [
                    'eventId' => $log->getCampaignEventId(),
                    'leadId'  => $log->getLeadId(),
                    'sentAt'  => self::utcString($log->getDateSent() ?? new \DateTime()),
                ]
            );

            if (!$row) {
                return;
            }

            $fmtUtc   = static fn (?\DateTimeInterface $dt): ?string => $dt === null ? null :
                \DateTime::createFromInterface($dt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $existing = CampaignLogMetadata::decode($row['metadata']);
            $existing['whatsapp'] = array_filter([
                'template_name' => $log->getTemplateName(),
                'sender_name'   => $log->getSenderName(),
                'phone_number'  => $log->getPhoneNumber(),
                'status'        => $log->getStatus(),
                'date_sent'     => $fmtUtc($log->getDateSent()),
                'error_message' => $log->getErrorMessage(),
            ], static fn ($v) => $v !== null && $v !== '');

            $conn->update('campaign_lead_event_log', ['metadata' => CampaignLogMetadata::encode($existing)], ['id' => $row['id']]);
        } catch (\Throwable) {
            // falha silenciosa — não interrompe o fluxo do webhook
        }
    }

    private static function utcString(\DateTimeInterface $date): string
    {
        return \DateTime::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function triggerPointAction(MessageLog $log, string $status): void
    {
        $actionMap = [
            MessageLog::STATUS_READ => 'dialoghsm.message_read',
        ];

        $pointAction = $actionMap[$status] ?? null;
        if (null === $pointAction) {
            return;
        }

        $leadId = $log->getLeadId();
        if (!$leadId) {
            return;
        }

        try {
            $lead = $this->leadModel->getEntity($leadId);
            if (null === $lead) {
                return;
            }

            $this->pointModel->triggerAction($pointAction, null, null, $lead, true);
        } catch (\Throwable) {
            // falha silenciosa — não interrompe o fluxo do webhook
        }
    }

    /**
     * Avança contatos parados no nó de decisão de campanha "Leu mensagem" / "Respondeu mensagem".
     * O RealTimeExecutioner resolve o contato pelo ContactTracker, que numa requisição normal
     * vem do cookie — aqui o webhook é server-to-server. Contato de sistema em vez de
     * setTrackedContact: numa requisição anônima este criava device com o User-Agent da
     * 360dialog, cookies de rastreamento e disparava CURRENT_LEAD_CHANGED, que reatribui
     * page_hits/asset_downloads de um contato para outro quando o payload traz vários.
     */
    private function triggerCampaignDecision(MessageLog $log, string $decisionKey): void
    {
        if (null === $log->getCampaignEventId() || null === $log->getLeadId()) {
            return;
        }

        try {
            $lead = $this->leadModel->getEntity($log->getLeadId());
            if (null === $lead) {
                return;
            }

            $this->contactTracker->setSystemContact($lead);
            $this->realTimeExecutioner->execute($decisionKey, $log, 'whatsapp', null);
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: falha ao avançar decisão de campanha', [
                'decisionKey' => $decisionKey,
                'logId'       => $log->getId(),
                'error'       => $e->getMessage(),
            ]);
        } finally {
            // Não vaza para o próximo status do mesmo payload (outro contato)
            $this->contactTracker->setSystemContact(null);
        }
    }

    /**
     * @param array<string, mixed> $messageData
     */
    private function processInbound(array $messageData): void
    {
        $from = $messageData['from'] ?? '';
        if (!$from) {
            return;
        }

        // Aceitar somente texto e botão — ignorar audio, imagem, sticker, recibo etc.
        $type = $messageData['type'] ?? '';
        if (!in_array($type, ['text', 'button'], true)) {
            return;
        }

        $contextId    = $messageData['context']['id'] ?? null;
        $inboundWamid = $messageData['id'] ?? '';
        $receivedAt   = isset($messageData['timestamp'])
            ? (new \DateTime())->setTimestamp((int) $messageData['timestamp'])
            : new \DateTime();

        try {
            // Idempotência de wamid de entrada — bloqueia retries da 360dialog antes do DB
            if ($inboundWamid) {
                $redis = $this->getRedis();
                if ($redis !== null) {
                    if (false !== $redis->get('dialoghsm:inbound:'.$inboundWamid)) {
                        return;
                    }
                }
            }

            // Scenario A: resposta direta ao HSM — correlação precisa via wamid.
            // null = o context.id não é de um HSM (ex.: o contato citou uma mensagem do
            // atendente no Chatwoot): segue como texto livre em vez de descartar a resposta.
            $persisted = null !== $contextId ? $this->processInboundDirect($from, $contextId, $type) : null;
            // Scenario B: texto livre — correlação por telefone + janela de 24h
            $persisted ??= $this->processInboundFreeText($from, $receivedAt, $type);

            // Clique em quick-reply button: distinto da resposta genérica acima.
            // A Meta contabiliza clique de botão separadamente de "respondeu" —
            // todo clique gera uma resposta, mas nem toda resposta é um clique.
            if ('button' === $type && null !== $contextId) {
                $this->processButtonClick($contextId, $messageData, $receivedAt);
            }

            if ($persisted && $inboundWamid) {
                $redis = $this->getRedis();
                if ($redis !== null) {
                    $redis->setEx('dialoghsm:inbound:'.$inboundWamid, 3600, '1');
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: processInbound falhou', [
                'from'      => $from,
                'type'      => $type,
                'contextId' => $contextId,
                'error'     => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]);

            // Banco indisponível é transitório: propaga para o controller responder 503 e a
            // 360dialog reentregar (como já acontece com os status). Com 200 a resposta se
            // perdia. Outros erros seguem engolidos para não gerar reentrega sem fim.
            if ($e instanceof \Doctrine\DBAL\Exception || $e instanceof \Doctrine\ORM\Exception\ORMException) {
                throw $e;
            }
        }
    }

    /**
     * Scenario A: context.id presente — localiza o MessageLog exato pelo wamid do HSM original.
     * Cache key usa o contextId para não bloquear respostas a outros HSMs do mesmo contato.
     */
    /**
     * @return bool|null null quando o context.id não é de nenhum HSM registrado
     */
    private function processInboundDirect(string $from, string $contextId, string $type = 'text'): ?bool
    {
        $redis    = $this->getRedis();
        $cacheKey = self::REPLIED_CACHE_PREFIX . $contextId;

        if ($redis !== null && false !== $redis->get($cacheKey)) {
            return false;
        }

        $log = $this->logRepository->findByWamid($contextId);
        if (null === $log) {
            return null;
        }

        if (null === $log->getLeadId()) {
            return false;
        }

        if ($log->getDateReplied() !== null) {
            return false; // idempotência via DB
        }

        $lead = $this->leadModel->getEntity($log->getLeadId());
        if (null === $lead) {
            return false;
        }

        $now = new \DateTime();
        $this->persistReply($log, $lead, $from, $now, $type);

        if ($redis !== null) {
            $redis->setEx($cacheKey, self::REPLIED_CACHE_TTL, '1');
        }

        // Sincroniza o Hash do celular para bloquear duplicações via Scenario B
        foreach ($this->getBRPhoneCandidates($from) as $candidate) {
            $this->contactCache->markReplied($candidate);
        }

        return true;
    }

    /**
     * Scenario B: sem context.id — fast path via Hash Redis (phone → wamid gravado no envio),
     * com fallback para consulta DB quando Redis indisponível, chave expirou ou wamid stale.
     *
     * isReplied NÃO é usado como guard inicial: evita bloqueio falso quando a resposta
     * chega antes do setLastSent do próximo HSM (race entre worker e webhook).
     * A idempotência é garantida por date_replied IS NULL na query e pelo check explícito.
     */
    private function processInboundFreeText(string $from, \DateTimeInterface $receivedAt, string $type = 'text'): bool
    {
        // Fast path: Redis tem o wamid do último HSM → lookup indexado, sem query complexa.
        // Tenta também com o número normalizado (BR: 12→13 dígitos, adiciona o 9º dígito).
        $fromCandidates  = $this->getBRPhoneCandidates($from);
        $cachedWamid     = null;
        $effectiveFrom   = $from;
        foreach ($fromCandidates as $candidate) {
            $wamid = $this->contactCache->getLastWamid($candidate);
            if ($wamid !== null) {
                $cachedWamid   = $wamid;
                $effectiveFrom = $candidate;
                break;
            }
        }
        $from = $effectiveFrom;
        if ($cachedWamid !== null) {
            $log = $this->logRepository->findByWamid($cachedWamid);

            if ($log === null) {
                // wamid no Redis não encontrado no DB (stale ou race condition) — tenta fallback DB
                $this->logger->warning('DialogHSM: Scenario B fast-path: wamid Redis não encontrado no DB, caindo no fallback', [
                    'from'        => $from,
                    'cachedWamid' => $cachedWamid,
                ]);
            } elseif ($log->getLeadId() === null) {
                $this->logger->warning('DialogHSM: Scenario B fast-path: log sem lead_id', [
                    'from'        => $from,
                    'cachedWamid' => $cachedWamid,
                    'logId'       => $log->getId(),
                ]);

                return false;
            } elseif ($log->getDateReplied() !== null) {
                $this->logger->info('DialogHSM: Scenario B fast-path: já respondido (idempotência)', [
                    'from'        => $from,
                    'cachedWamid' => $cachedWamid,
                    'dateReplied' => $log->getDateReplied()->format('Y-m-d H:i:s'),
                ]);

                return false;
            } else {
                $lead = $this->leadModel->getEntity($log->getLeadId());
                if ($lead === null) {
                    $this->logger->warning('DialogHSM: Scenario B fast-path: lead não encontrado', [
                        'from'   => $from,
                        'leadId' => $log->getLeadId(),
                    ]);

                    return false;
                }

                $this->logger->info('DialogHSM: Scenario B fast-path: reply registrado via Redis', [
                    'from'        => $from,
                    'cachedWamid' => $cachedWamid,
                    'leadId'      => $lead->getId(),
                ]);
                $this->persistReply($log, $lead, $from, new \DateTime(), $type);
                $this->contactCache->markReplied($from);

                return true;
            }
        } else {
            $this->logger->info('DialogHSM: Scenario B: Redis sem wamid para o contato, usando fallback DB', [
                'from' => $from,
            ]);
        }

        // Fallback DB: Redis indisponível, chave expirou ou wamid stale (log não encontrado acima).
        // isReplied guarda apenas este caminho (mais caro) — não o fast path acima.
        if ($this->contactCache->isReplied($from)) {
            $this->logger->info('DialogHSM: Scenario B fallback DB: contato já marcado como respondido no Redis', [
                'from' => $from,
            ]);

            return false;
        }

        $lead = $this->findLeadByMobile($from);
        if (null === $lead) {
            $this->logger->warning('DialogHSM: Scenario B fallback DB: lead não encontrado pelo mobile', [
                'from' => $from,
            ]);

            return false;
        }

        $since = (new \DateTime())->modify('-24 hours');
        $log   = $this->logRepository->findMostRecentForLead((int) $lead->getId(), $since);
        if (null === $log) {
            $this->logger->warning('DialogHSM: Scenario B fallback DB: nenhum HSM recente encontrado para o lead', [
                'from'   => $from,
                'leadId' => $lead->getId(),
                'since'  => $since->format('Y-m-d H:i:s'),
            ]);

            return false;
        }

        $this->logger->info('DialogHSM: Scenario B fallback DB: reply registrado via DB', [
            'from'   => $from,
            'wamid'  => $log->getWamid(),
            'leadId' => $lead->getId(),
        ]);
        $this->persistReply($log, $lead, $from, new \DateTime(), $type);
        foreach ($this->getBRPhoneCandidates($from) as $candidate) {
            $this->contactCache->markReplied($candidate);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $messageData
     */
    private function processButtonClick(string $contextId, array $messageData, \DateTimeInterface $receivedAt): void
    {
        $buttonPayload = $messageData['button']['payload'] ?? $messageData['button']['text'] ?? null;
        if (null === $buttonPayload || '' === $buttonPayload) {
            return;
        }

        $log = $this->logRepository->findByWamid($contextId);
        if (null === $log || null === $log->getLeadId() || null !== $log->getDateButtonClicked()) {
            return; // não encontrado, sem lead, ou já registrado (idempotência)
        }

        $buttonPayload = mb_substr($buttonPayload, 0, 255);

        $log->setButtonPayload($buttonPayload);
        $log->setDateButtonClicked(\DateTime::createFromInterface($receivedAt));
        $this->em->persist($log);
        $this->em->flush();

        try {
            $this->eventLogWriter->writeButtonClick($log, $buttonPayload, $receivedAt);
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: falha ao registrar clique de botão', [
                'logId' => $log->getId(),
                'error' => $e->getMessage(),
            ]);
        }

        $this->triggerCampaignDecision($log, 'dialoghsm.decision_button_clicked');
        $this->queueMessageWebhook(DialogHSMEvents::WEBHOOK_MESSAGE_BUTTON_CLICKED, $log);
    }

    private function persistReply(MessageLog $log, Lead $lead, string $from, \DateTime $now, string $type = 'text'): void
    {
        // Outra requisição já registrou a resposta deste envio: nada a fazer
        if (null !== $log->getId() && !$this->logRepository->claimReply($log->getId(), $now)) {
            return;
        }

        $log->setDateReplied($now);
        $this->em->persist($log);
        $this->em->flush();

        // Operações pós-flush não devem impedir que markReplied seja chamado pelos callers.
        // Se qualquer uma falhar (ex.: triggerAction lança, LiteSpeed timeout mata o processo
        // antes do retorno), o Redis ficaria com replied=0 mesmo com date_replied já no MySQL.
        try {
            $this->pointModel->triggerAction('dialoghsm.message_replied', null, null, $lead, true);
            $this->eventLogWriter->writeReply($lead, $from, $now, $log, $type);
            $this->leadModel->setFieldValues($lead, ['dialoghsm_last_reply' => $now->format('Y-m-d H:i:s')]);
            $this->leadModel->saveEntity($lead);
        } catch (\Throwable $e) {
            // O próprio logger pode falhar (ex.: permissão de arquivo no servidor) — nunca deixar
            // isso escapar e abortar o restante do método (campaign decision + webhook nativo).
            try {
                $this->logger->error('DialogHSM: persistReply side-effects failed after flush', [
                    'from'    => $from,
                    'logId'   => $log->getId(),
                    'message' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // sem log disponível — segue o fluxo mesmo assim
            }
        }

        $this->triggerCampaignDecision($log, 'dialoghsm.decision_replied');
        $this->queueMessageWebhook(DialogHSMEvents::WEBHOOK_MESSAGE_REPLIED, $log);
    }

    /**
     * Enfileira o payload de webhook nativo do Mautic (WebhookBundle) para o tipo de
     * evento informado. Construído manualmente a partir dos getters de MessageLog em vez
     * de passar a entidade direto — MessageLog não tem anotações JMS/API de serialização,
     * então repassá-la ao serializer do WebhookModel resultaria em payload vazio ou quebrado.
     */
    private function queueMessageWebhook(string $eventKey, MessageLog $log): void
    {
        // Enriquecimento com email/custom fields é best-effort: uma falha aqui (lead sem
        // custom fields carregados, etc.) não pode impedir o disparo dos campos básicos.
        try {
            [$email, $customFields] = $this->getLeadEmailAndCustomFields($log->getLeadId());
        } catch (\Throwable $e) {
            $email        = null;
            $customFields = [];
            $this->logger->warning('DialogHSM: falha ao enriquecer webhook com dados do lead', [
                'leadId' => $log->getLeadId(),
                'error'  => $e->getMessage(),
            ]);
        }

        try {
            $this->webhookModel->queueWebhooksByType($eventKey, array_filter([
                'leadId'            => $log->getLeadId(),
                'email'             => $email,
                'customFields'      => $customFields,
                'campaignId'        => $log->getCampaignId(),
                'phoneNumber'       => $log->getPhoneNumber(),
                'senderName'        => $log->getSenderName(),
                'templateName'      => $log->getTemplateName(),
                'status'            => $log->getStatus(),
                'buttonPayload'     => $log->getButtonPayload(),
                'errorMessage'      => $log->getErrorMessage(),
                'webhookErrorCode'  => $log->getWebhookErrorCode(),
                'dateSent'          => $this->formatUtc($log->getDateSent()),
                'dateDelivered'     => $this->formatUtc($log->getDateDelivered()),
                'dateRead'          => $this->formatUtc($log->getDateRead()),
                'dateReplied'       => $this->formatUtc($log->getDateReplied()),
                'dateButtonClicked' => $this->formatUtc($log->getDateButtonClicked()),
            ], static fn ($v) => null !== $v && '' !== $v && [] !== $v));
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: falha ao enfileirar webhook nativo', [
                'eventKey' => $eventKey,
                'logId'    => $log->getId(),
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    private function getLeadEmailAndCustomFields(?int $leadId): array
    {
        if (null === $leadId) {
            return [null, []];
        }

        $lead = $this->leadModel->getEntity($leadId);
        if (null === $lead) {
            return [null, []];
        }

        $lead->setFields($this->leadModel->getRepository()->getFieldValues($leadId));

        $customFields = $lead->getProfileFields();
        unset($customFields['id']);

        return [$lead->getEmail(), $customFields];
    }

    private function formatUtc(?\DateTimeInterface $dt): ?string
    {
        return null === $dt ? null :
            \DateTime::createFromInterface($dt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function getRedis(): ?\Redis
    {
        if ($this->redisOverride !== null) {
            return $this->redisOverride;
        }

        if ($this->redis !== null) {
            try {
                $this->redis->ping();

                return $this->redis;
            } catch (\Throwable) {
                $this->redis = null;
            }
        }

        if ('' === $this->redisDsn || !str_starts_with($this->redisDsn, 'redis')) {
            return null;
        }

        try {
            $parsed = parse_url($this->redisDsn);
            $host   = $parsed['host'] ?? 'localhost';
            $port   = (int) ($parsed['port'] ?? 6379);
            $db     = isset($parsed['path']) ? (int) ltrim($parsed['path'], '/') : 0;

            $r = new \Redis();
            $r->connect($host, $port, 1.0);
            // Senha do DSN (redis://usuario:senha@host ou redis://senha@host, como o transporte Redis
            // do Symfony). Sem isso, num Redis com senha todo comando falhava e o fail-open
            // desligava o recurso em silêncio.
            $pass = ($parsed['pass'] ?? '') !== '' ? $parsed['pass'] : ($parsed['user'] ?? null);
            if (null !== $pass && '' !== $pass) {
                $r->auth(isset($parsed['pass']) && '' !== ($parsed['user'] ?? '') ? [rawurldecode($parsed['user']), rawurldecode($pass)] : rawurldecode($pass));
            }
            if ($db > 0) {
                $r->select($db);
            }
            $this->redis = $r;
        } catch (\Throwable) {
            return null;
        }

        return $this->redis;
    }

    private function findLeadByMobile(string $phone): ?Lead
    {
        /** @var LeadRepository $repo */
        $repo = $this->em->getRepository(Lead::class);

        foreach ($this->getBRPhoneCandidates($phone) as $candidate) {
            $results = $repo->getLeadsByFieldValue('mobile', $candidate);
            if (!empty($results)) {
                return reset($results);
            }
        }

        return null;
    }

    /**
     * Retorna variações do número para lidar com o 9º dígito brasileiro e com o
     * campo `mobile` do lead tendo sido cadastrado sem o código de país.
     * A 360dialog envia números no formato antigo (12 dígitos: 55+DDD+8 dígitos),
     * mas o Mautic pode ter gravado no formato novo (13 dígitos: 55+DDD+9+8 dígitos)
     * — ou até sem o "55" na frente (import/cadastro manual sem o +55).
     *
     * Não escreve nada no lead — só gera candidatos adicionais pra busca em
     * `findLeadByMobile()` e nas chaves do cache Redis, de forma isolada.
     *
     * TODO(2026-07-09): assume Brasil-only de propósito (só ativa quando o número já começa com "55"). Ver Roadmap "Generalizar normalização de telefone para além do Brasil" antes de atender clientes fora do Brasil.
     *
     * @return string[]
     */
    private function getBRPhoneCandidates(string $phone): array
    {
        $clean      = ltrim($phone, '+');
        $candidates = [$clean, '+' . $clean];

        if (!str_starts_with($clean, '55')) {
            return array_unique($candidates);
        }

        // BR 12→13: adiciona o 9 após o DDD (ex: 554499067833 → 5544999067833)
        if (12 === strlen($clean)) {
            $with9 = '55' . substr($clean, 2, 2) . '9' . substr($clean, 4);
            $candidates[] = $with9;
            $candidates[] = '+' . $with9;
        }

        // BR 13→12: remove o 9 após o DDD (ex: 5544999067833 → 554499067833)
        if (13 === strlen($clean)) {
            $without9 = '55' . substr($clean, 2, 2) . substr($clean, 5);
            $candidates[] = $without9;
            $candidates[] = '+' . $without9;
        }

        // Sem código de país — cobre lead.mobile salvo como "44988291870" em vez de
        // "+5544988291870". Gera as duas variações do 9º dígito também, pois não
        // sabemos em qual formato o contato foi cadastrado.
        if (in_array(strlen($clean), [12, 13], true)) {
            $bare = substr($clean, 2);
            $candidates[] = $bare;

            if (11 === strlen($bare)) {
                $candidates[] = substr($bare, 0, 2) . substr($bare, 3);
            } elseif (10 === strlen($bare)) {
                $candidates[] = substr($bare, 0, 2) . '9' . substr($bare, 2);
            }
        }

        return array_unique($candidates);
    }

    /**
     * Em ação agendada (campanha com data/intervalo), o core só grava o log da ação como
     * executado (is_scheduled=0) no fim do lote do trigger. Um delivered/read que chega antes
     * disso não acha a ação para o nó de decisão "Entregue"/"Leu" e a decisão se perde — o
     * contato seguia pelo "não" mesmo tendo lido. Nesse caso o webhook é adiado (503), antes de
     * gravar qualquer coisa.
     *
     * Só adia com a ação vencida e a campanha ativa: o trigger vai concluí-la no próximo cron.
     * Log antigo travado em campanha desativada não adia (seria reentrega sem fim).
     */
    private function isActionStillBeingExecuted(MessageLog $log): bool
    {
        if (null === $log->getCampaignEventId() || null === $log->getLeadId()) {
            return false;
        }

        $prefix = defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '';

        try {
            $pending = $this->em->getConnection()->fetchOne(
                "SELECT 1 FROM `{$prefix}campaign_lead_event_log` cle
                 INNER JOIN `{$prefix}campaigns` c ON c.id = cle.campaign_id
                 WHERE cle.event_id = :eventId AND cle.lead_id = :leadId
                   AND cle.is_scheduled = 1 AND cle.trigger_date <= UTC_TIMESTAMP()
                   AND c.is_published = 1 AND c.deleted IS NULL
                   AND (c.publish_down IS NULL OR c.publish_down > UTC_TIMESTAMP())
                 LIMIT 1",
                ['eventId' => $log->getCampaignEventId(), 'leadId' => $log->getLeadId()]
            );
        } catch (\Throwable) {
            return false; // sem como checar: segue o fluxo normal, como antes
        }

        return false !== $pending;
    }

    /**
     * Valida e reserva a transição no banco antes de qualquer efeito colateral. Se outra
     * requisição mudou o status no meio, revalida com o status atual (ex.: delivered e read
     * do mesmo wamid em paralelo: os dois precisam passar, em ordem).
     *
     * Log sem id (não persistido) não tem concorrência possível: só valida.
     */
    private function claimTransition(MessageLog $log, string $new): bool
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $current = $log->getStatus();
            if (!$this->isValidTransition($current, $new)) {
                return false;
            }

            if (null === $log->getId() || $this->logRepository->claimStatusTransition($log->getId(), $current, $new)) {
                return true;
            }

            $fresh = $this->logRepository->fetchStatus($log->getId());
            if (null === $fresh) {
                return false;
            }
            $log->setStatus($fresh);
        }

        return false;
    }

    private function isValidTransition(?string $current, string $new): bool
    {
        $pending = MessageLog::STATUS_PENDING_WEBHOOK;

        return match ($new) {
            MessageLog::STATUS_SENT      => $current === $pending,
            MessageLog::STATUS_DELIVERED => in_array($current, [$pending, MessageLog::STATUS_SENT], true),
            MessageLog::STATUS_READ      => in_array($current, [$pending, MessageLog::STATUS_SENT, MessageLog::STATUS_DELIVERED], true),
            MessageLog::STATUS_FAILED    => in_array($current, [$pending, MessageLog::STATUS_SENT, MessageLog::STATUS_QUEUED], true),
            default                      => false,
        };
    }
}
