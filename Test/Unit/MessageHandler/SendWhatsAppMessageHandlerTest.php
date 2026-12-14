<?php
declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\DialogHSMBundle\Api\DialogHSMApi;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\DialogHSMBundle\Entity\MessageLogRepository;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumberRepository;
use MauticPlugin\DialogHSMBundle\Exception\TransientApiException;
use MauticPlugin\DialogHSMBundle\Message\SendWhatsAppMessage;
use MauticPlugin\DialogHSMBundle\MessageHandler\SendWhatsAppMessageHandler;
use MauticPlugin\DialogHSMBundle\Service\BulkRateLimiter;
use MauticPlugin\DialogHSMBundle\Service\CampaignActivityChecker;
use MauticPlugin\DialogHSMBundle\Service\LeadEventLogWriter;
use MauticPlugin\DialogHSMBundle\Service\PartnerConfigProvider;
use MauticPlugin\DialogHSMBundle\Service\RedisContactCache;
use MauticPlugin\DialogHSMBundle\Service\WhatsAppDncChecker;
use MauticPlugin\DialogHSMBundle\Service\WorkerQueueContext;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class SendWhatsAppMessageHandlerTest extends TestCase
{
    private DialogHSMApi&MockObject $mockApi;
    private EntityManagerInterface&MockObject $mockEntityManager;
    private LoggerInterface&MockObject $mockLogger;
    private LeadModel&MockObject $mockLeadModel;
    private Lead&MockObject $mockLead;
    private MessageLogRepository&MockObject $mockMessageLogRepository;
    private BulkRateLimiter&MockObject $mockRateLimiter;
    private IntegrationsHelper&MockObject $mockIntegrationsHelper;
    private RedisContactCache&MockObject $mockContactCache;
    private WhatsAppNumberRepository&MockObject $mockWhatsAppNumberRepository;
    private LeadEventLogWriter&MockObject $mockLeadEventLogWriter;
    private CampaignActivityChecker&MockObject $mockCampaignActivityChecker;
    private WorkerQueueContext $queueContext;
    private MessageBusInterface&MockObject $mockBus;
    private string $campaignStatus = CampaignActivityChecker::ACTIVE;
    private SendWhatsAppMessageHandler $handler;

    protected function setUp(): void
    {
        $this->mockApi                  = $this->createMock(DialogHSMApi::class);
        $this->mockEntityManager        = $this->createMock(EntityManagerInterface::class);
        $this->mockLogger               = $this->createMock(LoggerInterface::class);
        $this->mockLeadModel            = $this->createMock(LeadModel::class);
        $this->mockLead                 = $this->createMock(Lead::class);
        $this->mockMessageLogRepository = $this->createMock(MessageLogRepository::class);
        $this->mockRateLimiter          = $this->createMock(BulkRateLimiter::class);
        $this->mockIntegrationsHelper   = $this->createMock(IntegrationsHelper::class);
        $this->mockContactCache         = $this->createMock(RedisContactCache::class);
        $this->mockWhatsAppNumberRepository = $this->createMock(WhatsAppNumberRepository::class);
        $this->mockLeadEventLogWriter    = $this->createMock(LeadEventLogWriter::class);
        $this->mockCampaignActivityChecker = $this->createMock(CampaignActivityChecker::class);
        $this->mockCampaignActivityChecker->method('getStatus')->willReturnCallback(fn () => $this->campaignStatus);
        $this->queueContext = new WorkerQueueContext();
        $this->mockBus      = $this->createMock(MessageBusInterface::class);

        // Default: getIntegration throws (fail-open → DEFAULT_MAX_RECORDS=10000)
        $this->mockIntegrationsHelper->method('getIntegration')->willThrowException(new \RuntimeException('not configured'));

        $this->handler = new SendWhatsAppMessageHandler(
            $this->mockApi,
            $this->mockEntityManager,
            $this->mockLogger,
            $this->mockLeadModel,
            $this->mockMessageLogRepository,
            $this->mockRateLimiter,
            $this->mockIntegrationsHelper,
            $this->mockContactCache,
            $this->mockWhatsAppNumberRepository,
            $this->mockLeadEventLogWriter,
            $this->mockCampaignActivityChecker,
            $this->queueContext,
            $this->mockBus,
        );
    }

    private function makeMessage(int $leadId = 1, string $whatsAppNumberName = ''): SendWhatsAppMessage
    {
        return new SendWhatsAppMessage(
            leadId:             $leadId,
            phone:              '11999999999',
            apiKey:             'API_KEY',
            baseUrl:            'https://api.360dialog.com/v1/messages',
            payloadData:        ['content' => 'nome_template', 'language' => 'pt_BR'],
            templateName:       'nome_template',
            whatsAppNumberName: $whatsAppNumberName,
        );
    }

    private function makeMessageWithCampaign(int $leadId = 1, int $campaignEventId = 42): SendWhatsAppMessage
    {
        return new SendWhatsAppMessage(
            leadId:           $leadId,
            phone:            '11999999999',
            apiKey:           'API_KEY',
            baseUrl:          'https://api.360dialog.com/v1/messages',
            payloadData:      ['content' => 'nome_template', 'language' => 'pt_BR'],
            templateName:     'nome_template',
            campaignId:       10,
            campaignEventId:  $campaignEventId,
        );
    }

    private function makeExistingLog(string $status, string $wamid = 'wamid.abc123', ?\DateTimeInterface $dateSent = null): MessageLog
    {
        $log = new MessageLog();
        $log->setStatus($status);
        $log->setWamid($wamid);
        if ($dateSent !== null) {
            $log->setDateSent($dateSent);
        }

        return $log;
    }

    // -------------------------------------------------------------------------
    // Testes: fluxo principal (log + atualização de campos)
    // -------------------------------------------------------------------------

    public function testHandleSuccess(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => ['id' => 'abc'], 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockEntityManager->expects($this->once())->method('persist');
        $this->mockEntityManager->expects($this->once())->method('flush');
        $this->mockLeadModel->expects($this->once())->method('setFieldValues');
        $this->mockLeadModel->expects($this->once())->method('saveEntity');
        $this->mockMessageLogRepository->expects($this->once())->method('prune');

        ($this->handler)($this->makeMessage());
    }

    public function testHandleHttpError(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'HTTP 400: Bad Request', 'http_status' => 400, 'retryable' => false]);

        $this->mockEntityManager->expects($this->once())->method('persist');
        $this->mockEntityManager->expects($this->once())->method('flush');
        $this->mockLeadModel->expects($this->once())->method('setFieldValues');
        $this->mockLeadModel->expects($this->once())->method('saveEntity');
        $this->mockMessageLogRepository->expects($this->once())->method('prune');

        ($this->handler)($this->makeMessage());
    }

    public function testHandleRequestExceptionTransientThrows(): void
    {
        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'Network error', 'http_status' => null, 'retryable' => true]);

        // Erro transitório: não deve persistir log nem atualizar contato — o Messenger vai fazer retry
        $this->mockEntityManager->expects($this->never())->method('persist');
        $this->mockLeadModel->expects($this->never())->method('setFieldValues');

        $this->expectException(TransientApiException::class);

        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Testes: valores enviados ao LeadModel
    // -------------------------------------------------------------------------

    public function testSuccessUpdatesContactFieldWithSentStatus(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => ['id' => 'abc'], 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $capturedFields = null;
        $this->mockLeadModel
            ->method('setFieldValues')
            ->willReturnCallback(function (Lead $lead, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        ($this->handler)($this->makeMessage(leadId: 42));

        $this->assertEquals('pending_webhook', $capturedFields['dialoghsm_status']);
        $this->assertEquals('HTTP 200: OK', $capturedFields['dialoghsm_last_response']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $capturedFields['dialoghsm_last_sent'],
            'dialoghsm_last_sent deve estar no formato Y-m-d H:i:s'
        );
    }

    public function testFailureUpdatesContactFieldWithFailedStatus(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'HTTP 400: Bad Request', 'http_status' => 400, 'retryable' => false]);

        $capturedFields = null;
        $this->mockLeadModel
            ->method('setFieldValues')
            ->willReturnCallback(function (Lead $lead, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        ($this->handler)($this->makeMessage(leadId: 7));

        $this->assertEquals('failed_api', $capturedFields['dialoghsm_status']);
        $this->assertEquals('HTTP 400: Bad Request', $capturedFields['dialoghsm_last_response']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $capturedFields['dialoghsm_last_sent'],
            'dialoghsm_last_sent deve estar no formato Y-m-d H:i:s'
        );
    }

    public function testNullHttpStatusFallsBackToNA(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => null, 'retryable' => false]);

        $capturedFields = null;
        $this->mockLeadModel
            ->method('setFieldValues')
            ->willReturnCallback(function (Lead $lead, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        ($this->handler)($this->makeMessage());

        $this->assertEquals('pending_webhook', $capturedFields['dialoghsm_status']);
        $this->assertEquals('HTTP N/A: OK', $capturedFields['dialoghsm_last_response']);
    }

    public function testSetFieldValuesReceivesLeadReturnedByGetEntity(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $capturedLead = null;
        $this->mockLeadModel
            ->method('setFieldValues')
            ->willReturnCallback(function (Lead $lead, array $fields) use (&$capturedLead): void {
                $capturedLead = $lead;
            });

        ($this->handler)($this->makeMessage());

        $this->assertSame($this->mockLead, $capturedLead);
    }

    public function testLeadModelExceptionIsHandledGracefully(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockLeadModel
            ->method('setFieldValues')
            ->willThrowException(new \RuntimeException('LeadModel failure'));

        $this->mockLogger
            ->expects($this->atLeastOnce())
            ->method('warning');

        // Não deve lançar exceção
        ($this->handler)($this->makeMessage());
    }

    public function testLongErrorMessageIsTruncatedTo255CharsInContactField(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $longError = str_repeat('x', 300);

        // Usa HTTP 400 (permanente) para que o erro chegue ao updateContactFields sem lançar exceção
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => $longError, 'http_status' => 400, 'retryable' => false]);

        $capturedFields = null;
        $this->mockLeadModel
            ->method('setFieldValues')
            ->willReturnCallback(function (Lead $lead, array $fields) use (&$capturedFields): void {
                $capturedFields = $fields;
            });

        ($this->handler)($this->makeMessage());

        $this->assertEquals(255, mb_strlen($capturedFields['dialoghsm_last_response']));
    }

    // -------------------------------------------------------------------------
    // Testes: skipHousekeeping — prune omitido no modo lote
    // -------------------------------------------------------------------------

    public function testPruneNotCalledWhenSkipHousekeepingIsTrue(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockMessageLogRepository->expects($this->never())->method('prune');

        ($this->handler)($this->makeMessage(), skipHousekeeping: true);
    }

    public function testPruneCalledByDefaultWithoutFlag(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockMessageLogRepository->expects($this->once())->method('prune');

        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Testes: skipRateLimit — BulkRateLimiter omitido no modo batch
    // -------------------------------------------------------------------------

    public function testRateLimiterNotCalledWhenSkipRateLimitIsTrue(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockRateLimiter->expects($this->never())->method('throttle');

        ($this->handler)($this->makeMessage(), skipHousekeeping: true, skipRateLimit: true);
    }

    public function testRateLimiterCalledByDefault(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockRateLimiter->expects($this->once())->method('throttle')->with('');

        ($this->handler)($this->makeMessage());
    }

    public function testRateLimiterReceivesWhatsAppNumberName(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $publishedNumber = $this->createMock(WhatsAppNumber::class);
        $publishedNumber->method('getIsPublished')->willReturn(true);
        $this->mockWhatsAppNumberRepository->method('findOneBy')->willReturn($publishedNumber);

        $this->mockRateLimiter->expects($this->once())->method('throttle')->with('Numero_Comercial');

        ($this->handler)($this->makeMessage(whatsAppNumberName: 'Numero_Comercial'));
    }

    // -------------------------------------------------------------------------
    // Testes: número desativado — envio deve ser ignorado sem chamar a API
    // -------------------------------------------------------------------------

    public function testSkipsSendWhenNumberIsUnpublished(): void
    {
        $unpublishedNumber = $this->createMock(WhatsAppNumber::class);
        $unpublishedNumber->method('getIsPublished')->willReturn(false);
        $this->mockWhatsAppNumberRepository->method('findOneBy')->willReturn($unpublishedNumber);

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockRateLimiter->expects($this->never())->method('throttle');

        $result = ($this->handler)($this->makeMessage(whatsAppNumberName: 'Numero_Comercial'));

        $this->assertFalse($result['success']);
        $this->assertSame('Número WhatsApp desativado', $result['error']);
        $this->assertFalse($result['retryable']);
    }

    public function testSkipsSendWhenNumberIsNotFound(): void
    {
        $this->mockWhatsAppNumberRepository->method('findOneBy')->willReturn(null);

        $this->mockApi->expects($this->never())->method('sendMessage');

        $result = ($this->handler)($this->makeMessage(whatsAppNumberName: 'Numero_Inexistente'));

        $this->assertFalse($result['success']);
    }

    public function testDoesNotCheckNumberStatusWhenNameIsEmpty(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockWhatsAppNumberRepository->expects($this->never())->method('findOneBy');

        ($this->handler)($this->makeMessage(whatsAppNumberName: ''));
    }

    // -------------------------------------------------------------------------
    // Testes: getLogMaxRecords / getLogMaxDays — leitura de configuração
    // -------------------------------------------------------------------------

    public function testGetLogMaxRecordsReturnsDefaultWhenIntegrationThrows(): void
    {
        // setUp já configura getIntegration() para lançar exceção
        // DEFAULT_MAX_RECORDS = 0 significa sem limite por contagem
        $this->assertSame(0, $this->handler->getLogMaxRecords());
    }

    public function testGetLogMaxDaysReturnsDefaultWhenIntegrationThrows(): void
    {
        $this->assertSame(30, $this->handler->getLogMaxDays());
    }

    // -------------------------------------------------------------------------
    // Testes: resiliência — falha no log não impede atualização do contato
    // -------------------------------------------------------------------------

    public function testLogFailureDoesNotPreventContactFieldUpdate(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        // Simula falha no persist (log falha)
        $this->mockEntityManager
            ->method('persist')
            ->willThrowException(new \RuntimeException('DB error'));

        // setFieldValues e saveEntity devem ser chamados mesmo assim
        $this->mockLeadModel->expects($this->once())->method('setFieldValues');
        $this->mockLeadModel->expects($this->once())->method('saveEntity');

        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Testes: contato não encontrado
    // -------------------------------------------------------------------------

    public function testLeadNotFoundDoesNotUpdateFields(): void
    {
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockLeadModel->method('getEntity')->willReturn(null);

        $this->mockLeadModel->expects($this->never())->method('setFieldValues');
        $this->mockLeadModel->expects($this->never())->method('saveEntity');

        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Testes: retry — erros transitórios x permanentes
    // -------------------------------------------------------------------------

    /**
     * @dataProvider transientErrorProvider
     */
    public function testTransientErrorThrowsExceptionToTriggerRetry(int|null $httpStatus): void
    {
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'Erro transitório', 'http_status' => $httpStatus, 'retryable' => true]);

        // Erro transitório: não persiste log nem atualiza contato — Messenger vai retry
        $this->mockEntityManager->expects($this->never())->method('persist');
        $this->mockLeadModel->expects($this->never())->method('setFieldValues');

        $this->expectException(TransientApiException::class);

        ($this->handler)($this->makeMessage());
    }

    /**
     * @return array<string, array{int|null}>
     */
    public static function transientErrorProvider(): array
    {
        return [
            'rate limit (429)'        => [429],
            'internal server (500)'   => [500],
            'bad gateway (502)'       => [502],
            'service unavailable (503)' => [503],
            'sem resposta HTTP (rede)' => [null],
        ];
    }

    /**
     * @dataProvider permanentErrorProvider
     */
    public function testPermanentErrorLogsAsFailedWithoutRetry(int $httpStatus): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => "HTTP {$httpStatus}: erro", 'http_status' => $httpStatus, 'retryable' => false]);

        // Erro permanente: persiste log como 'failed', não lança exceção
        $this->mockEntityManager->expects($this->once())->method('persist');
        $this->mockEntityManager->expects($this->once())->method('flush');
        $this->mockLeadModel->expects($this->once())->method('setFieldValues');

        ($this->handler)($this->makeMessage());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function permanentErrorProvider(): array
    {
        return [
            'bad request (400)'   => [400],
            'unauthorized (401)'  => [401],
            'forbidden (403)'     => [403],
            'not found (404)'     => [404],
        ];
    }

    // -------------------------------------------------------------------------
    // Testes: idempotência — guard contra reentrega de batch (worker crash)
    // -------------------------------------------------------------------------

    /**
     * @dataProvider successStatusProvider
     */
    public function testApiNotCalledWhenSuccessfulLogExistsForCampaignEvent(string $existingStatus): void
    {
        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->with(42, 1)
            ->willReturn($this->makeExistingLog($existingStatus));

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockEntityManager->expects($this->never())->method('persist');

        $result = ($this->handler)($this->makeMessageWithCampaign(leadId: 1, campaignEventId: 42));

        $this->assertTrue($result['success']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function successStatusProvider(): array
    {
        return [
            'pending_webhook' => [MessageLog::STATUS_PENDING_WEBHOOK],
            'sent'            => [MessageLog::STATUS_SENT],
            'delivered'       => [MessageLog::STATUS_DELIVERED],
            'read'            => [MessageLog::STATUS_READ],
        ];
    }

    /**
     * @dataProvider retryableStatusProvider
     */
    public function testApiIsCalledWhenExistingLogIsRetryable(string $existingStatus): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);

        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->with(42, 1)
            ->willReturn($this->makeExistingLog($existingStatus));

        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        ($this->handler)($this->makeMessageWithCampaign(leadId: 1, campaignEventId: 42));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function retryableStatusProvider(): array
    {
        return [
            'queued'  => [MessageLog::STATUS_QUEUED],
            'failed'  => [MessageLog::STATUS_FAILED],
            'dlq'     => [MessageLog::STATUS_DLQ],
        ];
    }

    public function testApiIsCalledWhenNoExistingLogForCampaignEvent(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);

        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn(null);

        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        ($this->handler)($this->makeMessageWithCampaign());
    }

    public function testIdempotencyGuardSkippedWhenNoCampaignEventId(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);

        // Sem campaignEventId: findByCampaignEventAndLead nunca deve ser chamado
        $this->mockMessageLogRepository
            ->expects($this->never())
            ->method('findByCampaignEventAndLead');

        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        ($this->handler)($this->makeMessage());
    }

    public function testIdempotencyGuardLogsInfoWhenSkipping(): void
    {
        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn($this->makeExistingLog(MessageLog::STATUS_PENDING_WEBHOOK, 'wamid.original'));

        $this->mockLogger
            ->expects($this->once())
            ->method('info')
            ->with(
                $this->stringContains('envio ignorado'),
                $this->arrayHasKey('existing_wamid')
            );

        ($this->handler)($this->makeMessageWithCampaign());
    }

    public function testGuardBlocksWhenLogIsWithinOneHour(): void
    {
        $recentDate = new \DateTime('-30 minutes');

        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn($this->makeExistingLog(MessageLog::STATUS_PENDING_WEBHOOK, 'wamid.recent', $recentDate));

        $this->mockApi->expects($this->never())->method('sendMessage');

        $result = ($this->handler)($this->makeMessageWithCampaign());

        $this->assertTrue($result['success']);
    }

    public function testGuardPassesWhenLogIsOlderThanOneHour(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $oldDate = new \DateTime('-2 hours');

        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn($this->makeExistingLog(MessageLog::STATUS_PENDING_WEBHOOK, 'wamid.old', $oldDate));

        $this->mockApi
            ->expects($this->once())
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        ($this->handler)($this->makeMessageWithCampaign());
    }

    public function testGuardBlocksWhenDateSentIsNull(): void
    {
        // dateSent=null → age=0 → trata como recente → bloqueia
        $this->mockMessageLogRepository
            ->method('findByCampaignEventAndLead')
            ->willReturn($this->makeExistingLog(MessageLog::STATUS_PENDING_WEBHOOK));

        $this->mockApi->expects($this->never())->method('sendMessage');

        $result = ($this->handler)($this->makeMessageWithCampaign());

        $this->assertTrue($result['success']);
    }

    public function testSkipRetryPreventsExceptionForTransientError(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'HTTP 503: unavailable', 'http_status' => 503, 'retryable' => true]);

        // Com skipRetry=true (contexto de lote), deve registrar como 'failed' sem lançar
        $this->mockEntityManager->expects($this->once())->method('persist');
        $this->mockEntityManager->expects($this->once())->method('flush');
        $this->mockLeadModel->expects($this->once())->method('setFieldValues');

        // Não deve lançar exceção
        ($this->handler)($this->makeMessage(), skipRetry: true);
    }

    // -------------------------------------------------------------------------
    // Testes: distinção entre erro de API e rejeição da Meta no errorMessage
    // -------------------------------------------------------------------------

    public function testApiErrorSetsErrorMessageWithApiPrefix(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'response' => null, 'error' => 'HTTP 400: Bad Request', 'http_status' => 400, 'retryable' => false]);

        $capturedLog = null;
        $this->mockEntityManager
            ->method('persist')
            ->willReturnCallback(function (object $entity) use (&$capturedLog): void {
                if ($entity instanceof \MauticPlugin\DialogHSMBundle\Entity\MessageLog) {
                    $capturedLog = $entity;
                }
            });

        ($this->handler)($this->makeMessage());

        $this->assertNotNull($capturedLog);
        $this->assertStringStartsWith('[API 360dialog] ', $capturedLog->getErrorMessage(),
            'Erros de API devem ter prefixo [API 360dialog] para distinguir de rejeições da Meta');
        $this->assertStringContainsString('HTTP 400: Bad Request', $capturedLog->getErrorMessage());
    }

    public function testApiSuccessLeavesErrorMessageNull(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'response' => ['id' => 'wamid.abc'], 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $capturedLog = null;
        $this->mockEntityManager
            ->method('persist')
            ->willReturnCallback(function (object $entity) use (&$capturedLog): void {
                if ($entity instanceof \MauticPlugin\DialogHSMBundle\Entity\MessageLog) {
                    $capturedLog = $entity;
                }
            });

        ($this->handler)($this->makeMessage());

        $this->assertNotNull($capturedLog);
        $this->assertNull($capturedLog->getErrorMessage(),
            'Envio com sucesso não deve ter errorMessage');
    }

    // =========================================================================
    // RedisContactCache — gravação do Hash após envio
    // =========================================================================

    public function testSuccessfulSendCallsContactCacheSetLastSent(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi->method('sendMessage')->willReturn([
            'success'     => true,
            'wamid'       => 'wamid.HSM123',
            'response'    => null,
            'error'       => null,
            'http_status' => 200,
            'retryable'   => false,
        ]);

        $this->mockContactCache->expects($this->once())
            ->method('setLastSent')
            ->with('11999999999', 'wamid.HSM123');

        ($this->handler)($this->makeMessage());
    }

    public function testFailedSendDoesNotCallContactCacheSetLastSent(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi->method('sendMessage')->willReturn([
            'success'     => false,
            'wamid'       => null,
            'response'    => null,
            'error'       => 'Bad request',
            'http_status' => 400,
            'retryable'   => false,
        ]);

        $this->mockContactCache->expects($this->never())->method('setLastSent');

        ($this->handler)($this->makeMessage());
    }

    public function testSuccessWithoutWamidDoesNotCallContactCacheSetLastSent(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi->method('sendMessage')->willReturn([
            'success'     => true,
            'wamid'       => null, // raro: API retornou sucesso sem wamid
            'response'    => null,
            'error'       => null,
            'http_status' => 200,
            'retryable'   => false,
        ]);

        $this->mockContactCache->expects($this->never())->method('setLastSent');

        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Testes: propagação para lead_event_log (LeadEventLogWriter)
    // -------------------------------------------------------------------------

    public function testWritesSentEventToLeadEventLogOnSuccess(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'wamid' => 'wamid.abc', 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockLeadEventLogWriter
            ->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(MessageLog::class),
                MessageLog::STATUS_SENT,
                $this->isInstanceOf(\DateTime::class)
            );

        ($this->handler)($this->makeMessage());
    }

    public function testWritesFailedEventToLeadEventLogOnApiError(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => false, 'wamid' => null, 'response' => null, 'error' => 'HTTP 400: Bad Request', 'http_status' => 400, 'retryable' => false]);

        $this->mockLeadEventLogWriter
            ->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(MessageLog::class),
                MessageLog::STATUS_FAILED,
                $this->isInstanceOf(\DateTime::class)
            );

        ($this->handler)($this->makeMessage());
    }

    public function testEventLogWriterExceptionDoesNotPreventContactFieldUpdate(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi
            ->method('sendMessage')
            ->willReturn(['success' => true, 'wamid' => 'wamid.abc', 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->mockLeadEventLogWriter
            ->method('write')
            ->willThrowException(new \RuntimeException('lead_event_log indisponível'));

        $this->mockLeadModel->expects($this->once())->method('setFieldValues');
        $this->mockLeadModel->expects($this->once())->method('saveEntity');

        // Não deve lançar exceção
        ($this->handler)($this->makeMessage());
    }

    // -------------------------------------------------------------------------
    // Campanha desativada com a mensagem já na fila
    // -------------------------------------------------------------------------

    public function testInactiveCampaignRequeuesMessageToSameQueueWithDelayAndDoesNotSend(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $this->queueContext->setCurrentQueueName('wpp_unimax_lote');
        $message = $this->makeMessageWithCampaign();

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockEntityManager->expects($this->never())->method('persist');
        $this->mockBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (object $dispatched, array $stamps) use ($message): Envelope {
                $this->assertInstanceOf(SendWhatsAppMessage::class, $dispatched);
                $this->assertSame($message->leadId, $dispatched->leadId);
                $this->assertSame($message->campaignEventId, $dispatched->campaignEventId);
                // Primeira pausa: a contagem do prazo começa agora
                $this->assertEqualsWithDelta(time(), $dispatched->inactiveCampaignSince, 5);
                $amqp  = array_values(array_filter($stamps, fn ($s) => $s instanceof AmqpStamp));
                $delay = array_values(array_filter($stamps, fn ($s) => $s instanceof DelayStamp));
                $this->assertSame('wpp_unimax_lote', $amqp[0]->getRoutingKey());
                $this->assertGreaterThan(0, $delay[0]->getDelay());

                return new Envelope($dispatched);
            });

        $result = ($this->handler)($message);

        $this->assertTrue($result['paused']);
        $this->assertFalse($result['success']);
    }

    public function testInactiveCampaignKeepsPauseStartAcrossRequeues(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $this->queueContext->setCurrentQueueName('wpp_unimax_lote');
        $since   = time() - 86400;
        $message = $this->makeMessageWithCampaign()->withInactiveCampaignSince($since);

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (object $dispatched) use ($since): Envelope {
                $this->assertSame($since, $dispatched->inactiveCampaignSince, 'a volta pela fila de atraso não pode zerar o prazo');

                return new Envelope($dispatched);
            });

        $this->assertTrue(($this->handler)($message)['paused']);
    }

    public function testInactiveCampaignPastMaxWaitDiscardsMessageAndLogsReason(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $this->queueContext->setCurrentQueueName('wpp_unimax_lote');
        $message = $this->makeMessageWithCampaign()->withInactiveCampaignSince(time() - 3 * 86400 - 60);

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->never())->method('dispatch');
        $this->mockEntityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(fn (MessageLog $log) => MessageLog::STATUS_DLQ === $log->getStatus()
                && 'Campanha desativada há mais de 3 dias — envio descartado' === $log->getErrorMessage()));

        $result = ($this->handler)($message);

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('paused', $result);
    }

    public function testInactiveCampaignMaxWaitZeroWaitsIndefinitely(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $this->queueContext->setCurrentQueueName('wpp_unimax_lote');
        $handler = $this->makeHandlerWithSettings(['inactive_campaign_max_days' => 0]);

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(fn (object $m) => new Envelope($m));

        $result = $handler($this->makeMessageWithCampaign()->withInactiveCampaignSince(time() - 90 * 86400));

        $this->assertTrue($result['paused']);
    }

    public function testInactiveCampaignMaxWaitIsConfigurable(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $this->queueContext->setCurrentQueueName('wpp_unimax_lote');
        $handler = $this->makeHandlerWithSettings(['inactive_campaign_max_days' => 1]);

        $this->mockBus->expects($this->never())->method('dispatch');
        $this->mockEntityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(fn (MessageLog $log) => str_contains((string) $log->getErrorMessage(), 'há mais de 1 dia —')));

        $handler($this->makeMessageWithCampaign()->withInactiveCampaignSince(time() - 2 * 86400));
    }

    public function testInactiveCampaignOutsideRabbitMqCountsFromQueuedLog(): void
    {
        // Sem fila AMQP conhecida a mensagem volta pelo retry do Messenger, sem a marca de data:
        // o prazo conta da criação do log 'queued'.
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;
        $queuedLog = $this->makeExistingLog(MessageLog::STATUS_QUEUED, 'uuid-123', new \DateTime('-4 days'));
        $this->mockMessageLogRepository->method('findByWamid')->with('uuid-123')->willReturn($queuedLog);

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->never())->method('dispatch');

        $result = ($this->handler)($this->makeMessageWithCampaign()->withQueueLogId('uuid-123'));

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Campanha desativada há mais de 3 dias', (string) $result['error']);
        $this->assertSame(MessageLog::STATUS_DLQ, $queuedLog->getStatus());
    }

    public function testInactiveCampaignWithoutKnownQueueFallsBackToMessengerRetry(): void
    {
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->never())->method('dispatch');
        $this->expectException(RecoverableMessageHandlingException::class);

        ($this->handler)($this->makeMessageWithCampaign());
    }

    public function testDeletedCampaignDiscardsMessageAndLogsReason(): void
    {
        $this->campaignStatus = CampaignActivityChecker::DELETED;

        $this->mockApi->expects($this->never())->method('sendMessage');
        $this->mockBus->expects($this->never())->method('dispatch');
        $this->mockEntityManager->expects($this->once())
            ->method('persist')
            ->with($this->callback(fn (MessageLog $log) => MessageLog::STATUS_DLQ === $log->getStatus()
                && 'Campanha removida' === $log->getErrorMessage()));

        $result = ($this->handler)($this->makeMessageWithCampaign());

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('paused', $result);
    }

    public function testActiveCampaignSendsNormally(): void
    {
        $this->mockApi->expects($this->once())->method('sendMessage')
            ->willReturn(['success' => true, 'response' => [], 'error' => null, 'http_status' => 200, 'wamid' => 'wamid.x']);
        $this->mockBus->expects($this->never())->method('dispatch');

        $result = ($this->handler)($this->makeMessageWithCampaign());

        $this->assertTrue($result['success']);
    }

    public function testDirectBatchContextIgnoresCampaignStatus(): void
    {
        // skipRetry=true é o envio direto, que roda dentro do próprio trigger da campanha
        $this->campaignStatus = CampaignActivityChecker::INACTIVE;

        $this->mockApi->expects($this->once())->method('sendMessage')
            ->willReturn(['success' => true, 'response' => [], 'error' => null, 'http_status' => 200, 'wamid' => 'wamid.x']);
        $this->mockBus->expects($this->never())->method('dispatch');

        ($this->handler)($this->makeMessageWithCampaign(), skipHousekeeping: true, skipRateLimit: true, skipRetry: true);
    }

    public function testMessageWithoutCampaignIsNotChecked(): void
    {
        $this->mockCampaignActivityChecker->expects($this->never())->method('getStatus');
        $this->mockApi->expects($this->once())->method('sendMessage')
            ->willReturn(['success' => true, 'response' => [], 'error' => null, 'http_status' => 200, 'wamid' => 'wamid.x']);

        ($this->handler)($this->makeMessage());
    }

    /**
     * @param array<string, mixed> $apiKeys
     */
    private function makeHandlerWithSettings(array $apiKeys): SendWhatsAppMessageHandler
    {
        $configuration = $this->createMock(\Mautic\PluginBundle\Entity\Integration::class);
        $configuration->method('getApiKeys')->willReturn($apiKeys);
        $integration = $this->createMock(\Mautic\IntegrationsBundle\Integration\Interfaces\IntegrationInterface::class);
        $integration->method('getIntegrationConfiguration')->willReturn($configuration);
        $helper = $this->createMock(IntegrationsHelper::class);
        $helper->method('getIntegration')->willReturn($integration);

        return new SendWhatsAppMessageHandler(
            $this->mockApi,
            $this->mockEntityManager,
            $this->mockLogger,
            $this->mockLeadModel,
            $this->mockMessageLogRepository,
            $this->mockRateLimiter,
            $helper,
            $this->mockContactCache,
            $this->mockWhatsAppNumberRepository,
            $this->mockLeadEventLogWriter,
            $this->mockCampaignActivityChecker,
            $this->queueContext,
            $this->mockBus,
        );
    }

    // -------------------------------------------------------------------------
    // Testes: DNC no WhatsApp marcado depois de a mensagem entrar na fila
    // -------------------------------------------------------------------------

    private function handlerWithDnc(bool $isDnc): SendWhatsAppMessageHandler
    {
        $dncChecker = $this->createMock(WhatsAppDncChecker::class);
        $dncChecker->method('isDnc')->willReturn($isDnc);

        return new SendWhatsAppMessageHandler(
            $this->mockApi,
            $this->mockEntityManager,
            $this->mockLogger,
            $this->mockLeadModel,
            $this->mockMessageLogRepository,
            $this->mockRateLimiter,
            $this->mockIntegrationsHelper,
            $this->mockContactCache,
            $this->mockWhatsAppNumberRepository,
            $this->mockLeadEventLogWriter,
            $this->mockCampaignActivityChecker,
            $this->queueContext,
            $this->mockBus,
            dncChecker: $dncChecker,
        );
    }

    public function testDncContactIsDiscardedWithoutCallingApi(): void
    {
        $this->mockApi->expects($this->never())->method('sendMessage');

        $persisted = null;
        $this->mockEntityManager->expects($this->once())->method('persist')
            ->willReturnCallback(function (MessageLog $log) use (&$persisted): void {
                $persisted = $log;
            });

        $result = $this->handlerWithDnc(true)($this->makeMessageWithCampaign());

        $this->assertFalse($result['success']);
        $this->assertTrue($result['discarded']);
        $this->assertTrue($result['dnc']);
        $this->assertFalse($result['retryable']);
        $this->assertSame(MessageLog::STATUS_DLQ, $persisted->getStatus());
        $this->assertSame(WhatsAppDncChecker::DISCARD_REASON, $persisted->getErrorMessage());
    }

    public function testDncDiscardUpdatesQueuedLogInsteadOfCreatingNew(): void
    {
        $queued = new MessageLog();
        $queued->setStatus(MessageLog::STATUS_QUEUED);
        $this->mockMessageLogRepository->method('find')->with(77)->willReturn($queued);
        $this->mockApi->expects($this->never())->method('sendMessage');

        $message = new SendWhatsAppMessage(
            leadId:             1,
            phone:              '+5511999999999',
            apiKey:             'API_KEY',
            baseUrl:            'https://api.360dialog.com/v1/messages',
            payloadData:        ['content' => 'nome_template'],
            templateName:       'nome_template',
            queueLogId:         '77',
        );

        $this->mockEntityManager->expects($this->once())->method('persist')->with($this->identicalTo($queued));

        $this->handlerWithDnc(true)($message);

        $this->assertSame(MessageLog::STATUS_DLQ, $queued->getStatus());
    }

    public function testContactWithoutDncIsSent(): void
    {
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $this->mockApi->expects($this->once())->method('sendMessage')
            ->willReturn(['success' => true, 'response' => ['id' => 'abc'], 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $result = $this->handlerWithDnc(false)($this->makeMessage());

        $this->assertTrue($result['success']);
    }

    // -------------------------------------------------------------------------
    // Testes: chave e baseUrl lidos do número (mensagem com whatsAppNumberId)
    // -------------------------------------------------------------------------

    private function handlerWithPartnerConfig(?PartnerConfigProvider $partnerConfig): SendWhatsAppMessageHandler
    {
        return new SendWhatsAppMessageHandler(
            $this->mockApi,
            $this->mockEntityManager,
            $this->mockLogger,
            $this->mockLeadModel,
            $this->mockMessageLogRepository,
            $this->mockRateLimiter,
            $this->mockIntegrationsHelper,
            $this->mockContactCache,
            $this->mockWhatsAppNumberRepository,
            $this->mockLeadEventLogWriter,
            $this->mockCampaignActivityChecker,
            $this->queueContext,
            $this->mockBus,
            partnerConfig: $partnerConfig,
        );
    }

    private function makeKeylessMessage(int $numberId = 7): SendWhatsAppMessage
    {
        return new SendWhatsAppMessage(
            leadId:             1,
            phone:              '+5511999999999',
            apiKey:             '',
            baseUrl:            '',
            payloadData:        ['content' => 'nome_template'],
            templateName:       'nome_template',
            whatsAppNumberName: 'Numero_Comercial',
            whatsAppNumberId:   $numberId,
        );
    }

    private function numberWith(string $apiKey, ?string $baseUrl, bool $published = true): WhatsAppNumber&MockObject
    {
        $number = $this->createMock(WhatsAppNumber::class);
        $number->method('getIsPublished')->willReturn($published);
        $number->method('getApiKey')->willReturn($apiKey);
        $number->method('getBaseUrl')->willReturn($baseUrl);

        return $number;
    }

    public function testKeylessMessageUsesCurrentKeyAndBaseUrlOfTheNumber(): void
    {
        $this->mockWhatsAppNumberRepository->expects($this->once())->method('find')->with(7)
            ->willReturn($this->numberWith('CHAVE_NOVA', 'https://waba.novo.example/messages/'));
        $this->mockWhatsAppNumberRepository->expects($this->never())->method('findOneBy');
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);

        $this->mockApi->expects($this->once())->method('sendMessage')
            ->with('CHAVE_NOVA', 'https://waba.novo.example/messages', '+5511999999999', $this->anything(), $this->anything())
            ->willReturn(['success' => true, 'response' => ['id' => 'abc'], 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->assertTrue(($this->handler)($this->makeKeylessMessage())['success']);
    }

    public function testKeylessMessageFallsBackToPluginBaseUrl(): void
    {
        $this->mockWhatsAppNumberRepository->method('find')->willReturn($this->numberWith('CHAVE', null));
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);
        $partnerConfig = $this->createMock(PartnerConfigProvider::class);
        $partnerConfig->method('getDefaultBaseUrl')->willReturn('https://custom.plugin.url/messages');

        $this->mockApi->expects($this->once())->method('sendMessage')
            ->with('CHAVE', 'https://custom.plugin.url/messages', $this->anything(), $this->anything(), $this->anything())
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->handlerWithPartnerConfig($partnerConfig)($this->makeKeylessMessage());
    }

    public function testKeylessMessageFallsBackToDefaultBaseUrlWithoutPluginConfig(): void
    {
        $this->mockWhatsAppNumberRepository->method('find')->willReturn($this->numberWith('CHAVE', ''));
        $this->mockLeadModel->method('getEntity')->willReturn($this->mockLead);

        $this->mockApi->expects($this->once())->method('sendMessage')
            ->with('CHAVE', PartnerConfigProvider::DEFAULT_BASE_URL, $this->anything(), $this->anything(), $this->anything())
            ->willReturn(['success' => true, 'response' => null, 'error' => null, 'http_status' => 200, 'retryable' => false]);

        $this->handlerWithPartnerConfig(null)($this->makeKeylessMessage());
    }

    public function testKeylessMessageFailsWhenNumberHasNoKey(): void
    {
        $this->mockWhatsAppNumberRepository->method('find')->willReturn($this->numberWith('', null));
        $this->mockApi->expects($this->never())->method('sendMessage');

        $result = ($this->handler)($this->makeKeylessMessage());

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('Número WhatsApp sem chave de API', $result['error']);
    }

    public function testKeylessMessageSkipsWhenNumberWasRemoved(): void
    {
        $this->mockWhatsAppNumberRepository->method('find')->willReturn(null);
        $this->mockApi->expects($this->never())->method('sendMessage');

        $result = ($this->handler)($this->makeKeylessMessage());

        $this->assertSame('Número WhatsApp desativado', $result['error']);
    }

    public function testKeylessMessageSerializesWithoutTheKeyAndKeepsTheNumberId(): void
    {
        $copy = unserialize(serialize($this->makeKeylessMessage(9)->withInactiveCampaignSince(123)));

        $this->assertSame(9, $copy->whatsAppNumberId);
        $this->assertSame('', $copy->apiKey);
    }

    public function testMessageSerializedBeforeNumberIdExistedStillCarriesItsKey(): void
    {
        // Mensagem que já estava na fila no deploy: sem whatsAppNumberId, usa a chave que traz
        $raw = (array) $this->makeMessage();
        unset($raw['whatsAppNumberId']);

        $copy = (new \ReflectionClass(SendWhatsAppMessage::class))->newInstanceWithoutConstructor();
        $copy->__unserialize($raw);

        $this->assertNull($copy->whatsAppNumberId);
        $this->assertSame('API_KEY', $copy->apiKey);
    }
}
