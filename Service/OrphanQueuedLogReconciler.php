<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Integration\DialogHSMIntegration;
use MauticPlugin\DialogHSMBundle\MessageHandler\SendWhatsAppMessageHandler;
use Psr\Log\LoggerInterface;

/**
 * Log "queued" cuja mensagem sumiu do RabbitMQ antes de chegar ao worker: sem isso ele fica
 * "Na fila" para sempre e segura a opção "Desativar a campanha ao terminar o envio".
 *
 * A idade do log não basta: um disparo grande no batch em horário comercial passa dias na fila
 * com a campanha ativa. O critério é a ação da campanha estar parada — nenhum log dela criado ou
 * atualizado (envio, falha, descarte) há mais de inactive_campaign_max_days + QUIET_MARGIN_DAYS.
 * Até lá, qualquer mensagem retida por campanha desativada já teria sido descartada pelo worker,
 * e a margem cobre o fim de semana prolongado do batch. Ficam de fora:
 *  - prazo 0 (sem limite): esperar para sempre é o comportamento pedido;
 *  - número pausado por falta de pagamento: a mensagem volta à fila sem mexer no log;
 *  - mensagem agendada num lote programado (dialog_hsm_paced_message).
 *
 * O log vira dlq ("Descartada") e perde o UUID do wamid: se a mensagem reaparecer, o worker não
 * acha o log e a trata como envio cancelado — nunca sai depois de descartada.
 */
class OrphanQueuedLogReconciler
{
    public const QUIET_MARGIN_DAYS = 4;
    public const BATCH_SIZE        = 500;
    public const REASON            = 'Mensagem não saiu da fila: ação parada há mais de %d dias — envio descartado';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private IntegrationsHelper $integrationsHelper,
        private LoggerInterface $logger,
        private ?PaymentBlockPauseService $paymentPause = null,
    ) {
    }

    /**
     * @return int logs descartados
     */
    public function run(): int
    {
        $maxDays = $this->inactiveCampaignMaxDays();

        if (0 === $maxDays) {
            return 0;
        }

        return $this->reconcile($maxDays + self::QUIET_MARGIN_DAYS, $this->pausedSenderNames());
    }

    /**
     * @param string[] $skipSenders números (sender_name) cujas mensagens não podem ser descartadas
     *
     * @return int logs descartados
     */
    public function reconcile(int $quietDays, array $skipSenders = []): int
    {
        $conn   = $this->connection();
        $log    = $this->table('dialog_hsm_message_log');
        $paced  = $this->table('dialog_hsm_paced_message');
        $cutoff = (new \DateTimeImmutable('-'.$quietDays.' days', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        // Ações com "queued" antigo; o filtro barato vem antes da checagem de movimento da ação.
        $events = $conn->fetchFirstColumn(
            "SELECT DISTINCT campaign_event_id FROM {$log}
             WHERE status = ? AND date_sent < ? AND campaign_event_id IS NOT NULL",
            [MessageLog::STATUS_QUEUED, $cutoff]
        );

        $discarded = 0;

        foreach ($events as $eventId) {
            $lastActivity = $conn->fetchOne("SELECT MAX(date_sent) FROM {$log} WHERE campaign_event_id = ?", [$eventId]);

            if (false === $lastActivity || null === $lastActivity || $lastActivity >= $cutoff) {
                continue;
            }

            $discarded += $this->discardQueued((int) $eventId, $quietDays, $skipSenders, $log, $paced);
        }

        if ($discarded > 0) {
            $this->logger->notice('DialogHSM: logs "queued" sem mensagem na fila descartados', [
                'count'      => $discarded,
                'quiet_days' => $quietDays,
            ]);
        }

        return $discarded;
    }

    /**
     * @param string[] $skipSenders
     */
    private function discardQueued(int $eventId, int $quietDays, array $skipSenders, string $log, string $paced): int
    {
        $conn      = $this->connection();
        $discarded = 0;

        do {
            $ids = $conn->fetchFirstColumn(
                "SELECT l.id FROM {$log} l
                 WHERE l.campaign_event_id = :event AND l.status = :queued
                   AND (l.sender_name IS NULL OR l.sender_name NOT IN (:skip))
                   AND NOT EXISTS (SELECT 1 FROM {$paced} p WHERE p.queue_log_id = l.wamid)
                 LIMIT ".self::BATCH_SIZE,
                [
                    'event'  => $eventId,
                    'queued' => MessageLog::STATUS_QUEUED,
                    // NOT IN () é erro de sintaxe: lista vazia vira um nome que não existe
                    'skip'   => [] === $skipSenders ? [''] : array_values($skipSenders),
                ],
                ['skip' => ArrayParameterType::STRING]
            );

            if ([] === $ids) {
                break;
            }

            $discarded += (int) $conn->executeStatement(
                "UPDATE {$log} SET status = :dlq, wamid = NULL, error_message = :reason
                 WHERE id IN (:ids) AND status = :queued",
                [
                    'dlq'    => MessageLog::STATUS_DLQ,
                    'reason' => sprintf(self::REASON, $quietDays),
                    'ids'    => array_map('intval', $ids),
                    'queued' => MessageLog::STATUS_QUEUED,
                ],
                ['ids' => ArrayParameterType::INTEGER]
            );
        } while (self::BATCH_SIZE === count($ids));

        return $discarded;
    }

    /**
     * @return string[]
     */
    private function pausedSenderNames(): array
    {
        if (null === $this->paymentPause || !$this->paymentPause->isEnabled()) {
            return [];
        }

        $paused = [];

        foreach ($this->entityManager->getRepository(WhatsAppNumber::class)->findAll() as $number) {
            if ($this->paymentPause->isPaused((string) $number->getApiKey()) && null !== $number->getName()) {
                $paused[] = $number->getName();
            }
        }

        return $paused;
    }

    private function inactiveCampaignMaxDays(): int
    {
        try {
            $apiKeys = $this->integrationsHelper->getIntegration(DialogHSMIntegration::NAME)
                ->getIntegrationConfiguration()->getApiKeys() ?? [];

            return max(0, (int) ($apiKeys['inactive_campaign_max_days'] ?? SendWhatsAppMessageHandler::DEFAULT_INACTIVE_CAMPAIGN_MAX_DAYS));
        } catch (\Throwable) {
            return SendWhatsAppMessageHandler::DEFAULT_INACTIVE_CAMPAIGN_MAX_DAYS;
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function table(string $name): string
    {
        return (defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '').$name;
    }
}
