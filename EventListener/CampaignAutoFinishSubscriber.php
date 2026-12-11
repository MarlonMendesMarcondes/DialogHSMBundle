<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\EventListener;

use MauticPlugin\DialogHSMBundle\Service\CampaignAutoFinisher;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Verifica a opção "Desativar a campanha ao terminar o envio" ao fim de cada
 * mautic:campaigns:trigger: o cron do trigger já roda em toda instância, então a verificação
 * não precisa de cron próprio.
 */
class CampaignAutoFinishSubscriber implements EventSubscriberInterface
{
    public const TRIGGER_COMMAND = 'mautic:campaigns:trigger';

    public function __construct(private CampaignAutoFinisher $finisher)
    {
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
            $this->finisher->run();
        } catch (\Throwable) {
            // nunca derruba o trigger; o finisher já registra as falhas por campanha
        }
    }
}
