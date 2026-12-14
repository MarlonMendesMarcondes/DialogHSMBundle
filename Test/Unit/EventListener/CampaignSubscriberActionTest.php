<?php

declare(strict_types=1);

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Event as CampaignEvent;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\EventListener\CampaignSubscriber;
use MauticPlugin\DialogHSMBundle\Service\LeadEventLogWriter;
use MauticPlugin\DialogHSMBundle\Service\BalanceAlertService;
use MauticPlugin\DialogHSMBundle\Service\PartnerConfigProvider;
use MauticPlugin\DialogHSMBundle\Service\PaymentBlockPauseService;
use MauticPlugin\DialogHSMBundle\Service\WhatsAppDncChecker;
use MauticPlugin\DialogHSMBundle\Service\Variable\TemplateVariableResolver;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppDirectBatchMessage;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppMessage;
use MauticPlugin\DialogHSMBundle\MessageHandler\SendWhatsAppDirectBatchMessageHandler;
use MauticPlugin\DialogHSMBundle\MessageHandler\SendWhatsAppMessageHandler;
use MauticPlugin\DialogHSMBundle\Model\WhatsAppNumberModel;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class CampaignSubscriberActionTest extends TestCase
{
    private IntegrationsHelper&MockObject $mockIntegrationsHelper;
    private MessageBusInterface&MockObject $mockBus;
    private LoggerInterface&MockObject $mockLogger;
    private WhatsAppNumberModel&MockObject $mockNumberModel;
    private SendWhatsAppMessageHandler&MockObject $mockHandler;
    private EntityManagerInterface&MockObject $mockEntityManager;
    private SendWhatsAppDirectBatchMessageHandler&MockObject $mockDirectBatchHandler;
    private MessageLogRepository&MockObject $mockMessageLogRepository;
    private CampaignSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->mockIntegrationsHelper      = $this->createMock(IntegrationsHelper::class);
        $this->mockBus                     = $this->createMock(MessageBusInterface::class);
        $this->mockLogger                  = $this->createMock(LoggerInterface::class);
        $this->mockNumberModel             = $this->createMock(WhatsAppNumberModel::class);
        $this->mockHandler                 = $this->createMock(SendWhatsAppMessageHandler::class);
        $this->mockEntityManager           = $this->createMock(EntityManagerInterface::class);
        $this->mockDirectBatchHandler      = $this->createMock(SendWhatsAppDirectBatchMessageHandler::class);
        $this->mockMessageLogRepository    = $this->createMock(MessageLogRepository::class);

        // Default: primeira execução — sem log existente
        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn(null);

        $this->subscriber = $this->makeSubscriber();
    }

    private function makeSubscriber(string $directTransportDsn = 'null://null', ?PaymentBlockPauseService $paymentPause = null, ?WhatsAppDncChecker $dncChecker = null): CampaignSubscriber
    {
        return new CampaignSubscriber(
            $this->mockIntegrationsHelper,
            $this->mockBus,
            $this->mockLogger,
            $this->mockNumberModel,
            $this->mockHandler,
            $this->mockEntityManager,
            $this->mockDirectBatchHandler,
            $this->mockMessageLogRepository,
            $this->createMock(LeadEventLogWriter::class),
            $directTransportDsn,
            $paymentPause,
            dncChecker: $dncChecker,
        );
    }

    /**
     * @param int[] $dncLeadIds
     */
    private function dncCheckerFor(array $dncLeadIds): WhatsAppDncChecker&MockObject
    {
        $checker = $this->createMock(WhatsAppDncChecker::class);
        $checker->method('findDncLeadIds')->willReturn(array_fill_keys($dncLeadIds, true));

        return $checker;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeIntegrationMock(bool $published = true, string $baseUrl = ''): object
    {
        $mockConfig = new class($published, $baseUrl) {
            public function __construct(private bool $pub, private string $url) {}
            public function getIsPublished(): bool { return $this->pub; }
            public function getApiKeys(): array { return ['base_url' => $this->url]; }
        };

        return new class($mockConfig) {
            public function __construct(private $config) {}
            public function getIntegrationConfiguration() { return $this->config; }
        };
    }

    private function enableIntegration(string $baseUrl = ''): void
    {
        $this->mockIntegrationsHelper
            ->method('getIntegration')
            ->willReturn($this->makeIntegrationMock(published: true, baseUrl: $baseUrl));
    }

    private function disableIntegration(): void
    {
        $this->mockIntegrationsHelper
            ->method('getIntegration')
            ->willThrowException(new \Exception('Integration not found'));
    }

    private function buildWhatsAppNumber(
        string $apiKey = 'VALID_API_KEY_12345',
        string $baseUrl = 'https://api.360dialog.com/v1/messages',
        string $queueName = 'whatsapp_bulk',
        ?string $batchQueueName = 'whatsapp_batch',
    ): WhatsAppNumber&MockObject {
        $mock = $this->createMock(WhatsAppNumber::class);
        $mock->method('getApiKey')->willReturn($apiKey);
        $mock->method('getBaseUrl')->willReturn($baseUrl);
        $mock->method('getIsPublished')->willReturn(true);
        $mock->method('getQueueName')->willReturn($queueName);
        $mock->method('getBatchQueueName')->willReturn($batchQueueName);

        return $mock;
    }

    /**
     * @param array<string, mixed> $profileFields
     */
    private function buildContact(string $phone = '+5511999999999', int $id = 1, array $profileFields = []): Lead&MockObject
    {
        $mock = $this->createMock(Lead::class);
        $mock->method('getLeadPhoneNumber')->willReturn($phone);
        $mock->method('getId')->willReturn($id);
        $mock->method('getProfileFields')->willReturn($profileFields);

        return $mock;
    }

    private function buildPendingEvent(
        string $context,
        array $contacts = [],
        array $config = []
    ): PendingEvent&MockObject {
        $defaultConfig = [
            'whatsapp_number' => 1,
            'payload_data'    => ['list' => [['label' => 'content', 'value' => 'meu_template']]],
            'send_delay'      => 0,
            'batch_limit'     => 0,
        ];

        $mockCampaign = $this->createMock(\Mautic\CampaignBundle\Entity\Campaign::class);
        $mockCampaign->method('getId')->willReturn(10);

        $mockCampaignEvent = $this->createMock(CampaignEvent::class);
        $mockCampaignEvent->method('getProperties')->willReturn(array_merge($defaultConfig, $config));
        $mockCampaignEvent->method('getId')->willReturn(20);
        $mockCampaignEvent->method('getCampaign')->willReturn($mockCampaign);

        $mockLog     = $this->createMock(LeadEventLog::class);
        $mockPending = $this->createMock(ArrayCollection::class);
        $mockPending->method('get')->willReturn($mockLog);

        $mockPendingEvent = $this->createMock(PendingEvent::class);
        $mockPendingEvent->method('checkContext')->willReturnCallback(static fn (string $type): bool => $type === $context);
        $mockPendingEvent->method('getEvent')->willReturn($mockCampaignEvent);
        $mockPendingEvent->method('getContacts')->willReturn($contacts);
        $mockPendingEvent->method('getPending')->willReturn($mockPending);

        return $mockPendingEvent;
    }

    /**
     * @return array<int, Lead&MockObject>
     */
    private function twoValidContacts(): array
    {
        return [
            1 => $this->buildContact('+5511999999999', 1),
            2 => $this->buildContact('+5511988888888', 2),
        ];
    }

    /**
     * Erro de montagem: todo contato recebe fail() com o motivo legível e intervalo de
     * nova tentativa (não é consumido), nada é encerrado com pass/passWithError e nenhum
     * dialog_hsm_message_log é gravado (senão a nova tentativa o leria como falha de envio).
     */
    private function expectBuildFailure(PendingEvent&MockObject $event, int $contacts, string $reasonFragment): void
    {
        $event->expects($this->exactly($contacts))
            ->method('fail')
            ->with(
                $this->anything(),
                $this->stringContains($reasonFragment),
                $this->isInstanceOf(\DateInterval::class)
            );
        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('passWithError');
        $event->expects($this->never())->method('passAllWithError');
        $this->mockEntityManager->expects($this->never())->method('persist');
        $this->mockBus->expects($this->never())->method('dispatch');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');
    }

    // -------------------------------------------------------------------------
    // Testes: envio direto (síncrono via directBatchHandler)
    // -------------------------------------------------------------------------

    public function testDirectSendCallsDirectBatchHandlerNotBusNorHandlerDirectly(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        // directBatchHandler deve ser chamado com um lote de 1 item
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->with($this->isInstanceOf(SendWhatsAppDirectBatchMessage::class));

        // handler individual e Bus NÃO devem ser chamados
        $this->mockHandler->expects($this->never())->method('__invoke');
        $this->mockBus->expects($this->never())->method('dispatch');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testQueueSendDispatchesToBusNotHandler(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', [1 => $contact]);

        // Bus deve ser chamado uma vez
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(SendWhatsAppMessage::class))
            ->willReturn(new Envelope(new \stdClass()));

        // Handler e directBatchHandler NÃO devem ser chamados
        $this->mockHandler->expects($this->never())->method('__invoke');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testDirectSendPassesBatchLimitAndDelayToBatchHandler(): void
    {
        // GUARD: no modo inline (null://null), send_delay > 0 é zerado para não bloquear
        // o processo mautic:campaigns:trigger. O logger emite um warning operacional.
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
        ];

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            $contacts,
            ['batch_limit' => 5, 'send_delay' => 2]
        );

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $this->mockLogger->expects($this->once())->method('warning');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(2))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertNotNull($capturedBatch);
        $this->assertSame(5, $capturedBatch->batchLimit);
        $this->assertSame(0.0, $capturedBatch->sendDelay, 'Guard: send_delay deve ser zerado no modo inline');
        $this->assertCount(2, $capturedBatch->items);
    }

    public function testDirectSendCollectsAllValidContactsIntoBatch(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber('VALID_API_KEY_12345', 'https://api.360dialog.com'));

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $contacts);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(3))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertCount(3, $capturedBatch->items);
        $this->assertSame('+5511999999991', $capturedBatch->items[0]->phone);
        $this->assertSame('+5511999999992', $capturedBatch->items[1]->phone);
        $this->assertSame('+5511999999993', $capturedBatch->items[2]->phone);
        $this->assertSame('VALID_API_KEY_12345', $capturedBatch->items[0]->apiKey);
    }

    public function testDirectSendDoesNotCallBatchHandlerWhenAllContactsAreInvalid(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('invalid', 1),
            2 => $this->buildContact('', 2),
        ];

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $contacts);

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');
        $event->expects($this->exactly(2))->method('passWithError');
        $event->expects($this->never())->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsAllWhenIntegrationDisabled(): void
    {
        $this->disableIntegration();

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'integração 360dialog está desabilitada');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsAllWhenNumberNotFound(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn(null);

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'não existe ou está despublicado');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsAllWhenApiKeyEmpty(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber(apiKey: ''));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'não tem chave de API');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsWhenContactHasNoPhone(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact(phone: '');
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsWhenPhoneIsNotE164(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        // "5511999999999" não serve mais de exemplo aqui — normalizePhone() agora completa
        // esse formato ("55" + DDD + número, sem "+") automaticamente para "+5511999999999".
        // Usamos um telefone com letras, que continua genuinamente inválido.
        $contact = $this->buildContact(phone: '+5511abc9999');
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendSkipsInvalidPhoneButIncludesValidOnesInBatch(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $contacts);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(2))->method('pass');
        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');

        $this->subscriber->onCampaignTriggerAction($event);

        // Apenas 2 itens válidos no lote
        $this->assertCount(2, $capturedBatch->items);
    }

    // -------------------------------------------------------------------------
    // Testes: guard inline — send_delay zerado no modo null://null
    // -------------------------------------------------------------------------

    public function testInlineGuardZerosSendDelayAndLogsWarningWhenDelayConfigured(): void
    {
        // send_delay=3 no modo null://null → guard zera o delay e loga warning
        // para não bloquear o processo mautic:campaigns:trigger
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            [1 => $this->buildContact('+5511999999991', 1)],
            ['batch_limit' => 5, 'send_delay' => 3]
        );

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $this->mockLogger->expects($this->once())->method('warning');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertSame(0.0, $capturedBatch->sendDelay, 'Guard deve zerar sendDelay no modo inline');
        $this->assertSame(5, $capturedBatch->batchLimit, 'batchLimit não deve ser alterado pelo guard');
    }

    public function testInlineGuardDoesNotLogWhenDelayIsZero(): void
    {
        // send_delay=0 → nenhum warning (guard só age quando delay > 0)
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            [1 => $this->buildContact('+5511999999991', 1)],
            ['batch_limit' => 5, 'send_delay' => 0]
        );

        $this->mockDirectBatchHandler->method('__invoke');
        $this->mockLogger->expects($this->never())->method('warning');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testRedisTransportPassesSendDelayUnchanged(): void
    {
        // No modo Redis o guard não se aplica — send_delay chega intacto ao worker
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
        ];

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            $contacts,
            ['batch_limit' => 5, 'send_delay' => 3]
        );

        $capturedMsg = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$capturedMsg): \Symfony\Component\Messenger\Envelope {
                $capturedMsg = $msg;

                return new \Symfony\Component\Messenger\Envelope($msg);
            });

        $this->mockLogger->expects($this->never())->method('warning');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(2))->method('pass');

        $subscriber = $this->makeSubscriber('redis://localhost:6379');
        $subscriber->onCampaignTriggerAction($event);

        $this->assertInstanceOf(SendWhatsAppDirectBatchMessage::class, $capturedMsg);
        $this->assertSame(3.0, $capturedMsg->sendDelay, 'Redis: sendDelay deve chegar intacto ao worker');
        $this->assertSame(5, $capturedMsg->batchLimit);
    }

    // -------------------------------------------------------------------------
    // Testes: send_delay e batch timing (síncrono) — delegados ao BatchHandler
    // -------------------------------------------------------------------------

    public function testDirectSendPassesZeroDelayToBatchHandler(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            [1 => $this->buildContact('+5511999999991', 1)],
            ['batch_limit' => 1, 'send_delay' => 0]
        );

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertSame(0.0, $capturedBatch->sendDelay);
    }

    // -------------------------------------------------------------------------
    // Testes: fila nunca dorme (applyBatchSleep=false)
    // -------------------------------------------------------------------------

    public function testQueueSendNeverSleepsEvenWithNonZeroDelay(): void
    {
        // Queue usa applyBatchSleep=false → usleep jamais chamado, mesmo com send_delay=5
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $contacts,
            ['batch_limit' => 1, 'send_delay' => 5]
        );

        $this->mockBus
            ->expects($this->exactly(3))
            ->method('dispatch')
            ->willReturn(new Envelope(new \stdClass()));

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(3))->method('pass');

        $start = microtime(true);
        $this->subscriber->onCampaignTriggerActionQueue($event);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed, 'Fila nunca deve dormir independente do send_delay');
    }

    // -------------------------------------------------------------------------
    // Testes: envio assíncrono (fila RabbitMQ) — payload e timing
    // -------------------------------------------------------------------------

    public function testQueueSendPayloadCarriesCorrectData(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber('VALID_API_KEY_12345', 'https://api.360dialog.com/v1/messages'));

        $contact = $this->buildContact('+5511888888888', 5);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [5 => $contact],
            ['payload_data' => ['list' => [['label' => 'content', 'value' => 'template_queue']]]]
        );

        $capturedMessage = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$capturedMessage): Envelope {
                $capturedMessage = $msg;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertInstanceOf(SendWhatsAppMessage::class, $capturedMessage);
        $this->assertEquals('+5511888888888', $capturedMessage->phone);
        $this->assertEquals('VALID_API_KEY_12345', $capturedMessage->apiKey);
        $this->assertEquals('https://api.360dialog.com/v1/messages', $capturedMessage->baseUrl);
        $this->assertEquals(5, $capturedMessage->leadId);
        $this->assertEquals('template_queue', $capturedMessage->payloadData['content'] ?? null);
    }

    public function testQueueSendWithDelayConfigStillDispatchesMessage(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $contact],
            ['send_delay' => 0]
        );

        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(SendWhatsAppMessage::class))
            ->willReturn(new Envelope(new \stdClass()));

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testQueueSendMultipleContactsAllReceiveSameSendDelay(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $contacts,
            ['send_delay' => 0]
        );

        $capturedMessages = [];
        $this->mockBus
            ->expects($this->exactly(3))
            ->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$capturedMessages): Envelope {
                $capturedMessages[] = $msg;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(3))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertCount(3, $capturedMessages);
    }

    public function testQueueSendBatchLimitWithDelayCombination(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        // batch_limit=2 + send_delay=0: todos os 3 contatos despachados (queue nunca dorme)
        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $contacts,
            ['batch_limit' => 2, 'send_delay' => 0]
        );

        $capturedMessages = [];
        $this->mockBus
            ->expects($this->exactly(3))
            ->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$capturedMessages): Envelope {
                $capturedMessages[] = $msg;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(3))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertCount(3, $capturedMessages);
    }

    public function testQueueSendModeBulkUsesQueueName(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber(queueName: 'bulk'));

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $contact],
            ['queue_override' => 'bulk']
        );

        $capturedStamps = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg, array $stamps) use (&$capturedStamps): Envelope {
                $capturedStamps = $stamps;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertCount(1, $capturedStamps);
        $this->assertInstanceOf(AmqpStamp::class, $capturedStamps[0]);
        $this->assertEquals('bulk', $capturedStamps[0]->getRoutingKey());
    }

    public function testQueueSendFallsBackToQueueNameWhenModeIsEmpty(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber(queueName: 'bulk'));

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $contact],
            ['queue_override' => '']
        );

        $capturedStamps = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg, array $stamps) use (&$capturedStamps): Envelope {
                $capturedStamps = $stamps;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertCount(1, $capturedStamps);
        $this->assertInstanceOf(AmqpStamp::class, $capturedStamps[0]);
        $this->assertEquals('bulk', $capturedStamps[0]->getRoutingKey());
    }

    public function testQueueSendBatchModeUsesBatchQueueName(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber(queueName: 'bulk', batchQueueName: 'batch'));

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $contact],
            ['queue_override' => 'batch']
        );

        $capturedStamps = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg, array $stamps) use (&$capturedStamps): Envelope {
                $capturedStamps = $stamps;

                return new Envelope($msg);
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertCount(1, $capturedStamps);
        $this->assertInstanceOf(AmqpStamp::class, $capturedStamps[0]);
        $this->assertEquals('batch', $capturedStamps[0]->getRoutingKey());
    }

    public function testQueueSendBatchModeKeepsContactsForRetryWhenBatchQueueNameIsEmpty(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber(queueName: 'bulk', batchQueueName: null));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $this->twoValidContacts(),
            ['queue_override' => 'batch']
        );

        // Fila batch não configurada é erro de configuração: nunca cai para a fila bulk
        // (enviaria fora do horário comercial) e não consome os contatos
        $this->expectBuildFailure($event, 2, 'fila Batch (horário comercial)');

        $this->mockLogger->expects($this->once())->method('error')
            ->with($this->stringContains('Envio não realizado'));

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testQueueSendBulkModeKeepsContactsForRetryWhenQueueNameIsEmpty(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber(queueName: '', batchQueueName: 'lote'));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $this->twoValidContacts(),
            ['queue_override' => 'bulk']
        );

        $this->expectBuildFailure($event, 2, 'fila Bulk');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testQueueSendFailsAllWhenIntegrationDisabled(): void
    {
        $this->disableIntegration();

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'integração 360dialog está desabilitada');

        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testQueueSendFailsWhenContactHasInvalidPhone(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact(phone: '');
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', [1 => $contact]);

        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');

        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testDirectSendPayloadCarriesPhoneAndTemplate(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber('VALID_API_KEY_12345', 'https://api.360dialog.com/v1/messages'));

        $contact = $this->buildContact('+5511888888888', 5);
        $event   = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            [5 => $contact],
            ['payload_data' => ['list' => [['label' => 'content', 'value' => 'template_teste']]]]
        );

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $item = $capturedBatch->items[0];
        $this->assertInstanceOf(SendWhatsAppMessage::class, $item);
        $this->assertEquals('+5511888888888', $item->phone);
        $this->assertEquals('VALID_API_KEY_12345', $item->apiKey);
        $this->assertEquals('https://api.360dialog.com/v1/messages', $item->baseUrl);
        $this->assertEquals(5, $item->leadId);
    }

    // -------------------------------------------------------------------------
    // Testes: cenários de erro no modo fila (espelhos dos testes de envio direto)
    // -------------------------------------------------------------------------

    public function testQueueSendFailsAllWhenNumberNotFound(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn(null);

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'não existe ou está despublicado');

        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testQueueSendFailsAllWhenApiKeyEmpty(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber(apiKey: ''));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'não tem chave de API');

        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testDirectSendFailsAllWhenNumberIsUnpublished(): void
    {
        $this->enableIntegration();

        $unpublishedNumber = $this->createMock(WhatsAppNumber::class);
        $unpublishedNumber->method('getIsPublished')->willReturn(false);

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($unpublishedNumber);

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'não existe ou está despublicado');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendFailsAllWhenIntegrationFoundButNotPublished(): void
    {
        $this->mockIntegrationsHelper
            ->method('getIntegration')
            ->willReturn($this->makeIntegrationMock(published: false));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'integração 360dialog está desabilitada');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testQueueSendFailsAllWhenIntegrationFoundButNotPublished(): void
    {
        $this->mockIntegrationsHelper
            ->method('getIntegration')
            ->willReturn($this->makeIntegrationMock(published: false));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->expectBuildFailure($event, 2, 'integração 360dialog está desabilitada');

        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    // -------------------------------------------------------------------------
    // Testes: fetchEnabledIntegration chamada apenas uma vez
    // -------------------------------------------------------------------------

    public function testGetIntegrationIsCalledExactlyOnceEvenWhenBaseUrlFallsBackToPluginConfig(): void
    {
        $this->mockIntegrationsHelper
            ->expects($this->once())
            ->method('getIntegration')
            ->willReturn($this->makeIntegrationMock(published: true, baseUrl: 'https://custom.plugin.url/messages'));

        $number = $this->buildWhatsAppNumber('VALID_API_KEY_12345', '');
        $this->mockNumberModel->method('getEntity')->willReturn($number);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: resolveBaseUrl — fallback para plugin config e default
    // -------------------------------------------------------------------------

    public function testBaseUrlFallsBackToPluginConfigWhenNumberHasNoBaseUrl(): void
    {
        $this->enableIntegration(baseUrl: 'https://custom.plugin.url/messages');

        $number = $this->buildWhatsAppNumber('VALID_API_KEY_12345', '');
        $this->mockNumberModel->method('getEntity')->willReturn($number);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertEquals('https://custom.plugin.url/messages', $capturedBatch->items[0]->baseUrl);
    }

    public function testBaseUrlFallsBackToHardcodedDefaultWhenBothNumberAndPluginConfigAreEmpty(): void
    {
        $this->enableIntegration(baseUrl: '');

        $number = $this->buildWhatsAppNumber('VALID_API_KEY_12345', '');
        $this->mockNumberModel->method('getEntity')->willReturn($number);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertEquals('https://waba-v2.360dialog.io/messages', $capturedBatch->items[0]->baseUrl);
    }

    // -------------------------------------------------------------------------
    // Testes: envio direto com Redis configurado
    // -------------------------------------------------------------------------

    public function testDirectSendWithRedisDispatchesToBusNotHandler(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        // Handler NÃO deve ser chamado diretamente
        $this->mockHandler->expects($this->never())->method('__invoke');

        // Bus deve ser chamado UMA vez com SendWhatsAppDirectBatchMessage contendo 1 item
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(function ($msg) {
                return $msg instanceof SendWhatsAppDirectBatchMessage && count($msg->items) === 1;
            }))
            ->willReturn(new Envelope(new \stdClass()));

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $subscriber = $this->makeSubscriber('redis://localhost:6379');
        $subscriber->onCampaignTriggerAction($event);
    }

    public function testDirectSendWithRedisNeverSleeps(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contacts = [
            1 => $this->buildContact('+5511999999991', 1),
            2 => $this->buildContact('+5511999999992', 2),
            3 => $this->buildContact('+5511999999993', 3),
        ];

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            $contacts,
            ['batch_limit' => 1, 'send_delay' => 5]
        );

        // Um único dispatch de SendWhatsAppDirectBatchMessage com 3 itens e parâmetros corretos
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(function ($msg) {
                return $msg instanceof SendWhatsAppDirectBatchMessage
                    && count($msg->items) === 3
                    && $msg->batchLimit === 1
                    && $msg->sendDelay === 5.0;
            }))
            ->willReturn(new Envelope(new \stdClass()));

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(3))->method('pass');

        $start      = microtime(true);
        $subscriber = $this->makeSubscriber('redis://localhost:6379');
        $subscriber->onCampaignTriggerAction($event);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed, 'CampaignSubscriber nunca deve dormir ao usar Redis');
    }

    // -------------------------------------------------------------------------
    // Testes: buildPayloadFromConfig — cobre os `continue` no loop
    // -------------------------------------------------------------------------

    public function testPayloadSkipsNonArrayItemsButKeepsValidOnes(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact], [
            'payload_data' => [
                'list' => [
                    'not_an_array',
                    ['label' => 'content', 'value' => 'tpl'],
                ],
            ],
        ]);

        $capturedPayload = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedPayload): void {
                $capturedPayload = $batch->items[0]->payloadData;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertArrayHasKey('content', $capturedPayload);
    }

    public function testPayloadSkipsItemsMissingLabelOrValue(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact], [
            'payload_data' => [
                'list' => [
                    ['value' => 'sem_label'],
                    ['label' => 'content', 'value' => 'tpl'],
                ],
            ],
        ]);

        $capturedPayload = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedPayload): void {
                $capturedPayload = $batch->items[0]->payloadData;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertArrayHasKey('content', $capturedPayload);
        $this->assertArrayNotHasKey('', $capturedPayload);
    }

    public function testPayloadSkipsItemsWithEmptyLabel(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact], [
            'payload_data' => [
                'list' => [
                    ['label' => '   ', 'value' => 'v1'],
                    ['label' => 'content', 'value' => 'tpl'],
                ],
            ],
        ]);

        $capturedPayload = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedPayload): void {
                $capturedPayload = $batch->items[0]->payloadData;
            });

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertArrayHasKey('content', $capturedPayload);
        $this->assertArrayNotHasKey('', $capturedPayload);
        $this->assertArrayNotHasKey('   ', $capturedPayload);
    }

    public function testDirectSendWithNullTransportUsesDirectBatchHandler(): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $this->mockDirectBatchHandler->expects($this->once())->method('__invoke');
        $this->mockBus->expects($this->never())->method('dispatch');
        $this->mockHandler->expects($this->never())->method('__invoke');

        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $subscriber = $this->makeSubscriber('null://null');
        $subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: validação E.164
    // -------------------------------------------------------------------------

    /**
     * @dataProvider validE164Provider
     */
    public function testDirectSendAcceptsValidE164Phone(string $phone): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact(phone: $phone);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $this->mockDirectBatchHandler->expects($this->once())->method('__invoke');

        $event->expects($this->never())->method('fail');
        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validE164Provider(): array
    {
        return [
            'brasil celular'                  => ['+5511999999999'],
            'brasil fixo'                     => ['+551133334444'],
            'EUA'                             => ['+12025551234'],
            'mínimo 7 dígitos'                => ['+1234567'],
            'máximo 15 dígitos'               => ['+123456789012345'],
            // Normalizados automaticamente
            'com espaços (caso produção)'     => ['+55 44 999067833'],
            'com espaços brasil celular'      => ['+55 11 99999 9999'],
            'com traços'                      => ['+55-11-99999-9999'],
            'com parênteses e espaços'        => ['+55 (11) 98765-4321'],
            // BR sem "+55" — completado automaticamente (normalizePhone), caso real de IES
            '11 dígitos sem código de país'   => ['44988291870'],
            '11 dígitos sem código de país 2' => ['44991380510'],
            '10 dígitos sem código de país'   => ['4433221100'],
            '"55" sem o "+" na frente'        => ['5511999999999'],
        ];
    }

    /**
     * @dataProvider invalidE164Provider
     */
    public function testDirectSendRejectsInvalidE164Phone(string $phone): void
    {
        $this->enableIntegration();

        $this->mockNumberModel
            ->method('getEntity')
            ->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact(phone: $phone);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');

        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: correlação campanha → log (v1.1.3)
    // -------------------------------------------------------------------------

    public function testDirectSendMessageCarriesCampaignId(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);
        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertNotNull($capturedBatch);
        $this->assertSame(10, $capturedBatch->items[0]->campaignId);
        $this->assertSame(20, $capturedBatch->items[0]->campaignEventId);
    }

    public function testQueueSendMessageCarriesCampaignId(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $captured = null;
        $this->mockBus
            ->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$captured): \Symfony\Component\Messenger\Envelope {
                $captured = $msg;

                return new \Symfony\Component\Messenger\Envelope($msg);
            });

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', [1 => $contact]);
        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');
        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertNotNull($captured);
        $this->assertSame(10, $captured->campaignId);
        $this->assertSame(20, $captured->campaignEventId);
    }

    /**
     * Se bus->dispatch() lançar exceção, nenhum log 'queued' órfão pode sobrar: o log é
     * gravado antes do dispatch (para o worker nunca consumir antes dele existir) e, na
     * falha, o MESMO log vira 'failed' — um único registro, nunca queued + failed.
     */
    public function testQueueDispatchFailureDoesNotCreateOrphanQueuedLog(): void
    {
        $this->enableIntegration();

        $number = $this->buildWhatsAppNumber();
        $number->method('getQueueName')->willReturn('teste_hsm');
        $this->mockNumberModel->method('getEntity')->willReturn($number);

        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willThrowException(new \RuntimeException('RabbitMQ connection refused'));

        $persistedEntities = [];
        $this->mockEntityManager
            ->method('persist')
            ->willReturnCallback(function (object $entity) use (&$persistedEntities): void {
                $persistedEntities[] = $entity;
            });
        $this->mockEntityManager->method('flush');

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', [1 => $contact]);

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $distinct = array_values(array_unique($persistedEntities, SORT_REGULAR));
        $this->assertCount(1, array_unique(array_map('spl_object_id', $persistedEntities)), 'dispatch falhou: apenas 1 log (o queued que vira failed), sem log órfão');
        $this->assertSame('failed', $distinct[0]->getStatus());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidE164Provider(): array
    {
        return [
            'vazio'                    => [''],
            'só +'                     => ['+'],
            'apenas zeros'             => ['+0000000'],
            'começa com +0'            => ['+0123456789'],
            'curto demais'             => ['+12345'],
            'longo demais'             => ['+1234567890123456'],
            'letras'                   => ['+5511abc9999'],
            // dígitos-só, mas fora do range plausível de BR (não é 10/11 nem 55+10/11)
            'dígitos-só, 9 dígitos'    => ['123456789'],
            'dígitos-só, muito longo'  => ['123456789012345'],
        ];
    }

    /**
     * Garante que o telefone normalizado é passado ao handler, não o original com espaços.
     */
    public function testNormalizedPhoneIsUsedInMessage(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $contact = $this->buildContact('+55 44 999067833', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('fail');
        // Mensagem entregue à fila/envio direto: o contato é decidido na hora
        $event->expects($this->exactly(1))->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertNotNull($capturedBatch);
        $this->assertSame('+5544999067833', $capturedBatch->items[0]->phone);
    }

    /**
     * Caso real reportado por uma IES: números salvos no cadastro do lead sem o "+55"
     * (ex: "44988291870") eram rejeitados como invalid_phone antes desta mudança — agora
     * são completados automaticamente e o disparo segue normalmente.
     */
    public function testBrazilianPhoneWithoutCountryCodeIsCompletedAutomatically(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $contact = $this->buildContact('44988291870', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('fail');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertNotNull($capturedBatch);
        $this->assertSame('+5544988291870', $capturedBatch->items[0]->phone);
    }

    // -------------------------------------------------------------------------
    // Testes: re-execução — resolveFromWebhookLog() com log existente
    // -------------------------------------------------------------------------

    /**
     * Cria um subscriber fresh com o repositório configurado para retornar $log.
     * Necessário porque o setUp configura um stub padrão (willReturn null) que tem
     * precedência sobre expects() adicionados depois — PHPUnit usa o primeiro matcher
     * que satisfaz a chamada.
     */
    private function makeReExecutionSubscriber(MessageLog $log): CampaignSubscriber
    {
        $this->mockMessageLogRepository = $this->createMock(MessageLogRepository::class);
        $this->mockMessageLogRepository
            ->expects($this->once())
            ->method('findByCampaignEventAndLead')
            ->willReturn($log);

        return $this->makeSubscriber();
    }

    /**
     * Re-execução: log existente com status 'sent' → pass() é chamado.
     */
    public function testReExecutionWithSentStatusCallsPass(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_SENT);
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())->method('pass');
        $event->expects($this->never())->method('fail');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log existente com status 'delivered' → pass() é chamado.
     */
    public function testReExecutionWithDeliveredStatusCallsPass(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_DELIVERED);
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())->method('pass');
        $event->expects($this->never())->method('fail');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log existente com status 'read' → pass() é chamado.
     */
    public function testReExecutionWithReadStatusCallsPass(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_READ);
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())->method('pass');
        $event->expects($this->never())->method('fail');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log existente com status 'failed' → passWithError() é chamado
     * (nunca fail(), para não contar no threshold de 10% do core).
     */
    public function testReExecutionWithFailedStatusCallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log existente com status 'dlq' → passWithError() é chamado
     * (nunca fail(), para não contar no threshold de 10% do core).
     */
    public function testReExecutionWithDlqStatusCallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_DLQ);
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log barrado na pré-validação ('invalid') → passWithError com o motivo
     * próprio. A mensagem nunca saiu: pass() faria a campanha seguir como se o contato tivesse
     * recebido, e nenhum envio é refeito.
     */
    public function testReExecutionWithInvalidStatusCallsPassWithErrorAndNeverPass(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_INVALID);
        $log->setErrorMessage('Pré-validação: template "x" não existe neste número');
        $log->setDateSent(new \DateTime());

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.preflight_invalid');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Envio inline com o número pausado por falta de pagamento: nada é enviado e o contato
     * fica com nova tentativa (fail com intervalo) — não é consumido nem vira falha de envio.
     */
    public function testInlineSendWithNumberPausedForPaymentReschedulesWithoutSending(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $config = $this->createMock(PartnerConfigProvider::class);
        $config->method('isPaymentPauseEnabled')->willReturn(true);
        $config->method('getPaymentPauseMinutes')->willReturn(30);
        $pause = new PaymentBlockPauseService(new ArrayAdapter(), $config, $this->createMock(BalanceAlertService::class), new NullLogger());
        $pause->pause('VALID_API_KEY_12345', null, 'blocked');

        $subscriber = $this->makeSubscriber('null://null', $pause);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent(CampaignSubscriber::ACTION_SEND, [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('passWithError');
        $event->expects($this->once())
            ->method('fail')
            ->with($this->anything(), $this->stringContains('falta de pagamento'), $this->isInstanceOf(\DateInterval::class));
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Ação "(legado)" mantém o comportamento anterior: o número pausado não segura o envio
     * inline, e a mensagem sai marcada como legada (sem pré-validação nem pausa no handler).
     */
    public function testLegacyInlineSendIgnoresThePaymentPauseAndMarksTheMessageAsLegacy(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $config = $this->createMock(PartnerConfigProvider::class);
        $config->method('isPaymentPauseEnabled')->willReturn(true);
        $config->method('getPaymentPauseMinutes')->willReturn(30);
        $pause = new PaymentBlockPauseService(new ArrayAdapter(), $config, $this->createMock(BalanceAlertService::class), new NullLogger());
        $pause->pause('VALID_API_KEY_12345', null, 'blocked');

        $captured = null;
        $this->mockDirectBatchHandler->expects($this->once())->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$captured): array {
                $captured = $batch->items[0];

                return [['success' => true]];
            });

        $event = $this->buildPendingEvent(CampaignSubscriber::ACTION_SEND_LEGACY, [1 => $this->buildContact('+5511999999999', 1)]);
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('pass');

        $this->makeSubscriber('null://null', $pause)->onCampaignTriggerAction($event);

        $this->assertTrue($captured->legacy);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function actionVersionProvider(): array
    {
        return [
            'direto legado'   => [CampaignSubscriber::ACTION_SEND_LEGACY, 'onCampaignTriggerAction', true],
            'direto novo'     => [CampaignSubscriber::ACTION_SEND, 'onCampaignTriggerAction', false],
            'rabbitmq legado' => [CampaignSubscriber::ACTION_SEND_QUEUE_LEGACY, 'onCampaignTriggerActionQueue', true],
            'rabbitmq novo'   => [CampaignSubscriber::ACTION_SEND_QUEUE, 'onCampaignTriggerActionQueue', false],
        ];
    }

    /**
     * As duas versões de cada ação usam o mesmo fluxo; só a marca legacy da mensagem muda.
     *
     * @dataProvider actionVersionProvider
     */
    public function testEachActionVersionSendsWithItsLegacyFlag(string $actionKey, string $method, bool $expectedLegacy): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $captured = [];
        $this->mockDirectBatchHandler->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$captured): array {
                array_push($captured, ...$batch->items);

                return [['success' => true]];
            });
        $this->mockBus->method('dispatch')->willReturnCallback(function (object $message) use (&$captured): Envelope {
            if ($message instanceof SendWhatsAppMessage) {
                $captured[] = $message;
            }

            return new Envelope($message);
        });

        $event = $this->buildPendingEvent($actionKey, [1 => $this->buildContact('+5511999999999', 1)]);
        $event->expects($this->once())->method('pass');

        $this->subscriber->{$method}($event);

        $this->assertCount(1, $captured);
        $this->assertSame($expectedLegacy, $captured[0]->legacy);
    }

    /**
     * @return array<string, mixed>
     */
    private function captureInlinePayload(array $config, ?Lead $contact = null): array
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $captured = null;
        $this->mockDirectBatchHandler->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$captured): array {
                $captured = $batch->items[0];

                return [['success' => true]];
            });

        $event = $this->buildPendingEvent(CampaignSubscriber::ACTION_SEND, [1 => $contact ?? $this->buildContact()], $config);
        $event->expects($this->once())->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertNotNull($captured, 'A mensagem deveria ter sido montada.');

        return $captured->payloadData;
    }

    /**
     * Formulário guiado (ações novas): template, idioma, variáveis, mídia e botões viram os
     * mesmos pares que o Payload Data manual produzia — o envio não muda.
     */
    public function testGuidedTemplateFieldsBecomeTheUsualPayload(): void
    {
        $contact = $this->createMock(Lead::class);
        $contact->method('getLeadPhoneNumber')->willReturn('+5511999999999');
        $contact->method('getId')->willReturn(1);
        $contact->method('getProfileFields')->willReturn(['firstname' => 'Maria']);

        $payload = $this->captureInlinePayload([
            'payload_data' => [],
            'hsm_template' => 'boas_vindas',
            'hsm_language' => 'pt_BR',
            'hsm_params'   => json_encode([
                'header'  => 'https://cdn.example.com/banner.jpg',
                'body'    => ['{contactfield=firstname}', 'Direito'],
                'buttons' => ['1' => ['type' => 'url', 'value' => 'abc123']],
            ]),
        ], $contact);

        $this->assertSame('boas_vindas', $payload['content']);
        $this->assertSame('pt_BR', $payload['language']);
        $this->assertSame('{{1}},{{2}}', $payload['vars']);
        $this->assertSame('Maria', $payload['{{1}}']);
        $this->assertSame('Direito', $payload['{{2}}']);
        $this->assertSame('https://cdn.example.com/banner.jpg', $payload['url_arquivo']);
        $this->assertSame(',url', $payload['buttons'], 'Botão 0 sem variável fica com posição vazia.');
        $this->assertSame(',abc123', $payload['buttons_vars']);
        $this->assertSame(['{{1}}' => '{contactfield=firstname}'], $payload['_tokens']);
    }

    public function testGuidedFieldsWithoutLanguageDefaultToPtBrAndKeepAdvancedPairs(): void
    {
        $payload = $this->captureInlinePayload([
            'hsm_template' => 'promo',
            'hsm_language' => '',
            'hsm_params'   => '',
            'payload_data' => ['list' => [
                ['label' => 'limited_time_offer', 'value' => '2026-12-31 23:59:00'],
                ['label' => 'content', 'value' => 'outro_template'],
            ]],
        ]);

        $this->assertSame('promo', $payload['content'], 'Campo guiado tem prioridade sobre rótulo repetido no avançado.');
        $this->assertSame('pt_BR', $payload['language']);
        $this->assertSame('2026-12-31 23:59:00', $payload['limited_time_offer']);
        $this->assertSame('', $payload['vars'], 'vars vazio explícito: rótulo avançado não vira variável do body.');
    }

    /**
     * Variável com origem "Campo do contato": resolvida por contato no envio, com o formato de
     * data do idioma do template e o cálculo em dias; a origem entra como dica da pré-validação.
     */
    public function testGuidedVariableFromContactFieldIsResolvedPerContact(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $contact = $this->createMock(Lead::class);
        $contact->method('getLeadPhoneNumber')->willReturn('+5511999999999');
        $contact->method('getId')->willReturn(1);
        $contact->method('getProfileFields')->willReturn(['prova_data' => '2026-12-25']);
        $contact->method('getFields')->willReturn(['core' => ['prova_data' => ['value' => '2026-12-25']]]);
        $contact->method('getFieldValue')->willReturnCallback(static fn (string $alias) => 'prova_data' === $alias ? '2026-12-25' : null);
        $contact->method('getField')->willReturnCallback(static fn (string $alias) => 'prova_data' === $alias ? ['type' => 'date'] : false);

        $captured = null;
        $this->mockDirectBatchHandler->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$captured): array {
                $captured = $batch->items[0];

                return [['success' => true]];
            });

        $subscriber = new CampaignSubscriber(
            $this->mockIntegrationsHelper,
            $this->mockBus,
            $this->mockLogger,
            $this->mockNumberModel,
            $this->mockHandler,
            $this->mockEntityManager,
            $this->mockDirectBatchHandler,
            $this->mockMessageLogRepository,
            $this->createMock(LeadEventLogWriter::class),
            'null://null',
            null,
            new TemplateVariableResolver($this->createMock(\Mautic\LeadBundle\Model\LeadModel::class)),
        );

        $event = $this->buildPendingEvent(CampaignSubscriber::ACTION_SEND, [1 => $contact], [
            'payload_data' => [],
            'hsm_template' => 'lembrete_prova',
            'hsm_language' => 'pt_BR',
            'hsm_params'   => json_encode(['body' => [
                ['source' => 'field', 'field' => 'prova_data', 'dateOffsetDays' => '-1'],
                ['source' => 'static', 'value' => 'Sala 3'],
            ]]),
        ]);
        $event->expects($this->once())->method('pass');

        $subscriber->onCampaignTriggerAction($event);

        $this->assertSame('24/12/2026', $captured->payloadData['{{1}}']);
        $this->assertSame('Sala 3', $captured->payloadData['{{2}}']);
        $this->assertSame(['{{1}}' => '{contactfield=prova_data}'], $captured->payloadData['_tokens']);
    }

    public function testGuidedActionWithoutTemplateIsABuildErrorNotASend(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $event = $this->buildPendingEvent(CampaignSubscriber::ACTION_SEND, [1 => $this->buildContact()], [
            'payload_data' => [],
            'hsm_template' => '',
            'hsm_params'   => '{"body":["x"]}',
        ]);
        $event->expects($this->never())->method('pass');
        $event->expects($this->once())->method('fail');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log com status 'pending_webhook' dentro do timeout → pass() sem reenvio.
     * Deixar o contato sem decisão faria o core lançar LogNotProcessedException e abortar
     * o lote inteiro.
     */
    public function testReExecutionWithPendingWebhookWithinTimeoutPassesWithoutResending(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_PENDING_WEBHOOK);
        $log->setDateSent(new \DateTime('-1 minute'));

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->once())->method('pass');
        $event->expects($this->never())->method('fail');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Re-execução: log com status 'pending_webhook' além do timeout → passWithError()
     * é chamado (nunca fail(), para não contar no threshold de 10% do core).
     */
    public function testReExecutionWithPendingWebhookTimedOutCallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_PENDING_WEBHOOK);
        $log->setDateSent(new \DateTime('-2 hours'));

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_timeout');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: restrição Meta (131049/130472/131050/131026) → passWithError() com a
    // razão 'meta_restricted' vs 'webhook_failed' genérico. Desde a remoção de fail()/
    // failAll() do CampaignSubscriber (ver classe), TODO caminho de falha usa
    // passWithError()/passAllWithError() — a distinção aqui é apenas a razão passada,
    // não mais "conta ou não conta para o threshold" (nada mais conta).
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{int}>
     */
    public static function metaRestrictionCodeProvider(): iterable
    {
        yield 'healthy ecosystem engagement' => [131049];
        yield 'user is part of an experiment' => [130472];
        yield 'recipient opted out of marketing' => [131050];
        yield 'message undeliverable' => [131026];
    }

    /**
     * Status 'failed' com código de restrição Meta conhecido →
     * passWithError() é chamado, fail() NUNCA é chamado (não deve contar para o
     * limite de 10% de CampaignEventSubscriber::onEventFailed do core).
     *
     * @dataProvider metaRestrictionCodeProvider
     */
    public function testReExecutionWithFailedStatusAndMetaRestrictionCodeCallsPassWithError(int $webhookErrorCode): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());
        $log->setWebhookErrorCode($webhookErrorCode);

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.meta_restricted');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Status 'dlq' com código de restrição Meta conhecido também deve
     * resultar em passWithError(), não só o status 'failed'.
     *
     * @dataProvider metaRestrictionCodeProvider
     */
    public function testReExecutionWithDlqStatusAndMetaRestrictionCodeCallsPassWithError(int $webhookErrorCode): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_DLQ);
        $log->setDateSent(new \DateTime());
        $log->setWebhookErrorCode($webhookErrorCode);

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.meta_restricted');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Status 'failed' com código de erro técnico (não é restrição Meta) →
     * continua chamando passWithError() com a razão genérica 'webhook_failed'
     * (nunca fail() — todo caminho de falha do plugin usa passWithError() para
     * não contar no threshold de 10% do core; bugs reais continuam visíveis via
     * metadata['failed']=1 na timeline/UI e via o log persistido em message_log).
     */
    public function testReExecutionWithFailedStatusAndTechnicalErrorCodeCallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());
        $log->setWebhookErrorCode(132001); // HTTP 404: Template name does not exist

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Status 'failed' sem nenhum webhook_error_code (null) → continua
     * chamando passWithError() com a razão genérica 'webhook_failed', não deve
     * ser tratado como restrição Meta por engano.
     */
    public function testReExecutionWithFailedStatusAndNullErrorCodeCallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());
        $log->setWebhookErrorCode(null);

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * http_status_code=200 (envio síncrono aceito pela 360dialog) sozinho
     * NUNCA deve disparar a razão 'meta_restricted' — só o webhook_error_code importa.
     * Aqui o status é 'failed' com http_status_code=200 mas um webhook_error_code que
     * NÃO está na lista de restrição Meta (ex: 131000 "Something went wrong", visto nos
     * dados reais) → passWithError() é chamado com a razão genérica 'webhook_failed'.
     */
    public function testHttp200AloneDoesNotTriggerMetaRestrictedReasonWithoutRestrictionCode(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());
        $log->setHttpStatusCode(200);
        $log->setWebhookErrorCode(131000); // "Something went wrong" — não é restrição Meta

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Fronteira do 131026: um código vizinho/parecido (131027, inexistente
     * na lista) NÃO deve disparar a razão 'meta_restricted' — a comparação é estrita
     * (in_array com $strict=true), então só o código exato 131026 é tratado como
     * restrição Meta. Evita falso positivo por confusão com códigos próximos da
     * mesma família 1310xx; passWithError() é chamado com a razão genérica 'webhook_failed'.
     */
    public function testReExecutionWithCodeAdjacentTo131026CallsPassWithErrorGenericReason(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_FAILED);
        $log->setDateSent(new \DateTime());
        $log->setHttpStatusCode(200);
        $log->setWebhookErrorCode(131027); // código vizinho, não é 131026

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.webhook_failed');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    /**
     * Fronteira do 131026: confirma que o código exato 131026, mesmo
     * vindo com status 'dlq' (mensagens que esgotaram retry e foram para a DLQ),
     * continua sendo tratado como restrição Meta, não como falha técnica — a DLQ aqui
     * só significa "esgotou tentativas", a causa raiz continua sendo entrega recusada
     * pela Meta, não bug do nosso lado.
     */
    public function testReExecutionWithMessageUndeliverableAndHttp200CallsPassWithError(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $log = new MessageLog();
        $log->setStatus(MessageLog::STATUS_DLQ);
        $log->setDateSent(new \DateTime());
        $log->setHttpStatusCode(200);
        $log->setWebhookErrorCode(131026);

        $subscriber = $this->makeReExecutionSubscriber($log);

        $contact = $this->buildContact('+5511999999999', 1);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $contact]);

        $event->expects($this->never())->method('pass');
        $event->expects($this->never())->method('fail');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.meta_restricted');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: erro de montagem nunca envia nem consome contatos
    // -------------------------------------------------------------------------

    /**
     * Caso de produção (2026-10-08): o SortableListTransformer do core grava valores só
     * com dígitos como int ("vars" => 1). trim(int) lançava TypeError com strict_types, o
     * que no kickoff consumia o contato em silêncio.
     */
    public function testNumericPayloadValueSavedAsIntByCoreIsSentAsString(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('+5511999999999', 1)],
            ['payload_data' => ['list' => [
                ['label' => 'content', 'value' => 'cap_ops_manual'],
                ['label' => '1', 'value' => 'Marlon'],
                ['label' => 'vars', 'value' => 1],
            ]]]
        );

        $captured = null;
        $this->mockBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$captured): Envelope {
                $captured = $msg;

                return new Envelope($msg);
            });
        $event->expects($this->never())->method('fail');

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertSame('1', $captured->payloadData['vars']);
        $this->assertSame('Marlon', $captured->payloadData['1']);
        $this->assertSame('cap_ops_manual', $captured->templateName);
    }

    public function testNumericPayloadLabelIsAccepted(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('+5511999999999', 1)],
            ['payload_data' => ['list' => [
                ['label' => 'content', 'value' => 'tpl'],
                ['label' => 2, 'value' => 'x'],
                ['label' => 'vars', 'value' => '2'],
            ]]]
        );

        $this->mockBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(fn (SendWhatsAppMessage $msg): Envelope => new Envelope($msg));
        $event->expects($this->never())->method('fail');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testPayloadWithoutTemplateNameKeepsContactsForRetry(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $this->twoValidContacts(),
            ['payload_data' => ['list' => [['label' => 'vars', 'value' => '']]]]
        );

        $this->expectBuildFailure($event, 2, 'não têm o item "content"');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testVarsReferencingMissingItemKeepsContactsForRetry(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp',
            $this->twoValidContacts(),
            ['payload_data' => ['list' => [
                ['label' => 'content', 'value' => 'tpl'],
                ['label' => 'nome', 'value' => '{contactfield=firstname}'],
                ['label' => 'vars', 'value' => 'nome,curso'],
            ]]]
        );

        $this->expectBuildFailure($event, 2, 'referencia "curso"');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testTemplateNameEmptyAfterTokensKeepsContactsForRetry(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        // Template vindo de campo do contato que está vazio
        $contacts = [];
        foreach ([1 => '+5511999999999', 2 => '+5511988888888'] as $id => $phone) {
            $contact = $this->createMock(Lead::class);
            $contact->method('getLeadPhoneNumber')->willReturn($phone);
            $contact->method('getId')->willReturn($id);
            $contact->method('getProfileFields')->willReturn(['template_hsm' => '']);
            $contacts[$id] = $contact;
        }

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            $contacts,
            ['payload_data' => ['list' => [['label' => 'content', 'value' => '{contactfield=template_hsm}']]]]
        );

        $this->expectBuildFailure($event, 2, 'ficou vazio para o contato #1');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    /**
     * Qualquer exceção inesperada na montagem (inclusive \Error) aborta o lote inteiro
     * antes do envio: o contato 1, já montado, também não é enviado — sem envio parcial.
     */
    public function testUnexpectedErrorWhileBuildingSendsNothingAndKeepsAllContacts(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $broken = $this->createMock(Lead::class);
        $broken->method('getLeadPhoneNumber')->willReturn('+5511977777777');
        $broken->method('getId')->willReturn(2);
        $broken->method('getProfileFields')->willThrowException(new \TypeError('boom'));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('+5511999999999', 1), 2 => $broken]
        );

        $this->expectBuildFailure($event, 2, 'Erro inesperado ao montar o envio: boom');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    /**
     * Telefone inválido é problema do contato (repetir não resolve): continua encerrado
     * com passWithError. Um erro de montagem no mesmo lote só falha os não decididos.
     */
    public function testInvalidPhoneIsStillClosedWhileBuildErrorFailsOnlyUndecidedContacts(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $broken = $this->createMock(Lead::class);
        $broken->method('getLeadPhoneNumber')->willReturn('+5511977777777');
        $broken->method('getId')->willReturn(2);
        $broken->method('getProfileFields')->willThrowException(new \RuntimeException('boom'));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('123', 1), 2 => $broken]
        );

        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');
        $event->expects($this->once())->method('fail')
            ->with($this->anything(), $this->stringContains('boom'), $this->isInstanceOf(\DateInterval::class));
        $this->mockBus->expects($this->never())->method('dispatch');

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    /**
     * Contato com mensagem já em trânsito é decidido com pass() antes do erro de montagem
     * de outro contato — não recebe fail(), senão seria reenviado na nova tentativa.
     */
    public function testBuildErrorDoesNotFailContactStillWaitingForWebhook(): void
    {
        $pendingLog = $this->createMock(MessageLog::class);
        $pendingLog->method('getStatus')->willReturn(MessageLog::STATUS_PENDING_WEBHOOK);
        $pendingLog->method('getDateSent')->willReturn(new \DateTime());

        $this->mockMessageLogRepository = $this->createMock(MessageLogRepository::class);
        $this->mockMessageLogRepository->method('findByCampaignEventAndLead')
            ->willReturnCallback(fn (int $eventId, int $leadId) => 1 === $leadId ? $pendingLog : null);
        $subscriber = $this->makeSubscriber();

        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $broken = $this->createMock(Lead::class);
        $broken->method('getLeadPhoneNumber')->willReturn('+5511977777777');
        $broken->method('getId')->willReturn(2);
        $broken->method('getProfileFields')->willThrowException(new \RuntimeException('boom'));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('+5511999999999', 1), 2 => $broken]
        );

        $event->expects($this->once())->method('fail');
        $event->expects($this->once())->method('pass');
        $this->mockBus->expects($this->never())->method('dispatch');

        $subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testBuildErrorDoesNotFailContactAlreadyResolvedByWebhook(): void
    {
        $sentLog = $this->createMock(MessageLog::class);
        $sentLog->method('getStatus')->willReturn(MessageLog::STATUS_DELIVERED);

        $this->mockMessageLogRepository = $this->createMock(MessageLogRepository::class);
        $this->mockMessageLogRepository->method('findByCampaignEventAndLead')
            ->willReturnCallback(fn (int $eventId, int $leadId) => 1 === $leadId ? $sentLog : null);
        $subscriber = $this->makeSubscriber();

        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $broken = $this->createMock(Lead::class);
        $broken->method('getLeadPhoneNumber')->willReturn('+5511977777777');
        $broken->method('getId')->willReturn(2);
        $broken->method('getProfileFields')->willThrowException(new \RuntimeException('boom'));

        $event = $this->buildPendingEvent(
            'dialoghsm.send_whatsapp_queue',
            [1 => $this->buildContact('+5511999999999', 1), 2 => $broken]
        );

        $event->expects($this->once())->method('pass');
        $event->expects($this->once())->method('fail');

        $subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testBuildErrorIsLoggedWithCampaignContext(): void
    {
        $this->disableIntegration();

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->mockLogger->expects($this->once())->method('error')
            ->with(
                $this->stringContains('Envio não realizado'),
                $this->callback(fn (array $ctx): bool => 10 === $ctx['campaign_id']
                    && 20 === $ctx['campaign_event_id']
                    && 2 === $ctx['contacts']
                    && str_contains($ctx['reason'], 'integração'))
            );

        $this->subscriber->onCampaignTriggerActionQueue($event);
    }

    /**
     * Um \Error no handler do envio direto não pode escapar: o TriggerCampaignCommand só
     * captura \Exception e derrubaria o trigger de todas as campanhas.
     */
    public function testDirectBatchHandlerErrorDoesNotEscape(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $this->buildContact('+5511999999999', 1)]);

        $this->mockDirectBatchHandler->method('__invoke')->willThrowException(new \Error('handler quebrou'));
        $this->mockLogger->expects($this->once())->method('error')
            ->with($this->stringContains('Falha ao entregar lote'));

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testRedisDirectDispatchErrorDoesNotEscape(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $subscriber = $this->makeSubscriber('redis://localhost:6379/whatsapp');
        $event      = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $this->buildContact('+5511999999999', 1)]);

        $this->mockBus->method('dispatch')->willThrowException(new \RuntimeException('redis fora'));
        $this->mockLogger->expects($this->once())->method('error')
            ->with($this->stringContains('Falha ao entregar lote'));

        $subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Inline: o resultado síncrono da API marca a ação
    // -------------------------------------------------------------------------

    public function testInlineSendRejectedByTheApiMarksTheContactAsFailed(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        // Contato 1 aceito pela API, contato 2 recusado (ex.: template inexistente)
        $this->mockDirectBatchHandler->method('__invoke')->willReturn([0 => ['success' => true], 1 => ['success' => false]]);

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());
        $event->expects($this->exactly(2))->method('pass');
        $event->expects($this->once())->method('passWithError')->with($this->anything(), 'dialoghsm.campaign.error.send_failed');
        $event->expects($this->never())->method('fail');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testInlineSendAcceptedByTheApiIsNotMarked(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());
        $this->mockDirectBatchHandler->method('__invoke')->willReturn([0 => ['success' => true], 1 => ['success' => true]]);

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());
        $event->expects($this->never())->method('passWithError');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    // -------------------------------------------------------------------------
    // Testes: "Enviar para" — telefone do destinatário vindo de um campo do contato
    // -------------------------------------------------------------------------

    public function testDirectSendUsesRecipientPhoneFieldInsteadOfMainPhone(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 7, ['telefone_responsavel' => '(44) 98888-7777']);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [7 => $contact], [
            CampaignSubscriber::RECIPIENT_PHONE_FIELD => 'telefone_responsavel',
        ]);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $event->expects($this->once())->method('pass');

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertSame('+5544988887777', $capturedBatch->items[0]->phone);
    }

    public function testRecipientPhoneFieldEmptyFailsWithoutFallingBackToMainPhone(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        // Contato com celular válido, mas sem o telefone do responsável: não pode ir para o aluno
        $contact = $this->buildContact('+5511999999999', 8, ['telefone_responsavel' => '']);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [8 => $contact], [
            CampaignSubscriber::RECIPIENT_PHONE_FIELD => 'telefone_responsavel',
        ]);

        $event->expects($this->once())
            ->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.invalid_phone');
        $event->expects($this->never())->method('pass');
        $this->mockDirectBatchHandler->expects($this->never())->method('__invoke');

        $this->subscriber->onCampaignTriggerAction($event);
    }

    public function testEmptyRecipientPhoneFieldKeepsMainPhone(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 9, ['telefone_responsavel' => '+5544988887777']);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp', [9 => $contact], [
            CampaignSubscriber::RECIPIENT_PHONE_FIELD => '',
        ]);

        $capturedBatch = null;
        $this->mockDirectBatchHandler
            ->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): void {
                $capturedBatch = $batch;
            });

        $this->subscriber->onCampaignTriggerAction($event);

        $this->assertSame('+5511999999999', $capturedBatch->items[0]->phone);
    }

    public function testQueueSendUsesRecipientPhoneField(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());

        $contact = $this->buildContact('+5511999999999', 10, ['telefone_responsavel' => '5544988887777']);
        $event   = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', [10 => $contact], [
            CampaignSubscriber::RECIPIENT_PHONE_FIELD => 'telefone_responsavel',
        ]);

        $capturedMessage = null;
        $this->mockBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (SendWhatsAppMessage $msg) use (&$capturedMessage): Envelope {
                $capturedMessage = $msg;

                return new Envelope($msg);
            });

        $this->subscriber->onCampaignTriggerActionQueue($event);

        $this->assertSame('+5544988887777', $capturedMessage->phone);
        $this->assertSame(10, $capturedMessage->leadId);
    }

    // -------------------------------------------------------------------------
    // Testes: DNC no WhatsApp
    // -------------------------------------------------------------------------

    public function testDirectSendSkipsDncContactWithPassWithErrorAndDiscardLog(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());
        $subscriber = $this->makeSubscriber(dncChecker: $this->dncCheckerFor([2]));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', $this->twoValidContacts());

        $capturedBatch = null;
        $this->mockDirectBatchHandler->expects($this->once())->method('__invoke')
            ->willReturnCallback(function (SendWhatsAppDirectBatchMessage $batch) use (&$capturedBatch): array {
                $capturedBatch = $batch;

                return [['success' => true]];
            });

        $persisted = [];
        $this->mockEntityManager->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $event->expects($this->once())->method('pass');
        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.dnc');
        $event->expects($this->never())->method('fail');

        $subscriber->onCampaignTriggerAction($event);

        $this->assertCount(1, $capturedBatch->items);
        $this->assertSame(1, $capturedBatch->items[0]->leadId);

        $this->assertCount(1, $persisted);
        $this->assertInstanceOf(MessageLog::class, $persisted[0]);
        $this->assertSame(2, $persisted[0]->getLeadId());
        $this->assertSame(MessageLog::STATUS_DLQ, $persisted[0]->getStatus());
        $this->assertSame(WhatsAppDncChecker::DISCARD_REASON, $persisted[0]->getErrorMessage());
    }

    public function testQueueSendDoesNotDispatchDncContact(): void
    {
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());
        $subscriber = $this->makeSubscriber(dncChecker: $this->dncCheckerFor([1, 2]));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp_queue', $this->twoValidContacts());

        $this->mockBus->expects($this->never())->method('dispatch');
        $event->expects($this->never())->method('pass');
        $event->expects($this->exactly(2))->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.dnc');

        $subscriber->onCampaignTriggerActionQueue($event);
    }

    public function testInlineDiscardByHandlerForDncUsesDncReason(): void
    {
        // DNC marcado entre a montagem e o envio: o handler descarta e devolve dnc=true.
        $this->enableIntegration();
        $this->mockNumberModel->method('getEntity')->willReturn($this->buildWhatsAppNumber());
        $subscriber = $this->makeSubscriber(dncChecker: $this->dncCheckerFor([]));

        $event = $this->buildPendingEvent('dialoghsm.send_whatsapp', [1 => $this->buildContact('+5511999999999', 1)]);

        $this->mockDirectBatchHandler->method('__invoke')
            ->willReturn([['success' => false, 'discarded' => true, 'dnc' => true]]);

        $event->expects($this->once())->method('passWithError')
            ->with($this->anything(), 'dialoghsm.campaign.error.dnc');

        $subscriber->onCampaignTriggerAction($event);
    }
}
