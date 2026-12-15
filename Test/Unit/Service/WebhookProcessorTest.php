<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PointBundle\Model\PointModel;
use Mautic\WebhookBundle\Model\WebhookModel;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumberRepository;
use MauticPlugin\DialogHSMBundle\Event\WebhookMessageFailedEvent;
use MauticPlugin\DialogHSMBundle\Service\LeadEventLogWriter;
use MauticPlugin\DialogHSMBundle\Service\RedisContactCache;
use MauticPlugin\DialogHSMBundle\Service\WebhookProcessor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class WebhookProcessorTest extends TestCase
{
    /**
     * Número já registrado, dentro do prazo em que a URL antiga ainda vale: os testes chamam
     * process() sem token. Número sem token não recebe webhook nenhum.
     */
    private static function registeredNumber(): WhatsAppNumber
    {
        return (new WhatsAppNumber())->setWebhookToken(str_repeat('ab', 24));
    }

    /** @var WhatsAppNumberRepository&MockObject */
    private WhatsAppNumberRepository $numberRepository;
    private MessageLogRepository&MockObject $logRepository;
    private EntityManagerInterface&MockObject $em;
    private EventDispatcherInterface&MockObject $dispatcher;
    private LeadModel&MockObject $leadModel;
    private LeadEventLogWriter&MockObject $eventLogWriter;
    private PointModel&MockObject $pointModel;
    private RedisContactCache&MockObject $contactCache;
    private RealTimeExecutioner&MockObject $realTimeExecutioner;
    private ContactTracker&MockObject $contactTracker;
    private LoggerInterface&MockObject $logger;
    private WebhookModel&MockObject $webhookModel;
    private WebhookProcessor $processor;

    protected function setUp(): void
    {
        $this->numberRepository = $this->getMockBuilder(WhatsAppNumberRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findByPhoneNumber'])
            ->getMock();

        $this->logRepository       = $this->createMock(MessageLogRepository::class);
        $this->em                  = $this->createMock(EntityManagerInterface::class);
        $this->dispatcher          = $this->createMock(EventDispatcherInterface::class);
        $this->leadModel           = $this->createMock(LeadModel::class);
        $this->eventLogWriter      = $this->createMock(LeadEventLogWriter::class);
        $this->pointModel          = $this->createMock(PointModel::class);
        $this->contactCache        = $this->createMock(RedisContactCache::class);
        $this->realTimeExecutioner = $this->createMock(RealTimeExecutioner::class);
        $this->contactTracker      = $this->createMock(ContactTracker::class);
        $this->logger              = $this->createMock(LoggerInterface::class);
        $this->webhookModel        = $this->createMock(WebhookModel::class);
        $this->processor           = new WebhookProcessor(
            $this->numberRepository,
            $this->logRepository,
            $this->em,
            $this->dispatcher,
            $this->leadModel,
            $this->eventLogWriter,
            $this->pointModel,
            $this->contactCache,
            $this->realTimeExecutioner,
            $this->contactTracker,
            $this->logger,
            $this->webhookModel,
        );
    }

    private function makeLog(string $status): MessageLog
    {
        $log = new MessageLog();
        $log->setStatus($status);

        return $log;
    }

    private function makePayload(array $statuses): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => ['statuses' => $statuses],
                ]],
            ]],
        ];
    }

    private function makeStatusEntry(string $wamid, string $status): array
    {
        return [
            'id'           => $wamid,
            'status'       => $status,
            'timestamp'    => '1700000000',
            'recipient_id' => '5511999999999',
        ];
    }

    // =========================================================================
    // Validação do phoneNumber
    // =========================================================================

    public function testUnknownPhoneNumberReturns404(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(null);

        $result = $this->processor->process('+5511999999999', $this->makePayload([]));

        $this->assertSame(404, $result);
    }

    public function testValidPhoneNumberWithEmptyStatusesReturns200(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', $this->makePayload([]));

        $this->assertSame(200, $result);
    }

    public function testFindByPhoneNumberIsCalledWithCorrectNumber(): void
    {
        $this->numberRepository
            ->expects($this->once())
            ->method('findByPhoneNumber')
            ->with('+5511911703871')
            ->willReturn(null);

        $this->processor->process('+5511911703871', $this->makePayload([]));
    }

    // =========================================================================
    // Token do webhook (auditoria 2026-12, itens 5, 8 e 16)
    // =========================================================================

    private const TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718';

    private function numberWithToken(?\DateTimeInterface $since = null): WhatsAppNumber
    {
        return (new WhatsAppNumber())->setWebhookToken(self::TOKEN, $since ?? new \DateTime());
    }

    public function testNumberWithoutTokenRefusesLegacyUrl(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(new WhatsAppNumber());

        $this->assertSame(404, $this->processor->process('+5511999999999', $this->makePayload([])));
    }

    public function testNumberCreatedWithTokenRefusesLegacyUrl(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn((new WhatsAppNumber())->ensureWebhookToken());

        $this->assertSame(404, $this->processor->process('+5511999999999', $this->makePayload([])));
    }

    public function testNumberCreatedWithTokenAcceptsItsTokenUrl(): void
    {
        $number = (new WhatsAppNumber())->ensureWebhookToken();
        $this->numberRepository->method('findByPhoneNumber')->willReturn($number);

        $this->assertSame(200, $this->processor->process('+5511999999999', $this->makePayload([]), $number->getWebhookToken()));
    }

    public function testTokenUrlForNumberWithoutTokenIsRefused(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(new WhatsAppNumber());

        $this->assertSame(404, $this->processor->process('+5511999999999', $this->makePayload([]), self::TOKEN));
    }

    public function testCorrectTokenIsAccepted(): void
    {
        $log = $this->makeLog('sent');
        $this->numberRepository->method('findByPhoneNumber')->willReturn($this->numberWithToken());
        $this->logRepository->expects($this->once())->method('findByWamid')->with('wamid.abc')->willReturn(null);

        $result = $this->processor->process('+5511999999999', $this->makePayload([$this->makeStatusEntry('wamid.abc', 'delivered')]), self::TOKEN);

        $this->assertSame(200, $result);
    }

    public function testWrongTokenIsRefusedBeforeTouchingAnyLog(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn($this->numberWithToken());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', $this->makePayload([$this->makeStatusEntry('wamid.abc', 'read')]), str_repeat('0', 48));

        $this->assertSame(404, $result);
    }

    public function testLegacyUrlStillAcceptedWithinGracePeriod(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn($this->numberWithToken(new \DateTime('-23 hours')));

        $this->assertSame(200, $this->processor->process('+5511999999999', $this->makePayload([])));
    }

    public function testLegacyUrlRefusedAfterGracePeriod(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn($this->numberWithToken(new \DateTime('-25 hours')));
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', $this->makePayload([$this->makeStatusEntry('wamid.abc', 'read')]));

        $this->assertSame(404, $result);
    }

    public function testBodyWithTooManyEventsIsRefused(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $statuses = array_fill(0, WebhookProcessor::MAX_EVENTS_PER_BODY + 1, $this->makeStatusEntry('wamid.x', 'read'));

        $this->assertSame(413, $this->processor->process('+5511999999999', $this->makePayload($statuses)));
    }

    // =========================================================================
    // Transições válidas: delivered
    // =========================================================================

    public function testDeliveredFromSentUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->with('wamid.abc')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    public function testDeliveredFromDeliveredIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    public function testDeliveredFromReadDoesNotDowngrade(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testDeliveredFromFailedIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_FAILED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
    }

    /**
     * Mensagem barrada na pré-validação nunca saiu: um webhook com o mesmo wamid (não deveria
     * existir — invalid não tem wamid) não muda o status nem dispara decisão de campanha.
     *
     * @dataProvider webhookStatusProvider
     */
    public function testWebhookForInvalidLogIsNoOpAndTriggersNoDecision(string $webhookStatus): void
    {
        $log = $this->makeLog(MessageLog::STATUS_INVALID);
        $log->setCampaignEventId(7);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');
        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', $webhookStatus),
        ]));

        $this->assertSame(MessageLog::STATUS_INVALID, $log->getStatus());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webhookStatusProvider(): array
    {
        return ['sent' => ['sent'], 'delivered' => ['delivered'], 'read' => ['read'], 'failed' => ['failed']];
    }

    public function testDeliveredFromDlqIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DLQ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.xyz', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_DLQ, $log->getStatus());
    }

    // =========================================================================
    // Transições válidas: read
    // =========================================================================

    public function testReadFromSentUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testReadFromDeliveredUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testReadFromReadIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    // =========================================================================
    // processStatus — decisões de campanha (delivered / read)
    // =========================================================================

    public function testDeliveredStatusTriggersCampaignDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $lead = $this->createMock(Lead::class);
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        // Contato de sistema (sem device/cookie/CURRENT_LEAD_CHANGED), limpo depois da decisão
        $this->contactTracker->expects($this->never())->method('setTrackedContact');
        $this->contactTracker->expects($this->atLeastOnce())
            ->method('setSystemContact')
            ->with($this->logicalOr($this->identicalTo($lead), $this->isNull()));
        $this->realTimeExecutioner->expects($this->once())
            ->method('execute')
            ->with('dialoghsm.decision_delivered', $log, 'whatsapp', null);

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));
    }

    public function testReadStatusTriggersCampaignDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $lead = $this->createMock(Lead::class);
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        // Contato de sistema (sem device/cookie/CURRENT_LEAD_CHANGED), limpo depois da decisão
        $this->contactTracker->expects($this->never())->method('setTrackedContact');
        $this->contactTracker->expects($this->atLeastOnce())
            ->method('setSystemContact')
            ->with($this->logicalOr($this->identicalTo($lead), $this->isNull()));
        $this->realTimeExecutioner->expects($this->once())
            ->method('execute')
            ->with('dialoghsm.decision_read', $log, 'whatsapp', null);

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    /**
     * read chegando antes do delivered (a Meta não garante a ordem): o delivered que viria
     * depois é rejeitado pela transição, então a entrega é registrada junto com a leitura.
     */
    public function testReadWithoutDeliveredAlsoRegistersDeliveryAndTriggersDeliveredDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $this->leadModel->method('getEntity')->with(42)->willReturn($this->createMock(Lead::class));
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $decisions = [];
        $this->realTimeExecutioner->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (string $key) use (&$decisions) {
                $decisions[] = $key;

                return $this->createMock(\Mautic\CampaignBundle\Executioner\Result\Responses::class);
            });

        $written = [];
        $this->eventLogWriter->method('write')
            ->willReturnCallback(function (MessageLog $l, string $action) use (&$written): void {
                $written[] = $action;
            });

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
        $this->assertNotNull($log->getDateDelivered());
        $this->assertNotNull($log->getDateRead());
        $this->assertSame(['dialoghsm.decision_delivered', 'dialoghsm.decision_read'], $decisions);
        $this->assertContains(MessageLog::STATUS_DELIVERED, $written);
    }

    public function testReadAfterDeliveredDoesNotRepeatDeliveredDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);
        $log->setDateDelivered(new \DateTime('-1 minute'));
        $deliveredAt = $log->getDateDelivered();

        $this->leadModel->method('getEntity')->with(42)->willReturn($this->createMock(Lead::class));
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->realTimeExecutioner->expects($this->once())
            ->method('execute')
            ->with('dialoghsm.decision_read', $log, 'whatsapp', null);

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame($deliveredAt, $log->getDateDelivered());
    }

    public function testSentStatusDoesNotTriggerCampaignDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_QUEUED);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));
    }

    public function testFailedStatusDoesNotTriggerCampaignDecision(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'failed'),
        ]));
    }

    public function testDeliveredStatusDoesNotTriggerDecisionWhenLogHasNoCampaignEventId(): void
    {
        // Log sem campaignEventId (ex.: mensagem enviada fora de uma campanha) —
        // não há nó de decisão para avançar.
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->leadModel->method('getEntity')->willReturn($this->createMock(Lead::class));

        // updateLeadStatus() já chama leadModel->getEntity() independentemente de campaignEventId;
        // o que importa aqui é que o decision engine NÃO seja acionado sem um nó de campanha.
        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));
    }

    public function testReadStatusDoesNotTriggerDecisionWhenLeadNotFound(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $this->leadModel->method('getEntity')->with(42)->willReturn(null);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    public function testCampaignDecisionExceptionDoesNotBreakWebhookFlow(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);
        $log->setCampaignEventId(7);

        $lead = $this->createMock(Lead::class);
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->realTimeExecutioner->method('execute')
            ->willThrowException(new \RuntimeException('campaign engine boom'));
        $this->logger->expects($this->atLeastOnce())->method('error');

        // Não deve lançar exceção nem impedir o fluxo do webhook.
        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    public function testReadFromFailedIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_FAILED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
    }

    // =========================================================================
    // Transições válidas: sent (webhook Meta confirma recepção)
    // =========================================================================

    public function testSentFromPendingWebhookUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));

        $this->assertSame(MessageLog::STATUS_SENT, $log->getStatus());
    }

    public function testSentFromSentIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));

        $this->assertSame(MessageLog::STATUS_SENT, $log->getStatus());
    }

    // =========================================================================
    // Transições a partir de pending_webhook
    // =========================================================================

    public function testDeliveredFromPendingWebhookUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    public function testReadFromPendingWebhookUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testFailedFromPendingWebhookUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
        $this->assertSame(131047, $log->getWebhookErrorCode());
    }

    // =========================================================================
    // Wamid não encontrado no banco
    // =========================================================================

    public function testUnknownWamidIsSkippedGracefully(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn(null);
        $this->em->expects($this->never())->method('flush');

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.inexistente', 'delivered'),
        ]));

        $this->assertSame(200, $result);
    }

    // =========================================================================
    // Payload malformado / incompleto
    // =========================================================================

    public function testEmptyPayloadReturns200WithoutCrash(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', []);

        $this->assertSame(200, $result);
    }

    public function testMissingStatusesKeyReturns200WithoutCrash(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', [
            'entry' => [[
                'changes' => [[
                    'value' => [],
                ]],
            ]],
        ]);

        $this->assertSame(200, $result);
    }

    public function testStatusEntryWithoutIdIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            ['status' => 'delivered'],
        ]));

        $this->assertSame(200, $result);
    }

    public function testStatusEntryWithEmptyIdIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            ['id' => '', 'status' => 'delivered'],
        ]));

        $this->assertSame(200, $result);
    }

    // =========================================================================
    // Múltiplos eventos em um único payload
    // =========================================================================

    public function testMultipleStatusesAreAllProcessed(): void
    {
        $log1 = $this->makeLog(MessageLog::STATUS_SENT);
        $log2 = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')
            ->willReturnMap([
                ['wamid.1', $log1],
                ['wamid.2', $log2],
            ]);
        $this->em->expects($this->exactly(2))->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.1', 'delivered'),
            $this->makeStatusEntry('wamid.2', 'read'),
        ]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log1->getStatus());
        $this->assertSame(MessageLog::STATUS_READ, $log2->getStatus());
    }

    public function testMultipleEntriesAndChangesAreFullyTraversed(): void
    {
        $log1 = $this->makeLog(MessageLog::STATUS_SENT);
        $log2 = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')
            ->willReturnMap([
                ['wamid.entry1', $log1],
                ['wamid.entry2', $log2],
            ]);
        $this->em->expects($this->exactly(2))->method('flush');

        $this->processor->process('+5511999999999', [
            'entry' => [
                [
                    'changes' => [[
                        'value' => ['statuses' => [$this->makeStatusEntry('wamid.entry1', 'delivered')]],
                    ]],
                ],
                [
                    'changes' => [[
                        'value' => ['statuses' => [$this->makeStatusEntry('wamid.entry2', 'read')]],
                    ]],
                ],
            ],
        ]);

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log1->getStatus());
        $this->assertSame(MessageLog::STATUS_READ, $log2->getStatus());
    }

    public function testMixedValidAndUnknownWamidsInSamePayload(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')
            ->willReturnMap([
                ['wamid.existe', $log],
                ['wamid.naoexiste', null],
            ]);
        $this->em->expects($this->once())->method('flush');

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.existe', 'delivered'),
            $this->makeStatusEntry('wamid.naoexiste', 'delivered'),
        ]));

        $this->assertSame(200, $result);
        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    // =========================================================================
    // Timestamps de transição
    // =========================================================================

    public function testDeliveredTransitionSetsDateDelivered(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $before = new \DateTime();

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertNotNull($log->getDateDelivered());
        $this->assertGreaterThanOrEqual($before, $log->getDateDelivered());
        $this->assertNull($log->getDateRead());
    }

    public function testReadTransitionSetsDateRead(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $before = new \DateTime();

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertNotNull($log->getDateRead());
        $this->assertGreaterThanOrEqual($before, $log->getDateRead());
        $this->assertNull($log->getDateDelivered());
    }

    public function testInvalidTransitionDoesNotSetTimestamp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertNull($log->getDateDelivered());
        $this->assertNull($log->getDateRead());
    }

    // =========================================================================
    // Valor de retorno
    // =========================================================================

    public function testProcessReturns200OnSuccess(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn(null);

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(200, $result);
    }

    public function testProcessReturns200EvenWhenNoStatusesMatch(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn(null);

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));

        $this->assertSame(200, $result);
    }

    // =========================================================================
    // Transições válidas: failed
    // =========================================================================

    public function testFailedFromSentUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
    }

    public function testFailedFromQueuedUpdatesStatus(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_QUEUED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->once())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 130429, 'title' => 'Rate limit hit']],
        ]]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
    }

    public function testFailedPersistsWebhookErrorCode(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]]));

        $this->assertSame(131026, $log->getWebhookErrorCode());
        $this->assertSame('Message undeliverable', $log->getErrorMessage());
    }

    public function testFailedWithNoErrorsArrayLeavesCodeNull(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
        ]]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
        $this->assertNull($log->getWebhookErrorCode());
    }

    public function testFailedFromReadIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testFailedFromDeliveredIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    public function testFailedFromFailedIsNoOp(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_FAILED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        $this->assertSame(MessageLog::STATUS_FAILED, $log->getStatus());
    }

    // =========================================================================
    // Despacho de evento WebhookMessageFailedEvent
    // =========================================================================

    public function testFailedDispatchesWebhookMessageFailedEvent(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->dispatcher->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(WebhookMessageFailedEvent::class));

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));
    }

    public function testDeliveredDoesNotDispatchEvent(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->dispatcher->expects($this->never())->method('dispatch');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));
    }

    public function testInvalidTransitionDoesNotDispatchEvent(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->dispatcher->expects($this->never())->method('dispatch');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));
    }

    // =========================================================================
    // Distinção entre erro de API e rejeição da Meta no errorMessage
    // =========================================================================

    /**
     * Erro da Meta via webhook NÃO deve ter prefixo [API 360dialog].
     * O prefixo é exclusivo de falhas HTTP na chamada à API da 360dialog
     * (definido em SendWhatsAppMessageHandler).
     */
    public function testMetaRejectionErrorMessageHasNoApiPrefix(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]]));

        $this->assertStringNotContainsString('[API 360dialog]', $log->getErrorMessage(),
            'Rejeição da Meta não deve ter prefixo de erro de API');
        $this->assertSame('Message undeliverable', $log->getErrorMessage());
        $this->assertSame(131026, $log->getWebhookErrorCode(),
            'Rejeição da Meta deve ter webhookErrorCode preenchido');
    }

    /**
     * Confirma que as duas origens de falha são distinguíveis pelos campos:
     * - Erro de API:    webhookErrorCode=null,  errorMessage começa com [API 360dialog]
     * - Rejeição Meta:  webhookErrorCode!=null, errorMessage sem prefixo de API
     */
    public function testApiErrorAndMetaRejectionAreDistinguishable(): void
    {
        // Rejeição da Meta: tem webhookErrorCode
        $logMeta = $this->makeLog(MessageLog::STATUS_SENT);
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($logMeta);
        $this->em->method('flush');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.meta',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));

        // Rejeição da Meta: tem código, sem prefixo de API
        $this->assertNotNull($logMeta->getWebhookErrorCode());
        $this->assertStringNotContainsString('[API 360dialog]', (string) $logMeta->getErrorMessage());

        // Erro de API: sem código Meta, errorMessage teria prefixo [API 360dialog]
        // (esse lado é coberto em SendWhatsAppMessageHandlerTest::testApiErrorSetsErrorMessageWithApiPrefix)
        $this->assertNull(null); // marcador semântico — ver handler test para o outro lado
    }

    /**
     * Quando o webhook reporta failed com código de erro da Meta,
     * o campo dialoghsm_meta_error_code deve ser populado no lead.
     */
    public function testMetaFailurePopulatesMetaErrorCodeField(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(99);

        $lead = $this->createMock(\Mautic\LeadBundle\Entity\Lead::class);
        $this->leadModel->method('getEntity')->with(99)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $capturedFields = null;
        $this->leadModel
            ->method('setFieldValues')
            ->willReturnCallback(function ($l, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.code',
            'status' => 'failed',
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]]));

        $this->assertSame('failed_meta', $capturedFields['dialoghsm_status']);
        $this->assertSame(131026, $capturedFields['dialoghsm_meta_error_code'],
            'Código de erro da Meta deve ser populado no campo indexável do lead');
        $this->assertStringContainsString('[Meta 131026]', $capturedFields['dialoghsm_last_response']);
    }

    /**
     * Quando o webhook failed não traz erros (raro), meta_error_code deve ser null.
     */
    public function testMetaFailureWithoutErrorCodeSetsNullMetaErrorCode(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(99);

        $lead = $this->createMock(\Mautic\LeadBundle\Entity\Lead::class);
        $this->leadModel->method('getEntity')->with(99)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $capturedFields = null;
        $this->leadModel
            ->method('setFieldValues')
            ->willReturnCallback(function ($l, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.noerr',
            'status' => 'failed',
            // sem campo errors
        ]]));

        $this->assertSame('failed_meta', $capturedFields['dialoghsm_status']);
        $this->assertNull($capturedFields['dialoghsm_meta_error_code'],
            'Sem código de erro da Meta, campo deve ser null');
    }

    /**
     * Webhook sent atualiza dialoghsm_status do lead mas não toca em meta_error_code.
     */
    public function testWebhookSentUpdatesLeadStatusField(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);
        $log->setLeadId(99);

        $lead = $this->createMock(\Mautic\LeadBundle\Entity\Lead::class);
        $this->leadModel->method('getEntity')->with(99)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $capturedFields = null;
        $this->leadModel
            ->method('setFieldValues')
            ->willReturnCallback(function ($l, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.sent',
            'status' => 'sent',
        ]]));

        $this->assertSame('sent', $capturedFields['dialoghsm_status']);
        $this->assertArrayNotHasKey('dialoghsm_meta_error_code', $capturedFields,
            'Status sent não deve alterar o campo de código de erro');
    }

    // =========================================================================
    // LeadEventLogWriter — integração
    // =========================================================================

    public function testValidTransitionCallsEventLogWriter(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->eventLogWriter->expects($this->once())
            ->method('write')
            ->with($log, MessageLog::STATUS_SENT, $this->isInstanceOf(\DateTimeInterface::class));

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));
    }

    public function testDeliveredPassesDateDeliveredToWriter(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $capturedDate = null;
        $this->eventLogWriter->method('write')
            ->willReturnCallback(function (MessageLog $l, string $action, \DateTimeInterface $date) use (&$capturedDate): void {
                if ($action === MessageLog::STATUS_DELIVERED) {
                    $capturedDate = $date;
                }
            });

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertNotNull($capturedDate);
        $this->assertSame($log->getDateDelivered(), $capturedDate);
    }

    public function testReadPassesDateReadToWriter(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $capturedDate = null;
        $this->eventLogWriter->method('write')
            ->willReturnCallback(function (MessageLog $l, string $action, \DateTimeInterface $date) use (&$capturedDate): void {
                if ($action === MessageLog::STATUS_READ) {
                    $capturedDate = $date;
                }
            });

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertNotNull($capturedDate);
        $this->assertSame($log->getDateRead(), $capturedDate);
    }

    public function testInvalidTransitionDoesNotCallWriter(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_READ);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);

        $this->eventLogWriter->expects($this->never())->method('write');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));
    }

    public function testWriterExceptionDoesNotBreakWebhookFlow(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->eventLogWriter->method('write')->willThrowException(new \RuntimeException('DB error'));

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));

        $this->assertSame(200, $result);
        $this->assertSame(MessageLog::STATUS_DELIVERED, $log->getStatus());
    }

    // =========================================================================
    // Sistema de pontos — triggerPointAction
    // =========================================================================

    public function testReadStatusTriggersPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);

        $lead = $this->createMock(Lead::class);
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_read', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    public function testDeliveredStatusDoesNotTriggerPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'delivered'),
        ]));
    }

    public function testSentStatusDoesNotTriggerPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_PENDING_WEBHOOK);
        $log->setLeadId(42);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'sent'),
        ]));
    }

    public function testFailedStatusDoesNotTriggerPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_SENT);
        $log->setLeadId(42);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([[
            'id'     => 'wamid.abc',
            'status' => 'failed',
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
        ]]));
    }

    public function testReadWithoutLeadIdDoesNotTriggerPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        // leadId não definido — log sem lead

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    public function testReadWithLeadNotFoundDoesNotTriggerPointAction(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(99);

        $this->leadModel->method('getEntity')->with(99)->willReturn(null);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    public function testPointActionExceptionDoesNotBreakWebhookFlow(): void
    {
        $log = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);

        $lead = $this->createMock(Lead::class);
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->method('flush');

        $this->pointModel->method('triggerAction')->willThrowException(new \RuntimeException('points error'));

        $result = $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));

        $this->assertSame(200, $result);
        $this->assertSame(MessageLog::STATUS_READ, $log->getStatus());
    }

    public function testInvalidTransitionFromReadDoesNotTriggerPointAction(): void
    {
        // status já é READ — transição inválida, não deve persistir nem pontuar
        $log = $this->makeLog(MessageLog::STATUS_READ);
        $log->setLeadId(42);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->em->expects($this->never())->method('flush');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makePayload([
            $this->makeStatusEntry('wamid.abc', 'read'),
        ]));
    }

    // =========================================================================
    // processInbound — resposta do contato
    // =========================================================================

    private function makeInboundPayload(string $from, string $type = 'text'): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'from'      => $from,
                            'id'        => 'wamid.inbound.abc',
                            'type'      => $type,
                            'timestamp' => '1700000001',
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function makeInboundPayloadWithContext(string $from, string $contextWamid, string $type = 'text'): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'from'      => $from,
                            'id'        => 'wamid.inbound.reply',
                            'type'      => $type,
                            'timestamp' => '1700000001',
                            'context'   => ['id' => $contextWamid],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function makeHsmLog(int $leadId): MessageLog
    {
        $log = new MessageLog();
        $log->setLeadId($leadId);
        $log->setStatus(MessageLog::STATUS_READ);

        return $log;
    }

    private function makeLeadRepo(array $results): LeadRepository&MockObject
    {
        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();
        $repo->method('getLeadsByFieldValue')->willReturn($results);

        return $repo;
    }

    public function testInboundMessageTriggersRepliedPointAction(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testInboundFindsLeadWithPlusPrefix(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);

        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();

        // primeira tentativa (sem +) retorna vazio; segunda (com +) retorna o lead
        $repo->method('getLeadsByFieldValue')
            ->willReturnOnConsecutiveCalls([], [$lead]);

        $log = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testInboundWithUnknownMobileDoesNotTriggerPointAction(): void
    {
        $repo = $this->makeLeadRepo([]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511000000000'));
    }

    public function testInboundWithoutFromFieldIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->expects($this->never())->method('getRepository');

        $this->pointModel->expects($this->never())->method('triggerAction');

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [['type' => 'text']], // sem 'from'
                    ],
                ]],
            ]],
        ];

        $this->processor->process('+5511999999999', $payload);
    }

    public function testInboundExceptionDoesNotBreakWebhookFlow(): void
    {
        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();
        $repo->method('getLeadsByFieldValue')->willThrowException(new \RuntimeException('DB error'));

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);

        $result = $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));

        $this->assertSame(200, $result);
    }

    public function testInboundSetsLastReplyFieldOnLead(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $capturedFields = null;
        $this->leadModel
            ->expects($this->once())
            ->method('setFieldValues')
            ->willReturnCallback(function ($l, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });
        $this->leadModel->expects($this->once())->method('saveEntity')->with($lead);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));

        $this->assertArrayHasKey('dialoghsm_last_reply', $capturedFields);
        // LeadModel::setFieldValues() roda os valores por rotinas de limpeza (str_replace)
        // que esperam string, não objeto DateTime — precisa ser formatado antes de passar.
        $this->assertIsString($capturedFields['dialoghsm_last_reply']);
        $this->assertNotFalse(strtotime($capturedFields['dialoghsm_last_reply']));
    }

    public function testInboundSetsDateRepliedOnMessageLog(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));

        $this->assertNotNull($log->getDateReplied());
        $this->assertInstanceOf(\DateTimeInterface::class, $log->getDateReplied());
    }

    public function testInboundWritesReplyToEventLog(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        $this->eventLogWriter->expects($this->once())
            ->method('writeReply')
            ->with($lead, '5511888888888', $this->isInstanceOf(\DateTimeInterface::class), $this->isInstanceOf(MessageLog::class), 'text');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    /**
     * Happy path: type=button (mesmo em Scenario B) propaga reply_type='button' até o
     * writeReply — necessário para distinguir "respondeu por texto" de "respondeu clicando
     * no botão" direto no lead_event_log, sem precisar cruzar com ACTION_BUTTON_CLICKED.
     */
    public function testInboundButtonTypeWritesReplyWithButtonReplyType(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        $this->eventLogWriter->expects($this->once())
            ->method('writeReply')
            ->with($lead, '5511888888888', $this->isInstanceOf(\DateTimeInterface::class), $this->isInstanceOf(MessageLog::class), 'button');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888', 'button'));
    }

    public function testInboundWithNoHsmLogDoesNotWriteReply(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(55);
        $repo = $this->makeLeadRepo([$lead]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->logRepository->method('findMostRecentForLead')->willReturn(null);

        $this->eventLogWriter->expects($this->never())->method('writeReply');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511777777777'));
    }

    public function testInboundSkippedWhenLeadHasNoHsmLog(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(55);
        $repo = $this->makeLeadRepo([$lead]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->logRepository->method('findMostRecentForLead')
            ->with(55, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(null);

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511777777777'));
    }

    // =========================================================================
    // processInbound — cache Redis de dois níveis
    // =========================================================================

    private function makeProcessorWithRedis(\Redis $redis): WebhookProcessor
    {
        return new WebhookProcessor(
            $this->numberRepository,
            $this->logRepository,
            $this->em,
            $this->dispatcher,
            $this->leadModel,
            $this->eventLogWriter,
            $this->pointModel,
            $this->contactCache,
            $this->realTimeExecutioner,
            $this->contactTracker,
            $this->logger,
            $this->webhookModel,
            '',
            $redis,
        );
    }

    public function testRedisHitSkipsLeadLookupAndPointAction(): void
    {
        $redis = $this->createMock(\Redis::class);
        // wamid de entrada → miss (permite passar)
        $redis->method('get')->willReturnMap([
            ['dialoghsm:inbound:wamid.inbound.abc', false],
        ]);

        // Scenario B usa contactCache Hash; replied=true bloqueia antes de qualquer DB lookup
        $this->contactCache->method('isReplied')->with('5511888888888')->willReturn(true);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->expects($this->never())->method('getRepository');
        $this->pointModel->expects($this->never())->method('triggerAction');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testRedisMissTriggersPointAndSetsKey(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false); // todas as chaves: miss
        // setEx chamado 2x: chave de wamid de entrada (3600) + chave replied-phone (86400)
        $redis->expects($this->atLeastOnce())->method('setEx');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testReplyTriggersCampaignDecisionWhenLogHasCampaignEventId(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);
        $log->setCampaignEventId(7);

        $this->leadModel->method('getEntity')->with(77)->willReturn($lead);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        // Contato de sistema (sem device/cookie/CURRENT_LEAD_CHANGED), limpo depois da decisão
        $this->contactTracker->expects($this->never())->method('setTrackedContact');
        $this->contactTracker->expects($this->atLeastOnce())
            ->method('setSystemContact')
            ->with($this->logicalOr($this->identicalTo($lead), $this->isNull()));
        $this->realTimeExecutioner->expects($this->once())
            ->method('execute')
            ->with('dialoghsm.decision_replied', $log, 'whatsapp', null);

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testReplyDoesNotTriggerCampaignDecisionWhenLogHasNoCampaignEventId(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77); // sem campaignEventId — resposta a envio fora de campanha

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->realTimeExecutioner->expects($this->never())->method('execute');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testRedisMissWithNoHsmLogDoesNotSetKey(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false);
        $redis->expects($this->never())->method('setEx');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->logRepository->method('findMostRecentForLead')->willReturn(null);

        $this->pointModel->expects($this->never())->method('triggerAction');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testRedisUnavailableFallsBackToDbCheck(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        // sem redis override → redisDsn = '' → getRedis() retorna null → DB path normal
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testRedisExceptionDoesNotBreakWebhookFlow(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willThrowException(new \RedisException('connection refused'));

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());

        $result = (new WebhookProcessor(
            $this->numberRepository,
            $this->logRepository,
            $this->em,
            $this->dispatcher,
            $this->leadModel,
            $this->eventLogWriter,
            $this->pointModel,
            $this->contactCache,
            $this->realTimeExecutioner,
            $this->contactTracker,
            $this->logger,
            $this->webhookModel,
            '',
            $redis,
        ))->process('+5511999999999', $this->makeInboundPayload('5511888888888'));

        $this->assertSame(200, $result);
    }

    public function testInboundAndStatusInSamePayloadBothProcessed(): void
    {
        $lead    = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo    = $this->makeLeadRepo([$lead]);
        $log     = $this->makeLog(MessageLog::STATUS_DELIVERED);
        $log->setLeadId(42);
        $hsmLog  = $this->makeHsmLog(77);

        $this->leadModel->method('getEntity')->willReturn($lead);
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($log);
        $this->logRepository->method('findMostRecentForLead')->willReturn($hsmLog);
        $this->em->method('flush');
        $this->em->method('persist');
        $this->em->method('getRepository')->willReturn($repo);

        // espera dois triggerAction: um para 'read' (status) e um para 'replied' (inbound)
        $this->pointModel->expects($this->exactly(2))
            ->method('triggerAction')
            ->willReturnCallback(function (string $action): void {
                $this->assertContains($action, ['dialoghsm.message_read', 'dialoghsm.message_replied']);
            });

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [$this->makeStatusEntry('wamid.abc', 'read')],
                        'messages' => [['from' => '5511888888888', 'id' => 'wamid.in', 'type' => 'text']],
                    ],
                ]],
            ]],
        ];

        $this->processor->process('+5511999999999', $payload);
    }

    // =========================================================================
    // processInbound — Scenario A: context.id (resposta direta ao HSM)
    // =========================================================================

    public function testInboundWithContextIdUsesWamidLookup(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $hsmLog = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(77)->willReturn($lead);
        $this->logRepository->expects($this->once())
            ->method('findByWamid')
            ->with('wamid.original.hsm')
            ->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm')
        );
    }

    /**
     * Happy path: clique em quick-reply button sempre chega com context.id (Scenario A) —
     * reply_type='button' deve propagar corretamente também por esse caminho, não só
     * pelo fallback de texto livre (Scenario B).
     */
    public function testInboundContextIdWithButtonTypeWritesReplyWithButtonReplyType(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $hsmLog = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(77)->willReturn($lead);
        $this->logRepository->method('findByWamid')->with('wamid.original.hsm')->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $this->eventLogWriter->expects($this->once())
            ->method('writeReply')
            ->with($lead, '5511888888888', $this->isInstanceOf(\DateTimeInterface::class), $hsmLog, 'button');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm', 'button')
        );
    }

    public function testInboundContextIdSetsDateRepliedOnExactLog(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $hsmLog = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->willReturn($lead);
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm')
        );

        $this->assertNotNull($hsmLog->getDateReplied());
    }

    public function testInboundContextIdNotFoundInRepoIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->with('wamid.unknown')->willReturn(null);

        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.unknown')
        );
    }

    public function testInboundContextIdAlreadyRepliedIsSkipped(): void
    {
        $lead   = $this->createMock(Lead::class);
        $hsmLog = $this->makeHsmLog(77);
        $hsmLog->setDateReplied(new \DateTime('-1 hour'));

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);

        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm')
        );
    }

    public function testInboundContextIdUsesContextIdAsCacheKey(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $hsmLog = $this->makeHsmLog(77);

        $redis = $this->createMock(\Redis::class);
        // wamid de entrada → miss; replied do contextId → miss
        $redis->method('get')->willReturnMap([
            ['dialoghsm:inbound:wamid.inbound.reply', false],
            ['dialoghsm:replied:wamid.original.hsm', false],
        ]);
        // setEx chamado 2x: chave de wamid de entrada (3600) + chave replied-contextId (86400)
        $redis->expects($this->atLeastOnce())->method('setEx');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->willReturn($lead);
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm')
        );
    }

    public function testInboundContextIdRedisCacheHitSkipsProcessing(): void
    {
        $redis = $this->createMock(\Redis::class);
        // wamid de entrada → miss; replied do contextId → hit (bloqueia)
        $redis->method('get')->willReturnMap([
            ['dialoghsm:inbound:wamid.inbound.reply', false],
            ['dialoghsm:replied:wamid.original.hsm', '1'],
        ]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->expects($this->never())->method('findByWamid');
        $this->pointModel->expects($this->never())->method('triggerAction');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.original.hsm')
        );
    }

    // =========================================================================
    // processInbound — type guard (apenas text e button são respostas válidas)
    // =========================================================================

    public function testInboundAudioMessageIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->expects($this->never())->method('getRepository');
        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888', 'audio'));
    }

    public function testInboundStickerMessageIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->expects($this->never())->method('getRepository');
        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888', 'sticker'));
    }

    public function testInboundImageMessageIsSkipped(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->pointModel->expects($this->never())->method('triggerAction');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888', 'image'));
    }

    public function testInboundButtonMessageTriggersReply(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888', 'button'));
    }

    // =========================================================================
    // processInbound — idempotência de wamid de entrada (Redis)
    // =========================================================================

    public function testInboundWamidRedisHitBlocksProcessing(): void
    {
        $redis = $this->createMock(\Redis::class);
        // chave de wamid de entrada → hit (bloqueia antes de qualquer lookup)
        $redis->method('get')->with('dialoghsm:inbound:wamid.inbound.abc')->willReturn('1');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->expects($this->never())->method('getRepository');
        $this->pointModel->expects($this->never())->method('triggerAction');

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testInboundWamidRedisKeySetAfterSuccessfulReply(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);
        $log  = $this->makeHsmLog(77);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false); // todas as chaves: miss

        $capturedCalls = [];
        $redis->method('setEx')->willReturnCallback(
            function (string $key, int $ttl, string $val) use (&$capturedCalls): void {
                $capturedCalls[] = [$key, $ttl, $val];
            }
        );

        // Fallback DB: markReplied chamado para todos os candidatos BR (normalização 9º dígito)
        // Para '5511888888888' (13 dígitos): ['5511888888888', '+5511888888888', '551188888888', '+551188888888']
        $this->contactCache->expects($this->atLeastOnce())
            ->method('markReplied');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));

        $keys = array_column($capturedCalls, 0);
        $this->assertContains('dialoghsm:inbound:wamid.inbound.abc', $keys,
            'Chave de wamid de entrada deve ser gravada no Redis após processamento bem-sucedido');
    }

    public function testInboundWamidRedisKeyNotSetWhenNoHsmLogFound(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $repo = $this->makeLeadRepo([$lead]);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false);
        $redis->expects($this->never())->method('setEx');

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->logRepository->method('findMostRecentForLead')->willReturn(null);

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    // =========================================================================
    // Normalização de telefone BR — 9º dígito (12 ↔ 13 dígitos)
    // =========================================================================

    /**
     * Scenario B fast-path: 360dialog envia número no formato antigo (12 dígitos),
     * mas o Redis tem a chave no formato novo (13 dígitos, com 9º dígito).
     * getBRPhoneCandidates deve gerar o formato 13-dígitos e encontrar o wamid.
     */
    public function testScenarioBFastPathFindsWamidVia13DigitNormalizedFrom12Digit(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(55);
        $log    = $this->makeHsmLog(55);

        // Redis tem o wamid registrado com o número no formato 13 dígitos
        $this->contactCache->method('getLastWamid')
            ->willReturnMap([
                ['554499067833',   null],   // formato antigo (12 dígitos) — miss
                ['+554499067833',  null],   // com + — miss
                ['5544999067833',  'wamid.original'],  // formato novo (13 dígitos) — HIT
                ['+5544999067833', null],
            ]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(55)->willReturn($lead);
        $this->logRepository->method('findByWamid')->with('wamid.original')->willReturn($log);
        $this->em->method('persist');
        $this->em->method('flush');

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        // 360dialog envia o número no formato antigo: 12 dígitos (sem o 9º)
        $this->processor->process('+5511999999999', $this->makeInboundPayload('554499067833'));
    }

    /**
     * Scenario B fallback DB: 360dialog envia 12 dígitos, lead está cadastrado
     * com 13 dígitos no campo mobile. findLeadByMobile deve tentar ambos os formatos.
     */
    public function testScenarioBDBFallbackFindsLeadVia13DigitNormalized(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(88);
        $log  = $this->makeHsmLog(88);

        // Repositório retorna lead apenas para o número com 9º dígito
        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();

        $repo->method('getLeadsByFieldValue')
            ->willReturnCallback(function (string $field, string $phone) use ($lead): array {
                return $phone === '5544999067833' || $phone === '+5544999067833' ? [$lead] : [];
            });

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(88, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        // 360dialog envia 12 dígitos; Mautic tem 13 dígitos no banco
        $this->processor->process('+5511999999999', $this->makeInboundPayload('554499067833'));
    }

    /**
     * Scenario B fallback DB: lead.mobile foi cadastrado SEM o código de país
     * (ex: "44988291870" em vez de "+5544988291870" — caso real reportado por uma IES).
     * findLeadByMobile deve encontrar o lead mesmo assim, via o candidato "bare"
     * (sem "55") que getBRPhoneCandidates agora gera — sem precisar reescrever
     * o campo mobile do contato.
     */
    public function testScenarioBDBFallbackFindsLeadWithMobileStoredWithoutCountryCode(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(89);
        $log  = $this->makeHsmLog(89);

        // Repositório só encontra o lead pelo formato "bare" (sem "55"), 11 dígitos
        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();

        $repo->method('getLeadsByFieldValue')
            ->willReturnCallback(function (string $field, string $phone) use ($lead): array {
                return '44988291870' === $phone ? [$lead] : [];
            });

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(89, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        // 360dialog sempre envia o "from" com código de país (13 dígitos)
        $this->processor->process('+5511999999999', $this->makeInboundPayload('5544988291870'));
    }

    /**
     * Mesmo cenário, mas o número do lead foi salvo sem "55" E sem o 9º dígito
     * (ex: "4433221100", formato antigo de fixo/celular).
     */
    public function testScenarioBDBFallbackFindsLeadWithMobileStoredWithoutCountryCodeAndWithout9thDigit(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(90);
        $log  = $this->makeHsmLog(90);

        $repo = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLeadsByFieldValue'])
            ->getMock();

        $repo->method('getLeadsByFieldValue')
            ->willReturnCallback(function (string $field, string $phone) use ($lead): array {
                return '4433221100' === $phone ? [$lead] : [];
            });

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(90, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        // 360dialog envia com o 9º dígito e código de país (13 dígitos)
        $this->processor->process('+5511999999999', $this->makeInboundPayload('5544933221100'));
    }

    /**
     * Scenario B fallback DB: após registrar o reply, markReplied é chamado para
     * todos os candidatos (formatos 12 e 13 dígitos) para evitar duplicação futura.
     */
    public function testScenarioBDBFallbackCallsMarkRepliedForAllBRCandidates(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(99);
        $log  = $this->makeHsmLog(99);

        $repo = $this->makeLeadRepo([$lead]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')->willReturn($log);

        // Coleta todos os telefones passados para markReplied
        $markedPhones = [];
        $this->contactCache->method('markReplied')
            ->willReturnCallback(function (string $phone) use (&$markedPhones): void {
                $markedPhones[] = $phone;
            });

        // Envia com número de 12 dígitos (formato antigo da 360dialog)
        $this->processor->process('+5511999999999', $this->makeInboundPayload('554499067833'));

        // Deve ter marcado pelo menos o formato original e o normalizado (13 dígitos)
        $this->assertContains('554499067833',  $markedPhones, 'Deve marcar formato 12 dígitos');
        $this->assertContains('5544999067833', $markedPhones, 'Deve marcar formato 13 dígitos (normalizado)');
    }

    /**
     * Scenario A (direct): após o fix, markReplied é chamado para todos os candidatos BR
     * gerados via getBRPhoneCandidates, garantindo que o hash Redis seja atualizado
     * independente de o contato estar cadastrado no formato 12 ou 13 dígitos.
     */
    public function testScenarioADirectCallsMarkRepliedForAllBRCandidates(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $hsmLog = $this->makeHsmLog(77);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(77)->willReturn($lead);
        $this->logRepository->method('findByWamid')->with('wamid.original.hsm')->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $markedPhones = [];
        $this->contactCache->method('markReplied')
            ->willReturnCallback(function (string $phone) use (&$markedPhones): void {
                $markedPhones[] = $phone;
            });

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('554499067833', 'wamid.original.hsm')
        );

        // Todos os formatos BR devem ser marcados (fix: usa getBRPhoneCandidates no Scenario A)
        $this->assertContains('554499067833',   $markedPhones, 'Deve marcar formato 12 dígitos');
        $this->assertContains('+554499067833',  $markedPhones, 'Deve marcar formato 12 dígitos com +');
        $this->assertContains('5544999067833',  $markedPhones, 'Deve marcar formato 13 dígitos (com 9º dígito)');
        $this->assertContains('+5544999067833', $markedPhones, 'Deve marcar formato 13 dígitos com +');
    }

    /**
     * Scenario B fast-path: markReplied é chamado com o effectiveFrom (candidato que
     * teve hit no Redis), não com o $from bruto de 12 dígitos recebido da 360dialog.
     *
     * Reproduz o caso real: 360dialog envia '554499067833', Redis tem chave '5544999067833'.
     */
    public function testScenarioBFastPathCallsMarkRepliedWithEffectiveFrom(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(55);
        $log  = $this->makeHsmLog(55);

        $this->contactCache->method('getLastWamid')
            ->willReturnMap([
                ['554499067833',   null],
                ['+554499067833',  null],
                ['5544999067833',  'wamid.hsm'], // hit no formato 13 dígitos
                ['+5544999067833', null],
            ]);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(55)->willReturn($lead);
        $this->logRepository->method('findByWamid')->with('wamid.hsm')->willReturn($log);
        $this->em->method('persist');
        $this->em->method('flush');

        $markedPhones = [];
        $this->contactCache->method('markReplied')
            ->willReturnCallback(function (string $phone) use (&$markedPhones): void {
                $markedPhones[] = $phone;
            });

        // 360dialog envia 12 dígitos; Redis tem chave no formato 13 dígitos
        $this->processor->process('+5511999999999', $this->makeInboundPayload('554499067833'));

        $this->assertContains('5544999067833', $markedPhones,
            'Fast-path: markReplied deve usar o effectiveFrom (formato que teve hit no Redis)');
    }

    /**
     * Regressão do bug: antes do fix, Scenario A chamava markReplied('554499067833') —
     * formato 12 dígitos — mas o hash Redis estava gravado em '5544999067833' (13 dígitos),
     * resultando em replied=0 permanente na chave certa.
     *
     * Valida que após o fix ambos os formatos são marcados.
     */
    public function testScenarioAFixCorretsRepliedFlagForBothPhoneFormats(): void
    {
        $lead   = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(42);
        $hsmLog = $this->makeHsmLog(42);

        $redis = $this->createMock(\Redis::class);
        $redis->method('get')->willReturn(false);
        $redis->method('setEx')->willReturn(true);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->leadModel->method('getEntity')->with(42)->willReturn($lead);
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);
        $this->em->method('persist');
        $this->em->method('flush');

        $markedPhones = [];
        $this->contactCache->method('markReplied')
            ->willReturnCallback(function (string $phone) use (&$markedPhones): void {
                $markedPhones[] = $phone;
            });

        $processor = $this->makeProcessorWithRedis($redis);
        $processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('554499067833', 'wamid.hsm.correto')
        );

        $this->assertContains('5544999067833', $markedPhones,
            'Fix: Scenario A deve marcar replied no formato 13 dígitos (chave real do Redis)');
        $this->assertContains('554499067833', $markedPhones,
            'Fix: Scenario A deve marcar replied no formato 12 dígitos também');
    }

    // =========================================================================
    // Bad paths — Cenário A
    // =========================================================================

    /**
     * Log encontrado pelo wamid mas sem leadId — deve retornar sem processar.
     */
    public function testScenarioALogWithoutLeadIdIsSkipped(): void
    {
        $hsmLog = new MessageLog(); // leadId null

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);

        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.sem.lead')
        );
    }

    /**
     * Log encontrado, leadId preenchido, mas getEntity retorna null — deve retornar sem processar.
     */
    public function testScenarioALeadNotFoundIsSkipped(): void
    {
        $hsmLog = $this->makeHsmLog(99);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willReturn($hsmLog);
        $this->leadModel->method('getEntity')->with(99)->willReturn(null);

        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process(
            '+5511999999999',
            $this->makeInboundPayloadWithContext('5511888888888', 'wamid.lead.sumiu')
        );
    }

    // =========================================================================
    // Bad paths — Cenário B fast-path
    // =========================================================================

    /**
     * Wamid stale: Redis tem wamid mas findByWamid retorna null (race condition ou
     * registro deletado). O fluxo NÃO deve retornar false — deve cair no fallback DB.
     */
    public function testScenarioBFastPathStaleWamidFallsBackToDb(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn(77);
        $log  = $this->makeHsmLog(77);
        $repo = $this->makeLeadRepo([$lead]);

        // Redis tem wamid, mas o log não existe no DB (stale)
        $this->contactCache->method('getLastWamid')->willReturn('wamid.stale');
        $this->logRepository->method('findByWamid')->with('wamid.stale')->willReturn(null);

        // Fallback DB: encontra lead pelo mobile e HSM recente
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->em->method('getRepository')->willReturn($repo);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->logRepository->method('findMostRecentForLead')
            ->with(77, $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn($log);

        // Deve processar via fallback DB — não silenciar
        $this->pointModel->expects($this->once())
            ->method('triggerAction')
            ->with('dialoghsm.message_replied', null, null, $lead, true);

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    /**
     * Fast-path: log encontrado mas leadId === null — deve retornar sem processar.
     * Diferente do wamid stale: aqui o log existe mas está corrompido.
     */
    public function testScenarioBFastPathLogWithoutLeadIdIsSkipped(): void
    {
        $logSemLead = new MessageLog(); // leadId null

        $this->contactCache->method('getLastWamid')->willReturn('wamid.sem.lead');
        $this->logRepository->method('findByWamid')->with('wamid.sem.lead')->willReturn($logSemLead);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    /**
     * Fast-path: log encontrado com dateReplied preenchido — idempotência via DB.
     * Não deve reprocessar mesmo que Redis não tenha a chave replied setada.
     */
    public function testScenarioBFastPathAlreadyRepliedLogIsSkipped(): void
    {
        $log = $this->makeHsmLog(55);
        $log->setDateReplied(new \DateTime('-30 minutes'));

        $this->contactCache->method('getLastWamid')->willReturn('wamid.ja.respondido');
        $this->logRepository->method('findByWamid')->with('wamid.ja.respondido')->willReturn($log);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    /**
     * Fast-path: log encontrado, leadId preenchido, mas getEntity retorna null.
     * Deve retornar sem processar e sem disparar ponto.
     */
    public function testScenarioBFastPathLeadNotFoundIsSkipped(): void
    {
        $log = $this->makeHsmLog(88);

        $this->contactCache->method('getLastWamid')->willReturn('wamid.lead.sumiu');
        $this->logRepository->method('findByWamid')->with('wamid.lead.sumiu')->willReturn($log);
        $this->leadModel->method('getEntity')->with(88)->willReturn(null);

        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->pointModel->expects($this->never())->method('triggerAction');
        $this->em->expects($this->never())->method('flush');

        $this->processor->process('+5511999999999', $this->makeInboundPayload('5511888888888'));
    }

    public function testInboundDatabaseFailurePropagatesSoTheWebhookIsRedelivered(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willThrowException(new \Doctrine\DBAL\Exception('MySQL server has gone away'));

        // O controller transforma a exceção em 503 e a 360dialog reentrega; com 200 a resposta se perdia
        $this->expectException(\Doctrine\DBAL\Exception::class);

        $this->processor->process('+5511999999999', $this->makeInboundPayloadWithContext('5511988887777', 'wamid.hsm'));
    }

    public function testInboundNonDatabaseFailureIsSwallowed(): void
    {
        $this->numberRepository->method('findByPhoneNumber')->willReturn(self::registeredNumber());
        $this->logRepository->method('findByWamid')->willThrowException(new \RuntimeException('dado inesperado'));

        $this->assertSame(200, $this->processor->process('+5511999999999', $this->makeInboundPayloadWithContext('5511988887777', 'wamid.hsm')));
    }
}
