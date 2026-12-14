<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\ChannelBundle\ChannelEvents;
use Mautic\ChannelBundle\Event\MessageQueueBatchProcessEvent;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper;
use MauticPlugin\DialogHSMBundle\DialogHSMEvents;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppMessage;
use MauticPlugin\DialogHSMBundle\Model\WhatsAppMessageModel;
use MauticPlugin\DialogHSMBundle\Service\LeadEventLogWriter;
use MauticPlugin\DialogHSMBundle\Service\TemplatePayload;
use MauticPlugin\DialogHSMBundle\Service\WhatsAppDncChecker;
use MauticPlugin\DialogHSMBundle\Service\Variable\TemplateVariableResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;


class MarketingMessageSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly WhatsAppMessageModel $messageModel,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly LeadEventLogWriter $eventLogWriter,
        private readonly ?TemplateVariableResolver $variableResolver = null,
        private readonly ?WhatsAppDncChecker $dncChecker = null,
    ) {
    }

    /**
     * Variáveis com origem (campo do contato, Custom Object) da Mensagem WhatsApp viram texto com o
     * contato e os segmentos que dizem quais itens de Custom Object contam.
     *
     * @param iterable<mixed> $segments
     *
     * @return (callable(mixed, string): string)|null
     */
    private function variableResolverFor(Lead $contact, iterable $segments): ?callable
    {
        if (null === $this->variableResolver) {
            return null;
        }

        return fn (mixed $variable, string $locale): string => $this->variableResolver->resolve($variable, $contact, $segments, $locale);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            DialogHSMEvents::ON_MARKETING_MESSAGE_SEND        => ['onMarketingMessageSend', 0],
            ChannelEvents::PROCESS_MESSAGE_QUEUE_BATCH        => ['onProcessMessageQueueBatch', 0],
        ];
    }

    public function onMarketingMessageSend(PendingEvent $pendingEvent): void
    {
        if (!$pendingEvent->checkContext('dialoghsm.send_whatsapp_message')) {
            return;
        }

        $properties = $pendingEvent->getEvent()->getProperties();
        $messageId  = (int) ($properties['whatsAppMessage'] ?? 0);

        if (!$messageId) {
            $pendingEvent->failRemaining('dialoghsm.campaign.error.missing_number');
            return;
        }

        $message = $this->messageModel->getEntity($messageId);
        if (!$message || !$message->isPublished()) {
            $pendingEvent->failRemaining('dialoghsm.campaign.error.missing_number');
            return;
        }

        $number = $message->getWhatsAppNumber();
        if (!$number) {
            $pendingEvent->failRemaining('dialoghsm.campaign.error.missing_number');
            return;
        }

        $apiKey    = $number->getApiKey();
        $numberUrl = $number->getBaseUrl();
        $baseUrl   = !empty($numberUrl) ? rtrim($numberUrl, '/') : 'https://waba-v2.360dialog.io/messages';
        $queueName = $number->getQueueName() ?: $number->getBatchQueueName();
        // Sem fila bulk, a mensagem vai para a fila batch e segue a taxa do batch
        $isBatch   = !$number->getQueueName();

        if (empty($apiKey)) {
            $pendingEvent->failRemaining('dialoghsm.campaign.error.missing_api_key');
            return;
        }

        // Sem fila, a publicação no exchange default não tem rota: o RabbitMQ descartaria a
        // mensagem em silêncio e o contato ficaria como enviado.
        if (!$queueName) {
            $pendingEvent->failRemaining('dialoghsm.campaign.error.missing_queue');
            return;
        }

        $stamps          = [new AmqpStamp($queueName)];
        $campaignEvent   = $pendingEvent->getEvent();
        $campaignId      = $campaignEvent->getCampaign()?->getId();
        $campaignEventId = $campaignEvent->getId();
        $contacts        = $pendingEvent->getContacts();
        $dncLeadIds      = $this->findDncLeadIds($contacts);

        foreach ($contacts as $logId => $contact) {
            $log   = $pendingEvent->getPending()->get($logId);
            $phone = trim((string) ($contact->getLeadPhoneNumber() ?? ''));

            // DNC no WhatsApp: erro do contato — passWithError não reagenda nem conta no limite de 10%.
            if (isset($dncLeadIds[(int) $contact->getId()])) {
                $pendingEvent->passWithError($log, 'dialoghsm.campaign.error.dnc');
                continue;
            }

            // Erro do contato, não da configuração: passWithError não conta no limite de 10% que
            // despublica a campanha, nem reagenda o contato para falhar de novo.
            if ('' === $phone) {
                $pendingEvent->passWithError($log, 'dialoghsm.campaign.error.missing_phone');
                continue;
            }

            $profileFields = $contact->getProfileFields();
            // Mensagem salva pelo formulário guiado guarda os campos em "hsm": vira a lista de pares.
            $payloadData   = $this->resolveTokens(TemplatePayload::expandStored($message->getTemplateName(), $message->getPayloadData(), $this->variableResolverFor($contact, TemplateVariableResolver::segmentsOf($campaignEvent->getCampaign()))), $profileFields);

            $msgLog = new MessageLog();
            $msgLog->setLeadId((int) $contact->getId());
            $msgLog->setPhoneNumber($phone);
            $msgLog->setTemplateName($message->getTemplateName());
            $msgLog->setSenderName($number->getName() ?? '');
            $msgLog->setStatus(MessageLog::STATUS_QUEUED);
            $msgLog->setDateSent(new \DateTime());
            $msgLog->setWhatsappMessageId($messageId);
            $msgLog->setCampaignId($campaignId);
            $msgLog->setCampaignEventId($campaignEventId);
            $this->em->persist($msgLog);
            $this->em->flush();

            try {
                $this->bus->dispatch(new SendWhatsAppMessage(
                    leadId:             (int) $contact->getId(),
                    phone:              $phone,
                    apiKey:             $apiKey,
                    baseUrl:            $baseUrl,
                    payloadData:        $payloadData,
                    templateName:       $message->getTemplateName(),
                    whatsAppNumberName: $number->getName() ?? '',
                    queueLogId:         (string) $msgLog->getId(),
                    isBatch:            $isBatch,
                    // Sem estes, o consumidor não retém a mensagem de campanha desativada nem
                    // aplica a proteção contra envio duplicado.
                    campaignId:         $campaignId,
                    campaignEventId:    $campaignEventId,
                    // Mensagem WhatsApp usa as proteções novas (pré-validação e pausa).
                    legacy:             false,
                ), $stamps);
                $this->eventLogWriter->write($msgLog, LeadEventLogWriter::ACTION_DISPATCHED, new \DateTime());
                $pendingEvent->pass($log);
            } catch (\Throwable $e) {
                $this->logger->error('DialogHSM MarketingMessage: dispatch failed', [
                    'lead_id'   => $contact->getId(),
                    'message'   => $e->getMessage(),
                ]);
                $msgLog->setStatus(MessageLog::STATUS_FAILED);
                $this->em->persist($msgLog);
                $this->em->flush();
                try {
                    $this->eventLogWriter->write($msgLog, MessageLog::STATUS_FAILED, new \DateTime());
                } catch (\Throwable) {
                    // falha silenciosa — não interrompe o fluxo da campanha
                }
                $pendingEvent->fail($log, 'dialoghsm.campaign.error.send_failed');
            }
        }

        $this->em->clear(MessageLog::class);
    }

    public function onProcessMessageQueueBatch(MessageQueueBatchProcessEvent $event): void
    {
        if (!$event->checkContext('whatsapp')) {
            return;
        }

        $messageId = (int) $event->getChannelId();
        $message   = $this->messageModel->getEntity($messageId);

        if (!$message || !$message->isPublished()) {
            return;
        }

        $number = $message->getWhatsAppNumber();
        if (!$number) {
            return;
        }

        $apiKey    = $number->getApiKey();
        $numberUrl = $number->getBaseUrl();
        $baseUrl   = !empty($numberUrl) ? rtrim($numberUrl, '/') : 'https://waba-v2.360dialog.io/messages';
        $queueName = $number->getQueueName() ?: $number->getBatchQueueName();
        // Sem fila bulk, a mensagem vai para a fila batch e segue a taxa do batch
        $isBatch   = !$number->getQueueName();

        if (empty($apiKey) || !$queueName) {
            return;
        }

        $stamps = [new AmqpStamp($queueName)];

        // DNC marcado depois que a mensagem entrou na fila do canal: não envia.
        $queuedContacts = [];
        foreach ($event->getMessages() as $queuedMessage) {
            if ($contact = $queuedMessage->getLead()) {
                $queuedContacts[] = $contact;
            }
        }
        $dncLeadIds = $this->findDncLeadIds($queuedContacts);

        foreach ($event->getMessages() as $queuedMessage) {
            $contact = $queuedMessage->getLead();
            if (!$contact) {
                $queuedMessage->setFailed();
                continue;
            }

            if (isset($dncLeadIds[(int) $contact->getId()])) {
                $queuedMessage->setProcessed();
                $queuedMessage->setFailed();
                continue;
            }

            $phone = trim((string) ($contact->getLeadPhoneNumber() ?? ''));
            if ('' === $phone) {
                $queuedMessage->setProcessed();
                $queuedMessage->setFailed();
                continue;
            }

            $profileFields = $contact->getProfileFields();
            // Mensagem salva pelo formulário guiado guarda os campos em "hsm": vira a lista de pares.
            $payloadData   = $this->resolveTokens(TemplatePayload::expandStored($message->getTemplateName(), $message->getPayloadData(), $this->variableResolverFor(
                $contact,
                // Fila do canal Marketing Messages: segmentos da campanha que agendou, ou os da própria mensagem.
                TemplateVariableResolver::segmentsOf($queuedMessage->getEvent()?->getCampaign() ?? $message)
            )), $profileFields);

            $msgLog = new MessageLog();
            $msgLog->setLeadId((int) $contact->getId());
            $msgLog->setPhoneNumber($phone);
            $msgLog->setTemplateName($message->getTemplateName());
            $msgLog->setSenderName($number->getName() ?? '');
            $msgLog->setStatus(MessageLog::STATUS_QUEUED);
            $msgLog->setDateSent(new \DateTime());
            $msgLog->setWhatsappMessageId($messageId);
            $this->em->persist($msgLog);
            $this->em->flush();

            try {
                $this->bus->dispatch(new SendWhatsAppMessage(
                    leadId:             (int) $contact->getId(),
                    phone:              $phone,
                    apiKey:             $apiKey,
                    baseUrl:            $baseUrl,
                    payloadData:        $payloadData,
                    templateName:       $message->getTemplateName(),
                    whatsAppNumberName: $number->getName() ?? '',
                    queueLogId:         (string) $msgLog->getId(),
                    isBatch:            $isBatch,
                    // Mensagem WhatsApp usa as proteções novas (pré-validação e pausa).
                    legacy:             false,
                ), $stamps);
                $this->eventLogWriter->write($msgLog, LeadEventLogWriter::ACTION_DISPATCHED, new \DateTime());
                $queuedMessage->setProcessed();
                $queuedMessage->setSuccess();
            } catch (\Throwable $e) {
                $this->logger->error('DialogHSM MessageQueue: dispatch failed', [
                    'lead_id' => $contact->getId(),
                    'message' => $e->getMessage(),
                ]);
                $msgLog->setStatus(MessageLog::STATUS_FAILED);
                $this->em->persist($msgLog);
                $this->em->flush();
                try {
                    $this->eventLogWriter->write($msgLog, MessageLog::STATUS_FAILED, new \DateTime());
                } catch (\Throwable) {
                    // falha silenciosa — não interrompe o processamento do lote
                }
                $queuedMessage->setProcessed();
                $queuedMessage->setFailed();
            }
        }

        $this->em->clear(MessageLog::class);
        $event->stopPropagation();
    }

    /**
     * @param iterable<Lead> $contacts
     *
     * @return array<int, true>
     */
    private function findDncLeadIds(iterable $contacts): array
    {
        if (null === $this->dncChecker) {
            return [];
        }

        $leadIds = [];
        foreach ($contacts as $contact) {
            $leadIds[] = (int) $contact->getId();
        }

        return $this->dncChecker->findDncLeadIds($leadIds);
    }

    /**
     * @param array<mixed>         $payloadData
     * @param array<string, mixed> $profileFields
     *
     * @return array<mixed>
     */
    private function resolveTokens(array $payloadData, array $profileFields): array
    {
        $list   = $payloadData['list'] ?? $payloadData;
        $result = [];

        foreach ($list as $item) {
            if (!is_array($item) || !isset($item['label'], $item['value'])) {
                continue;
            }
            $key = trim((string) $item['label']);
            if ('' === $key) {
                continue;
            }
            $result[$key] = TokenHelper::findLeadTokens((string) $item['value'], $profileFields, true);
        }

        if (!empty($result) && !isset($result['vars'])) {
            $controlKeys    = ['content', 'url_arquivo', 'buttons', 'buttons_vars', 'limited_time_offer', 'language'];
            $varKeys        = array_diff(array_keys($result), $controlKeys);
            $result['vars'] = implode(',', $varKeys);
        }

        return $result;
    }
}
