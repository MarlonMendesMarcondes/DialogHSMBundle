<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppDirectBatchMessage;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppMessage;
use MauticPlugin\DialogHSMBundle\Service\LeadEventLogWriter;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

class MessengerFailedEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private MessageLogRepository $messageLogRepository,
        private LeadEventLogWriter $leadEventLogWriter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onMessageFailed'];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();

        if ($message instanceof SendWhatsAppDirectBatchMessage) {
            foreach ($message->items as $item) {
                $this->persistDlqLog($item, $event->getThrowable());
            }

            return;
        }

        if ($message instanceof SendWhatsAppMessage) {
            $this->persistDlqLog($message, $event->getThrowable());
        }
    }

    private function persistDlqLog(SendWhatsAppMessage $message, \Throwable $throwable): void
    {
        try {
            // Reutiliza o log queued criado no dispatch. Campanha grava o UUID no wamid; Marketing
            // Messages e broadcast passam o id numérico do log (mesma regra do handler).
            $log = null;
            if (null !== $message->queueLogId) {
                $log = ctype_digit($message->queueLogId)
                    ? $this->messageLogRepository->find((int) $message->queueLogId)
                    : $this->messageLogRepository->findByWamid($message->queueLogId);
            }

            if ($log === null) {
                $log = new MessageLog();
                $log->setLeadId($message->leadId);
                $log->setCampaignId($message->campaignId);
                $log->setCampaignEventId($message->campaignEventId);
                $log->setSenderName($message->whatsAppNumberName ?: null);
                $log->setTemplateName($message->templateName);
                $log->setPhoneNumber($message->phone);
            }

            // Tentativas esgotadas = erro de envio (rede, 5xx, rate limit da 360dialog): é falha, não
            // descarte. "Descartada" (dlq) fica só para quando o plugin decide não enviar.
            $log->setStatus(MessageLog::STATUS_FAILED);
            $log->setWamid(null);
            $log->setErrorMessage(mb_substr($throwable->getMessage(), 0, 255));
            $log->setDateSent(new \DateTime());

            $this->entityManager->persist($log);
            $this->entityManager->flush();

            try {
                $this->leadEventLogWriter->write($log, MessageLog::STATUS_FAILED, $log->getDateSent() ?? new \DateTime());
            } catch (\Throwable) {
                // falha silenciosa — não interrompe o registro DLQ
            }
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: falha ao registrar mensagem DLQ no log', [
                'lead_id' => $message->leadId,
                'phone'   => $message->phone,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
