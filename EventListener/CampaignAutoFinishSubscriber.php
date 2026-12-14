<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\EventListener;

use MauticPlugin\DialogHSMBundle\Service\CampaignAutoFinisher;
use MauticPlugin\DialogHSMBundle\Service\OrphanQueuedLogReconciler;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Verifica a opção "Desativar a campanha ao terminar o envio" ao fim de cada
 * mautic:campaigns:trigger: o cron do trigger já roda em toda instância, então a verificação
 * não precisa de cron próprio.
 *
 * Antes, descarta os logs "queued" cuja mensagem sumiu da fila: um só deles seguraria a
 * desativação para sempre.
 */
class CampaignAutoFinishSubscriber implements EventSubscriberInterface
{
    public const TRIGGER_COMMAND = 'mautic:campaigns:trigger';

    public function __construct(
        private CampaignAutoFinisher $finisher,
        private ?OrphanQueuedLogReconciler $orphans = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::TERMINATE => ['onConsoleTerminate', 0]];
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        if (self::TRIGGER_COMMAND !== $event->getCommand()?->getName()) {
            return;
        }

        try {
            $this->orphans?->run();
        } catch (\Throwable) {
            // nunca derruba o trigger; sem a limpeza, o pior caso é a campanha seguir publicada
        }

        try {
            $this->finisher->run();
        } catch (\Throwable) {
            // nunca derruba o trigger; o finisher já registra as falhas por campanha
        }
    }
}
