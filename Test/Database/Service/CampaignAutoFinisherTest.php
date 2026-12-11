<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Database\Service;

use MauticPlugin\DialogHSMBundle\EventListener\CampaignSubscriber;
use MauticPlugin\DialogHSMBundle\Service\CampaignAutoFinisher;
use MauticPlugin\DialogHSMBundle\Test\Database\DatabaseTestCase;

class CampaignAutoFinisherTest extends DatabaseTestCase
{
    private int $campaignId;
    private int $eventId;
    private int $leadId;

    protected function setUp(): void
    {
        parent::setUp();

        $numberId         = $this->createWhatsAppNumber();
        $this->campaignId = $this->createCampaign();
        $this->eventId    = $this->createV2QueueAction($this->campaignId, $numberId, true);
        $this->leadId     = $this->createLead('+5544999990000');
        $this->addLeadToCampaign($this->campaignId, $this->leadId);
    }

    private function finisher(): CampaignAutoFinisher
    {
        return $this->getService(CampaignAutoFinisher::class);
    }

    private function createV2QueueAction(int $campaignId, int $numberId, bool $deactivateWhenDone, ?int $parentId = null): int
    {
        $this->connection->insert('campaign_events', [
            'campaign_id'            => $campaignId,
            'parent_id'              => $parentId,
            'name'                   => 'Enviar WhatsApp',
            'type'                   => null === $parentId ? CampaignSubscriber::ACTION_SEND_QUEUE : 'dialoghsm.whatsapp_read',
            'event_type'             => null === $parentId ? 'action' : 'decision',
            'event_order'            => null === $parentId ? 1 : 2,
            'properties'             => serialize([
                'whatsapp_number'                  => $numberId,
                'queue_override'                   => 'batch',
                CampaignAutoFinisher::PROPERTY     => $deactivateWhenDone ? 1 : 0,
            ]),
            'trigger_mode'           => 'immediate',
            'trigger_interval'       => 0,
            'trigger_interval_unit'  => 'd',
            'channel'                => 'whatsapp',
            'failed_count'           => 0,
            'trigger_restricted_dow' => 'a:0:{}',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * O contato passou pela ação (log do Mautic) e a mensagem saiu da fila com o status dado.
     */
    private function sent(string $status = 'delivered', string $when = '-30 minutes', ?int $leadId = null): void
    {
        $leadId ??= $this->leadId;

        $this->connection->insert('campaign_lead_event_log', [
            'event_id'         => $this->eventId,
            'lead_id'          => $leadId,
            'campaign_id'      => $this->campaignId,
            'rotation'         => 1,
            'is_scheduled'     => 0,
            'system_triggered' => 1,
            'date_triggered'   => $this->utcNow($when),
        ]);

        $this->connection->insert('dialog_hsm_message_log', [
            'lead_id'           => $leadId,
            'campaign_id'       => $this->campaignId,
            'campaign_event_id' => $this->eventId,
            'template_name'     => 'template_teste',
            'phone_number'      => '+5544999990000',
            'status'            => $status,
            'date_sent'         => $this->utcNow($when),
        ]);
    }

    private function isPublished(): bool
    {
        return (bool) $this->connection->fetchOne('SELECT is_published FROM campaigns WHERE id = ?', [$this->campaignId]);
    }

    public function testDeactivatesWhenEverythingLeftTheQueueAndTheCampaignSettled(): void
    {
        $this->sent();

        $this->assertContains($this->campaignId, $this->finisher()->run());
        $this->assertFalse($this->isPublished());
    }

    public function testDiscardedAndFailedAlsoCountAsDone(): void
    {
        $other = $this->createLead('+5544999990001');
        $this->addLeadToCampaign($this->campaignId, $other);
        $this->sent('failed');
        $this->sent('dlq', '-30 minutes', $other);

        $this->assertContains($this->campaignId, $this->finisher()->run());
    }

    public function testKeepsRunningWhileAMessageIsQueued(): void
    {
        $this->sent('queued');

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
        $this->assertTrue($this->isPublished());
    }

    public function testKeepsRunningWhileAContactHasNotEnteredTheActionYet(): void
    {
        $this->sent();
        $this->addLeadToCampaign($this->campaignId, $this->createLead('+5544999990002'));

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
    }

    public function testKeepsRunningWhileAnEventIsScheduled(): void
    {
        $this->sent();
        $this->connection->update('campaign_lead_event_log', ['is_scheduled' => 1], ['campaign_id' => $this->campaignId]);

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
    }

    public function testWaitsTheSettleMarginAfterTheLastSend(): void
    {
        $this->sent('delivered', '-2 minutes');

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
        $this->assertTrue($this->isPublished());
    }

    public function testNothingSentYetDoesNotDeactivate(): void
    {
        $this->connection->delete('campaign_leads', ['campaign_id' => $this->campaignId]);

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
    }

    public function testStepAfterTheActionDisablesTheOption(): void
    {
        $this->createV2QueueAction($this->campaignId, 0, false, $this->eventId);
        $this->sent();

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
        $this->assertTrue($this->isPublished());
    }

    public function testOptionOffDoesNothing(): void
    {
        $this->connection->update('campaign_events', ['properties' => serialize([CampaignAutoFinisher::PROPERTY => 0])], ['id' => $this->eventId]);
        $this->sent();

        $this->assertNotContains($this->campaignId, $this->finisher()->run());
    }

    public function testRunsAtTheEndOfTheCampaignTrigger(): void
    {
        $this->sent();

        $this->runCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaignId]);

        $this->assertFalse($this->isPublished());
    }
}
