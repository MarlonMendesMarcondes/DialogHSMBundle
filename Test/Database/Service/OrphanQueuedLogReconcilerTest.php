<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Database\Service;

use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\EventListener\CampaignSubscriber;
use MauticPlugin\DialogHSMBundle\Service\CampaignAutoFinisher;
use MauticPlugin\DialogHSMBundle\Service\OrphanQueuedLogReconciler;
use MauticPlugin\DialogHSMBundle\Test\Database\DatabaseTestCase;

class OrphanQueuedLogReconcilerTest extends DatabaseTestCase
{
    private const QUIET_DAYS = 5;

    private int $campaignId;
    private int $eventId;
    private string $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender     = 'Teste órfão '.bin2hex(random_bytes(3));
        $numberId         = $this->createWhatsAppNumber(['name' => $this->sender]);
        $this->campaignId = $this->createCampaign();
        $this->eventId    = $this->createQueueActionEvent($this->campaignId, $numberId);
    }

    private function reconciler(): OrphanQueuedLogReconciler
    {
        return $this->getService(OrphanQueuedLogReconciler::class);
    }

    private function log(string $status, string $when, ?int $eventId = null, ?string $sender = null): int
    {
        $this->connection->insert('dialog_hsm_message_log', [
            'lead_id'           => $this->createLead(),
            'campaign_id'       => $this->campaignId,
            'campaign_event_id' => $eventId ?? $this->eventId,
            'sender_name'       => $sender ?? $this->sender,
            'template_name'     => 'template_teste',
            'phone_number'      => '+5544999990000',
            'status'            => $status,
            'wamid'             => 'queued' === $status ? bin2hex(random_bytes(16)) : null,
            'date_sent'         => $this->utcNow($when),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array{status: string, wamid: ?string, error_message: ?string}
     */
    private function row(int $id): array
    {
        return $this->connection->fetchAssociative('SELECT status, wamid, error_message FROM dialog_hsm_message_log WHERE id = ?', [$id]);
    }

    public function testQueuedOfAQuietActionIsDiscardedAndLosesTheQueueId(): void
    {
        $orphan = $this->log('queued', '-10 days');
        $uuid   = $this->connection->fetchOne('SELECT wamid FROM dialog_hsm_message_log WHERE id = ?', [$orphan]);
        $this->log('dlq', '-8 days');

        $this->assertSame(1, $this->reconciler()->reconcile(self::QUIET_DAYS));

        $row = $this->row($orphan);
        $this->assertSame('dlq', $row['status']);
        $this->assertNull($row['wamid']);
        $this->assertSame(sprintf(OrphanQueuedLogReconciler::REASON, self::QUIET_DAYS), $row['error_message']);
        // A mensagem que reaparecer não acha o log: o worker trata como envio cancelado
        $repo = $this->em->getRepository(\MauticPlugin\DialogHSMBundle\Entity\MessageLog::class);
        \assert($repo instanceof MessageLogRepository);
        $this->assertNull($repo->findByWamid($uuid));
    }

    /**
     * Disparo grande no batch: a mensagem antiga está na fila de verdade, a ação segue andando.
     */
    public function testQueuedOfAnActionStillMovingIsKept(): void
    {
        $waiting = $this->log('queued', '-10 days');
        $this->log('delivered', '-1 hour');

        $this->assertSame(0, $this->reconciler()->reconcile(self::QUIET_DAYS));
        $this->assertSame('queued', $this->row($waiting)['status']);
    }

    public function testRecentQueuedIsKept(): void
    {
        $recent = $this->log('queued', '-2 days');

        $this->assertSame(0, $this->reconciler()->reconcile(self::QUIET_DAYS));
        $this->assertSame('queued', $this->row($recent)['status']);
    }

    public function testNumberPausedForPaymentIsKept(): void
    {
        $paused = $this->log('queued', '-10 days');

        $this->assertSame(0, $this->reconciler()->reconcile(self::QUIET_DAYS, [$this->sender]));
        $this->assertSame('queued', $this->row($paused)['status']);
    }

    public function testMessageScheduledInAPacedLotIsKept(): void
    {
        $scheduled = $this->log('queued', '-10 days');
        $uuid      = $this->connection->fetchOne('SELECT wamid FROM dialog_hsm_message_log WHERE id = ?', [$scheduled]);
        $this->connection->insert('dialog_hsm_paced_lot', [
            'campaign_id'       => $this->campaignId,
            'campaign_event_id' => $this->eventId,
            'lot_index'         => 0,
            'lot_size'          => 10,
            'lot_interval'      => 60,
            'due_at'            => $this->utcNow('+1 day'),
            'allocated'         => 1,
            'date_added'        => $this->utcNow('-10 days'),
        ]);
        $this->connection->insert('dialog_hsm_paced_message', [
            'lot_id'             => (int) $this->connection->lastInsertId(),
            'due_at'             => $this->utcNow('+1 day'),
            'whatsapp_number_id' => 1,
            'queue_log_id'       => $uuid,
            'payload'            => '{}',
            'attempts'           => 0,
            'date_added'         => $this->utcNow('-10 days'),
        ]);

        $this->assertSame(0, $this->reconciler()->reconcile(self::QUIET_DAYS));
        $this->assertSame('queued', $this->row($scheduled)['status']);
    }

    public function testOtherStatusesAreNeverTouched(): void
    {
        $sent   = $this->log('delivered', '-10 days');
        $failed = $this->log('failed', '-10 days');

        $this->reconciler()->reconcile(self::QUIET_DAYS);

        $this->assertSame('delivered', $this->row($sent)['status']);
        $this->assertSame('failed', $this->row($failed)['status']);
    }

    /**
     * O caso que motivou a limpeza: um "queued" órfão segurava a opção "Desativar a campanha ao
     * terminar o envio" para sempre. Prazo padrão (3 dias) + margem = 7 dias parada.
     */
    public function testOrphanNoLongerHoldsTheAutoFinishAtTheEndOfTheTrigger(): void
    {
        $this->connection->update('campaign_events', [
            'type'       => CampaignSubscriber::ACTION_SEND_QUEUE,
            'properties' => serialize(['queue_override' => 'batch', CampaignAutoFinisher::PROPERTY => 1]),
        ], ['id' => $this->eventId]);

        $leadId = $this->createLead('+5544999990003');
        $this->addLeadToCampaign($this->campaignId, $leadId);
        $this->connection->insert('campaign_lead_event_log', [
            'event_id'         => $this->eventId,
            'lead_id'          => $leadId,
            'campaign_id'      => $this->campaignId,
            'rotation'         => 1,
            'is_scheduled'     => 0,
            'system_triggered' => 1,
            'date_triggered'   => $this->utcNow('-10 days'),
        ]);
        $orphan = $this->log('queued', '-10 days');

        $this->runCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaignId]);

        $this->assertSame('dlq', $this->row($orphan)['status']);
        $this->assertFalse((bool) $this->connection->fetchOne('SELECT is_published FROM campaigns WHERE id = ?', [$this->campaignId]));
    }
}
