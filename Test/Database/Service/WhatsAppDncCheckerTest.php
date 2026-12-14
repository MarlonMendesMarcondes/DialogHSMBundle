<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Database\Service;

use MauticPlugin\DialogHSMBundle\Service\WhatsAppDncChecker;
use MauticPlugin\DialogHSMBundle\Test\Database\DatabaseTestCase;

class WhatsAppDncCheckerTest extends DatabaseTestCase
{
    private WhatsAppDncChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->checker = new WhatsAppDncChecker($this->connection);
    }

    private function addDnc(int $leadId, string $channel, int $reason): void
    {
        $this->connection->insert('lead_donotcontact', [
            'lead_id' => $leadId, 'date_added' => $this->utcNow(), 'reason' => $reason,
            'channel' => $channel, 'channel_id' => null, 'comments' => 'teste',
        ]);
    }

    public function testFindsOnlyContactsWithWhatsAppDnc(): void
    {
        $manual      = $this->createLead('+5511900000401');
        $unsubscribe = $this->createLead('+5511900000402');
        $emailOnly   = $this->createLead('+5511900000403');
        $contactable = $this->createLead('+5511900000404');
        $free        = $this->createLead('+5511900000405');

        $this->addDnc($manual, 'whatsapp', 3);
        $this->addDnc($unsubscribe, 'whatsapp', 1);
        $this->addDnc($emailOnly, 'email', 1);
        $this->addDnc($contactable, 'whatsapp', 0);

        $found = $this->checker->findDncLeadIds([$manual, $unsubscribe, $emailOnly, $contactable, $free]);
        ksort($found);

        $this->assertSame([$manual => true, $unsubscribe => true], $found);
        $this->assertTrue($this->checker->isDnc($manual));
        $this->assertFalse($this->checker->isDnc($emailOnly));
        $this->assertFalse($this->checker->isDnc($contactable));
        $this->assertFalse($this->checker->isDnc($free));
    }

    public function testEmptyListDoesNotQuery(): void
    {
        $this->assertSame([], $this->checker->findDncLeadIds([]));
    }
}
