<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\DialogHSMBundle\Integration\DialogHSMIntegration;
use MauticPlugin\DialogHSMBundle\Service\OrphanQueuedLogReconciler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * O que o banco não cobre: o prazo de campanha desativada decide se a limpeza roda.
 * O descarte em si é coberto em Test/Database/Service/OrphanQueuedLogReconcilerTest.
 */
class OrphanQueuedLogReconcilerTest extends TestCase
{
    private function reconciler(array $apiKeys, EntityManagerInterface $em): OrphanQueuedLogReconciler
    {
        return new OrphanQueuedLogReconciler($em, $this->helperFor($apiKeys), new NullLogger());
    }

    /**
     * Prazo 0 = mensagem de campanha desativada espera para sempre: nenhum "queued" é órfão.
     */
    public function testUnlimitedWaitNeverDiscards(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('getConnection');

        $this->assertSame(0, $this->reconciler(['inactive_campaign_max_days' => 0], $em)->run());
    }

    public function testQuietPeriodIsTheDeadlinePlusTheMargin(): void
    {
        $reconciler = $this->getMockBuilder(OrphanQueuedLogReconciler::class)
            ->setConstructorArgs([$this->createMock(EntityManagerInterface::class), $this->helperFor(['inactive_campaign_max_days' => 1]), new NullLogger()])
            ->onlyMethods(['reconcile'])
            ->getMock();
        $reconciler->expects($this->once())->method('reconcile')
            ->with(1 + OrphanQueuedLogReconciler::QUIET_MARGIN_DAYS, [])
            ->willReturn(3);

        $this->assertSame(3, $reconciler->run());
    }

    private function helperFor(array $apiKeys): IntegrationsHelper
    {
        $config = new class($apiKeys) {
            public function __construct(private array $keys) {}
            public function getApiKeys(): array { return $this->keys; }
        };
        $integration = new class($config) {
            public function __construct(private object $config) {}
            public function getIntegrationConfiguration(): object { return $this->config; }
        };

        $helper = $this->createMock(IntegrationsHelper::class);
        $helper->method('getIntegration')->willReturn($integration);

        return $helper;
    }
}
