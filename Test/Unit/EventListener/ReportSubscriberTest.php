<?php

declare(strict_types=1);

defined('MAUTIC_TABLE_PREFIX') or define('MAUTIC_TABLE_PREFIX', '');

use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\ReportBundle\Event\ReportGeneratorEvent;
use Mautic\ReportBundle\ReportEvents;
use MauticPlugin\DialogHSMBundle\EventListener\ReportSubscriber;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ReportSubscriberTest extends TestCase
{
    private ReportSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->subscriber = new ReportSubscriber();
    }

    // =========================================================================
    // getSubscribedEvents
    // =========================================================================

    public function testGetSubscribedEventsListensToBuildAndGenerate(): void
    {
        $events = ReportSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(ReportEvents::REPORT_ON_BUILD, $events);
        $this->assertArrayHasKey(ReportEvents::REPORT_ON_GENERATE, $events);
        $this->assertSame('onReportBuilder', $events[ReportEvents::REPORT_ON_BUILD][0]);
        $this->assertSame('onReportGenerate', $events[ReportEvents::REPORT_ON_GENERATE][0]);
    }

    // =========================================================================
    // onReportBuilder
    // =========================================================================

    public function testOnReportBuilderDoesNothingForOtherContexts(): void
    {
        $event = $this->makeBuilderEvent(contextMatches: false);
        $event->expects($this->never())->method('addTable');

        $this->subscriber->onReportBuilder($event);
    }

    public function testOnReportBuilderAddsTableForCorrectContext(): void
    {
        $event = $this->makeBuilderEvent(contextMatches: true);
        $event->expects($this->once())
            ->method('addTable')
            ->with(
                ReportSubscriber::CONTEXT,
                $this->isType('array'),
                'channels'
            );

        $this->subscriber->onReportBuilder($event);
    }

    public function testOnReportBuilderTableDataHasDisplayName(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $this->assertArrayHasKey('display_name', $captured);
        $this->assertSame('dialoghsm.report.context', $captured['display_name']);
    }

    public function testOnReportBuilderColumnsContainsCoreFields(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $columns = $captured['columns'];
        $this->assertArrayHasKey('ml.template_name', $columns);
        $this->assertArrayHasKey('ml.phone_number', $columns);
        $this->assertArrayHasKey('ml.status', $columns);
        $this->assertArrayHasKey('ml.date_sent', $columns);
        $this->assertArrayHasKey('ml.date_delivered', $columns);
        $this->assertArrayHasKey('ml.date_read', $columns);
        $this->assertArrayHasKey('ml.date_replied', $columns);
        $this->assertArrayHasKey('ml.lead_id', $columns);
        $this->assertArrayHasKey('ml.error_message', $columns);
        $this->assertArrayNotHasKey('ml.wamid', $columns, 'wamid é dado sensível e não deve aparecer nos relatórios');
    }

    public function testOnReportBuilderColumnsContainsCampaignAndMessageFields(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $columns = $captured['columns'];
        $this->assertArrayHasKey('c.name', $columns);
        $this->assertArrayHasKey('wm.name', $columns);
        $this->assertSame('campaign_name', $columns['c.name']['alias']);
        $this->assertSame('whatsapp_message_name', $columns['wm.name']['alias']);
    }

    public function testOnReportBuilderColumnsContainAggregateMetrics(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $columns = $captured['columns'];
        $this->assertArrayHasKey('sent_count', $columns);
        $this->assertArrayHasKey('failed_count', $columns);
        $this->assertArrayHasKey('delivery_rate', $columns);
        $this->assertArrayHasKey('read_rate', $columns);
        $this->assertArrayHasKey('replied_count', $columns);
        $this->assertArrayHasKey('reply_rate', $columns);

        $this->assertStringContainsString('SUM', $columns['sent_count']['formula']);
        $this->assertStringNotContainsString('dlq', $columns['failed_count']['formula'], 'Descartada não é falha');
        $this->assertStringContainsString('NULLIF', $columns['delivery_rate']['formula']);
        $this->assertStringContainsString('NULLIF', $columns['read_rate']['formula']);
        $this->assertStringContainsString('date_replied', $columns['replied_count']['formula']);
        $this->assertStringContainsString('NULLIF', $columns['reply_rate']['formula']);
    }

    public function testOnReportBuilderFiltersContainDateReplied(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $filters = $captured['filters'];
        $this->assertArrayHasKey('ml.date_replied', $filters);
        $this->assertSame('datetime', $filters['ml.date_replied']['type']);
    }

    public function testOnReportBuilderExposesButtonClickColumnsAndMetrics(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $columns = $captured['columns'];
        $this->assertSame('string', $columns['ml.button_payload']['type']);
        $this->assertSame('datetime', $columns['ml.date_button_clicked']['type']);
        $this->assertStringContainsString('date_button_clicked IS NOT NULL', $columns['button_clicked_count']['formula']);
        $this->assertStringContainsString('date_button_clicked IS NOT NULL', $columns['button_click_rate']['formula']);
        $this->assertStringContainsString('NULLIF', $columns['button_click_rate']['formula']);
    }

    public function testOnReportBuilderFiltersContainButtonClick(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $filters = $captured['filters'];
        $this->assertSame('text', $filters['ml.button_payload']['type']);
        $this->assertSame('datetime', $filters['ml.date_button_clicked']['type']);
    }

    public function testOnReportBuilderDeliveryRateFormulaCoversDeliveredAndRead(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $formula = $captured['columns']['delivery_rate']['formula'];
        $this->assertStringContainsString("'delivered'", $formula);
        $this->assertStringContainsString("'read'", $formula);
    }

    public function testOnReportBuilderFiltersContainStatusWithSelectType(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $filters = $captured['filters'];
        $this->assertArrayHasKey('ml.status', $filters);
        $this->assertSame('select', $filters['ml.status']['type']);
        $this->assertArrayHasKey('list', $filters['ml.status']);

        $list = $filters['ml.status']['list'];
        foreach (['queued', 'sent', 'delivered', 'read', 'failed', 'dlq'] as $status) {
            $this->assertArrayHasKey($status, $list);
        }
    }

    public function testOnReportBuilderDateSentColumnHasGroupByFormula(): void
    {
        $captured = null;
        $event    = $this->makeBuilderEvent(contextMatches: true);
        $event->method('addTable')
            ->willReturnCallback(function (string $ctx, array $data) use (&$captured) {
                $captured = $data;
                return null;
            });

        $this->subscriber->onReportBuilder($event);

        $this->assertArrayHasKey('groupByFormula', $captured['columns']['ml.date_sent']);
        $this->assertStringContainsString('DATE(', $captured['columns']['ml.date_sent']['groupByFormula']);
    }

    // =========================================================================
    // onReportGenerate
    // =========================================================================

    public function testOnReportGenerateDoesNothingForOtherContexts(): void
    {
        $event = $this->makeGeneratorEvent(contextMatches: false);
        $event->expects($this->never())->method('getQueryBuilder');

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateSetFromOnMessageLogTable(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(contextMatches: true, qb: $qb);

        $qb->expects($this->once())
            ->method('from')
            ->with(
                $this->stringContains('dialog_hsm_message_log'),
                'ml'
            )
            ->willReturnSelf();

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateDoesNotJoinCampaignWhenNotUsed(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(
            contextMatches: true,
            qb: $qb,
            usedPrefixes: []
        );

        $qb->expects($this->never())->method('leftJoin');

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateJoinsCampaignWhenCampaignColumnUsed(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(
            contextMatches: true,
            qb: $qb,
            usedPrefixes: ['c']
        );

        $qb->expects($this->atLeastOnce())
            ->method('leftJoin')
            ->with(
                'ml',
                $this->stringContains('campaigns'),
                'c',
                $this->stringContains('c.id = ml.campaign_id')
            )
            ->willReturnSelf();

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateJoinsWhatsAppMessageWhenWmColumnUsed(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(
            contextMatches: true,
            qb: $qb,
            usedPrefixes: ['wm']
        );

        $qb->expects($this->atLeastOnce())
            ->method('leftJoin')
            ->with(
                'ml',
                $this->stringContains('dialog_hsm_whatsapp_messages'),
                'wm',
                $this->stringContains('wm.id = ml.whatsapp_message_id')
            )
            ->willReturnSelf();

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateJoinsBothWhenBothPrefixesUsed(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(
            contextMatches: true,
            qb: $qb,
            usedPrefixes: ['c', 'wm']
        );

        $qb->expects($this->exactly(2))->method('leftJoin')->willReturnSelf();

        $this->subscriber->onReportGenerate($event);
    }

    public function testOnReportGenerateAppliesDateFilters(): void
    {
        $qb    = $this->makeQueryBuilder();
        $event = $this->makeGeneratorEvent(contextMatches: true, qb: $qb);

        $event->expects($this->once())
            ->method('applyDateFilters')
            ->with($qb, 'date_sent', 'ml');

        $this->subscriber->onReportGenerate($event);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function makeBuilderEvent(bool $contextMatches): ReportBuilderEvent&MockObject
    {
        $event = $this->getMockBuilder(ReportBuilderEvent::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkContext', 'addTable'])
            ->getMock();

        $event->method('checkContext')->willReturn($contextMatches);

        return $event;
    }

    /**
     * @param string[] $usedPrefixes Prefixes reported as used by usesColumnWithPrefix()
     */
    private function makeGeneratorEvent(
        bool $contextMatches,
        ?QueryBuilder $qb = null,
        array $usedPrefixes = []
    ): ReportGeneratorEvent&MockObject {
        $event = $this->getMockBuilder(ReportGeneratorEvent::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkContext', 'getQueryBuilder', 'usesColumnWithPrefix', 'applyDateFilters'])
            ->getMock();

        $event->method('checkContext')->willReturn($contextMatches);

        if ($contextMatches) {
            $event->method('getQueryBuilder')->willReturn($qb ?? $this->makeQueryBuilder());
            $event->method('usesColumnWithPrefix')
                ->willReturnCallback(fn (string $prefix) => in_array($prefix, $usedPrefixes, true));
            $event->method('applyDateFilters')->willReturnSelf();
        }

        return $event;
    }

    private function makeQueryBuilder(): QueryBuilder&MockObject
    {
        $qb = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['from', 'leftJoin'])
            ->getMock();

        $qb->method('from')->willReturnSelf();
        $qb->method('leftJoin')->willReturnSelf();

        return $qb;
    }

    // =========================================================================
    // onReportGraphGenerate helpers
    // =========================================================================

    private function makeGraphQb(array $fetchRows = [], array $fetchOneRow = []): QueryBuilder&MockObject
    {
        $connection = $this->getMockBuilder(\Doctrine\DBAL\Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAllAssociative', 'fetchAssociative'])
            ->getMock();

        $connection->method('fetchAllAssociative')->willReturn($fetchRows);
        $connection->method('fetchAssociative')->willReturn($fetchOneRow ?: ['cnt' => 0]);

        $expr = $this->getMockBuilder(\Doctrine\DBAL\Query\Expression\ExpressionBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['in'])
            ->getMock();
        $expr->method('in')->willReturn('1=1');

        $qb = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['from', 'leftJoin', 'andWhere', 'setParameter', 'select',
                           'groupBy', 'orderBy', 'having', 'setMaxResults',
                           'getSQL', 'getParameters', 'getConnection', 'expr'])
            ->getMock();

        $qb->method('from')->willReturnSelf();
        $qb->method('leftJoin')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('select')->willReturnSelf();
        $qb->method('groupBy')->willReturnSelf();
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('having')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('getSQL')->willReturn('SELECT 1');
        $qb->method('getParameters')->willReturn([]);
        $qb->method('getConnection')->willReturn($connection);
        $qb->method('expr')->willReturn($expr);

        return $qb;
    }

    private function makeChartQuery(): \Mautic\CoreBundle\Helper\Chart\ChartQuery&MockObject
    {
        $cq = $this->getMockBuilder(\Mautic\CoreBundle\Helper\Chart\ChartQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['modifyTimeDataQuery', 'loadAndBuildTimeData', 'applyDateFilters'])
            ->getMock();

        $cq->method('modifyTimeDataQuery')->willReturnSelf();
        $cq->method('loadAndBuildTimeData')->willReturn(array_fill(0, 30, 0));
        $cq->method('applyDateFilters')->willReturnSelf();

        return $cq;
    }

    private function makeGraphEvent(bool $contextMatches, string $graph, array $fetchRows = [], array $fetchOneRow = []): \Mautic\ReportBundle\Event\ReportGraphEvent&MockObject
    {
        $translator = $this->createMock(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $event = $this->getMockBuilder(\Mautic\ReportBundle\Event\ReportGraphEvent::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkContext', 'getRequestedGraphs', 'getQueryBuilder', 'getOptions', 'setGraph'])
            ->getMock();

        $event->method('checkContext')->willReturn($contextMatches);

        if ($contextMatches) {
            $event->method('getRequestedGraphs')->willReturn([$graph]);
            $event->method('getQueryBuilder')->willReturn($this->makeGraphQb($fetchRows, $fetchOneRow));
            $event->method('getOptions')->willReturn([
                'chartQuery' => $this->makeChartQuery(),
                'dateFrom'   => new \DateTime('-30 days'),
                'dateTo'     => new \DateTime(),
                'translator' => $translator,
            ]);
        }

        return $event;
    }

    // =========================================================================
    // onReportGraphGenerate — context guard
    // =========================================================================

    public function testOnReportGraphGenerateDoesNothingForOtherContexts(): void
    {
        $event = $this->makeGraphEvent(false, ReportSubscriber::GRAPH_PIE_STATUS);
        $event->expects($this->never())->method('setGraph');

        $this->subscriber->onReportGraphGenerate($event);
    }

    // =========================================================================
    // onReportGraphGenerate — PIE status distribution
    // =========================================================================

    public function testPieStatusCallsSetGraphWithDataAndName(): void
    {
        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_PIE_STATUS);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_PIE_STATUS,
                $this->callback(fn ($d) => isset($d['data']) && isset($d['name']))
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    public function testPieStatusFailedBucketComesFromFailedOnly(): void
    {
        // Descartada (dlq) não conta como falha: o SQL soma só status = 'failed'
        $fetchOneRow = ['sent' => 100, 'delivered' => 80, 'read_cnt' => 50, 'replied' => 0, 'failed' => 15];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_PIE_STATUS, [], $fetchOneRow);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $datasets = $captured['data']['datasets'][0]['data'];
        $this->assertSame(100, $datasets[0], 'sent bucket');
        $this->assertSame(80, $datasets[1], 'delivered bucket');
        $this->assertSame(50, $datasets[2], 'read bucket');
        $this->assertSame(0, $datasets[3], 'replied bucket');
        $this->assertSame(15, $datasets[4], 'failed bucket');
    }

    public function testPieStatusAppliesFourColors(): void
    {
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_PIE_STATUS);
        $captured = null;
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $colors = $captured['data']['datasets'][0]['backgroundColor'];
        $this->assertCount(5, $colors);
        $this->assertStringContainsString('92,184,92',   $colors[0]); // sent      #5cb85c
        $this->assertStringContainsString('23,162,184',  $colors[1]); // delivered #17a2b8
        $this->assertStringContainsString('2,117,216',   $colors[2]); // read      #0275d8
        $this->assertStringContainsString('111,66,193',  $colors[3]); // replied   #6f42c1
        $this->assertStringContainsString('217,83,79',   $colors[4]); // failed    #d9534f
    }

    // =========================================================================
    // onReportGraphGenerate — TABLE top templates
    // =========================================================================

    public function testTableTopTemplatesCallsSetGraphWithDataKey(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'sent' => 100, 'delivered' => 80, 'read' => 40, 'replied' => 12, 'failed' => 5, 'total' => 105],
            ['template' => 'tpl_b', 'sent' => 50,  'delivered' => 30, 'read' => 10, 'replied' => 3,  'failed' => 2, 'total' => 52],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_TOP_TEMPLATES, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertArrayHasKey('data', $captured);
        $this->assertArrayHasKey('name', $captured);
        $this->assertCount(2, $captured['data']);
        $this->assertArrayHasKey('id', $captured['data'][0]);
        $this->assertSame(1, $captured['data'][0]['id']);
        $this->assertSame(2, $captured['data'][1]['id']);
    }

    // =========================================================================
    // onReportGraphGenerate — TABLE top read rate
    // =========================================================================

    public function testTableTopReadRateCalculatesPercentages(): void
    {
        $rows = [
            ['template' => 'tpl_x', 'sent_plus' => 200, 'delivered_plus' => 160, 'read_count' => 80, 'replied_count' => 40],
            ['template' => 'tpl_y', 'sent_plus' => 100, 'delivered_plus' => 50,  'read_count' => 10, 'replied_count' => 5],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_TOP_READ_RATE, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertCount(2, $captured['data']);
        // tpl_x: delivery=160/200=80%, read=80/200=40%, replied=40/200=20%
        $row0Values = array_values($captured['data'][0]);
        $this->assertContains('80%', $row0Values);
        $this->assertContains('40%', $row0Values);
        $this->assertContains('20%', $row0Values);
        // tpl_y: delivery=50/100=50%, read=10/100=10%, replied=5/100=5%
        $row1Values = array_values($captured['data'][1]);
        $this->assertContains('50%', $row1Values);
        $this->assertContains('10%', $row1Values);
        $this->assertContains('5%', $row1Values);
    }

    // =========================================================================
    // onReportGraphGenerate — TABLE latest templates (por taxa)
    // =========================================================================

    public function testTableLatestTemplatesCalculatesPercentages(): void
    {
        $rows = [
            ['template' => 'tpl_x', 'last_sent' => '2026-07-10 10:00:00', 'sent_plus' => 200, 'delivered_plus' => 160, 'read_count' => 80, 'replied_count' => 40],
            ['template' => 'tpl_y', 'last_sent' => '2026-07-09 10:00:00', 'sent_plus' => 100, 'delivered_plus' => 50,  'read_count' => 10, 'replied_count' => 5],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_TEMPLATES, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertCount(2, $captured['data']);
        // tpl_x: delivery=160/200=80%, read=80/200=40%, replied=40/200=20%
        $row0Values = array_values($captured['data'][0]);
        $this->assertContains('10/07/2026', $row0Values);
        $this->assertContains('10:00', $row0Values);
        $this->assertContains('80%', $row0Values);
        $this->assertContains('40%', $row0Values);
        $this->assertContains('20%', $row0Values);
        // tpl_y: delivery=50/100=50%, read=10/100=10%, replied=5/100=5%
        $row1Values = array_values($captured['data'][1]);
        $this->assertContains('09/07/2026', $row1Values);
        $this->assertContains('10:00', $row1Values);
        $this->assertContains('50%', $row1Values);
        $this->assertContains('10%', $row1Values);
        $this->assertContains('5%', $row1Values);
    }

    public function testTableLatestTemplatesCallsSetGraphWithDataKey(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => '2026-07-10 10:00:00', 'sent_plus' => 10, 'delivered_plus' => 8, 'read_count' => 4, 'replied_count' => 1],
        ];

        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_TEMPLATES, $rows);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_TABLE_LATEST_TEMPLATES,
                $this->callback(fn ($d) => isset($d['data']) && isset($d['name']))
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    // =========================================================================
    // onReportGraphGenerate — TABLE latest templates (por volume)
    // =========================================================================

    public function testTableLatestVolumeCallsSetGraphWithDataKey(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => '2026-07-10 10:00:00', 'sent' => 100, 'delivered' => 80, 'read' => 40, 'replied' => 12, 'failed' => 5],
            ['template' => 'tpl_b', 'last_sent' => '2026-07-09 10:00:00', 'sent' => 50,  'delivered' => 30, 'read' => 10, 'replied' => 3,  'failed' => 2],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_VOLUME, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertArrayHasKey('data', $captured);
        $this->assertArrayHasKey('name', $captured);
        $this->assertCount(2, $captured['data']);
        $this->assertSame(1, $captured['data'][0]['id']);
        $this->assertSame(2, $captured['data'][1]['id']);
    }

    public function testTableLatestVolumeKeepsRawCounts(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => '2026-07-10 10:00:00', 'sent' => 100, 'delivered' => 80, 'read' => 40, 'replied' => 12, 'failed' => 5],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_VOLUME, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $row0Values = array_values($captured['data'][0]);
        $this->assertContains('tpl_a', $row0Values);
        $this->assertContains('10/07/2026', $row0Values);
        $this->assertContains('10:00', $row0Values);
        $this->assertContains(100, $row0Values);
        $this->assertContains(80, $row0Values);
        $this->assertContains(40, $row0Values);
        $this->assertContains(12, $row0Values);
        $this->assertContains(5, $row0Values);
    }

    public function testTableLatestVolumeDefaultsRepliedToZeroWhenMissing(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => '2026-07-10 10:00:00', 'sent' => 100, 'delivered' => 80, 'read' => 40, 'failed' => 5],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_VOLUME, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertContains(0, array_values($captured['data'][0]));
    }

    public function testTableLatestVolumeSplitsDateAndTimeIntoSeparateColumns(): void
    {
        // Data e hora vão em colunas separadas — evita que o navegador quebre a linha
        // no espaço entre elas e cole visualmente os dois valores (ex.: "2026-06-2617:58").
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => '2026-06-26 17:58:20', 'sent' => 100, 'delivered' => 80, 'read' => 40, 'replied' => 12, 'failed' => 5],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_VOLUME, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $row0Values = array_values($captured['data'][0]);
        $this->assertContains('26/06/2026', $row0Values);
        $this->assertContains('17:58', $row0Values);
        $this->assertNotContains('2026-06-26 17:58:20', $row0Values, 'não deve mais expor a string crua');
    }

    public function testTableLatestVolumeHandlesNullLastSentGracefully(): void
    {
        $rows = [
            ['template' => 'tpl_a', 'last_sent' => null, 'sent' => 10, 'delivered' => 8, 'read' => 4, 'replied' => 1, 'failed' => 0],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_LATEST_VOLUME, $rows);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $row0Values = array_values($captured['data'][0]);
        // Data e hora ausentes (null) devem virar string vazia, sem quebrar o cálculo
        $emptyCount = count(array_filter($row0Values, fn ($v) => $v === ''));
        $this->assertSame(2, $emptyCount, 'coluna de data e coluna de hora devem estar vazias');
    }

    // =========================================================================
    // onReportGraphGenerate — LINE sends per day
    // =========================================================================

    public function testLineSendsPerDayCallsSetGraph(): void
    {
        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_LINE_SENDS_PER_DAY);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_LINE_SENDS_PER_DAY,
                $this->callback(fn ($d) => isset($d['datasets']) && count($d['datasets']) === 5)
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    public function testLineSendsPerDayAppliesDashboardPalette(): void
    {
        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_LINE_SENDS_PER_DAY);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertStringContainsString('92,184,92',  $captured['datasets'][0]['borderColor']); // sent
        $this->assertStringContainsString('23,162,184', $captured['datasets'][1]['borderColor']); // delivered
        $this->assertStringContainsString('2,117,216',  $captured['datasets'][2]['borderColor']); // read
        $this->assertStringContainsString('111,66,193', $captured['datasets'][3]['borderColor']); // replied
        $this->assertStringContainsString('217,83,79',  $captured['datasets'][4]['borderColor']); // failed
    }

    // =========================================================================
    // onReportGraphGenerate — LINE delivery rate
    // =========================================================================

    public function testLineDeliveryRateCallsSetGraph(): void
    {
        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_LINE_DELIVERY_RATE);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_LINE_DELIVERY_RATE,
                $this->callback(fn ($d) => isset($d['datasets']) && count($d['datasets']) === 3)
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    public function testLineDeliveryRateAppliesThreeColors(): void
    {
        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_LINE_DELIVERY_RATE);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertStringContainsString('23,162,184', $captured['datasets'][0]['borderColor']); // delivery #17a2b8
        $this->assertStringContainsString('2,117,216',  $captured['datasets'][1]['borderColor']); // read     #0275d8
        $this->assertStringContainsString('111,66,193', $captured['datasets'][2]['borderColor']); // replied  #6f42c1
    }

    // =========================================================================
    // onReportGraphGenerate — PIE reply type (texto vs clique no botão)
    // =========================================================================

    public function testPieReplyTypeCallsSetGraphWithDataAndName(): void
    {
        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_PIE_REPLY_TYPE);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_PIE_REPLY_TYPE,
                $this->callback(fn ($d) => isset($d['data']) && isset($d['name']))
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    public function testPieReplyTypeBucketsTextAndButtonSeparately(): void
    {
        $fetchOneRow = ['text_only' => 30, 'button_click' => 12];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_PIE_REPLY_TYPE, [], $fetchOneRow);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $datasets = $captured['data']['datasets'][0]['data'];
        $this->assertSame(30, $datasets[0], 'text_only bucket');
        $this->assertSame(12, $datasets[1], 'button_click bucket');
    }

    // =========================================================================
    // onReportGraphGenerate — TABLE button clicks (formato do painel da Meta)
    // =========================================================================

    public function testTableButtonClicksCallsSetGraphWithDataKey(): void
    {
        $event = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_BUTTON_CLICKS, [], ['sent_plus' => 0]);
        $event->expects($this->once())->method('setGraph')
            ->with(
                ReportSubscriber::GRAPH_TABLE_BUTTON_CLICKS,
                $this->callback(fn ($d) => isset($d['data']) && isset($d['name']))
            );

        $this->subscriber->onReportGraphGenerate($event);
    }

    public function testTableButtonClicksCalculatesClickRate(): void
    {
        $rows = [
            ['rotulo' => 'Quero vaga no Plantão!', 'total_cliques' => 40],
            ['rotulo' => 'Saber sobre as ofertas',  'total_cliques' => 10],
        ];

        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_BUTTON_CLICKS, $rows, ['sent_plus' => 200]);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertCount(2, $captured['data']);
        $row0Values = array_values($captured['data'][0]);
        $this->assertContains('Quero vaga no Plantão!', $row0Values);
        $this->assertContains(40, $row0Values);
        $this->assertContains('20%', $row0Values); // 40/200

        $row1Values = array_values($captured['data'][1]);
        $this->assertContains('Saber sobre as ofertas', $row1Values);
        $this->assertContains(10, $row1Values);
        $this->assertContains('5%', $row1Values); // 10/200
    }

    public function testTableButtonClicksHandlesZeroSentWithoutDivisionError(): void
    {
        $rows     = [['rotulo' => 'Botão X', 'total_cliques' => 5]];
        $captured = null;
        $event    = $this->makeGraphEvent(true, ReportSubscriber::GRAPH_TABLE_BUTTON_CLICKS, $rows, ['sent_plus' => 0]);
        $event->method('setGraph')
            ->willReturnCallback(function (string $g, array $data) use (&$captured): void {
                $captured = $data;
            });

        $this->subscriber->onReportGraphGenerate($event);

        $this->assertContains('0%', array_values($captured['data'][0]));
    }
}
