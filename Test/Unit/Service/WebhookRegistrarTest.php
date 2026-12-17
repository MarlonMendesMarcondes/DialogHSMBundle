<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Test\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Service\MultiWebhookService;
use MauticPlugin\DialogHSMBundle\Service\WebhookRegistrar;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class WebhookRegistrarTest extends TestCase
{
    /** @var MultiWebhookService&MockObject */
    private MultiWebhookService $multiWebhook;

    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $em;

    private WebhookRegistrar $registrar;

    private UrlGeneratorInterface $urlGenerator;

    /** @var list<string> */
    private array $registeredUrls = [];

    protected function setUp(): void
    {
        $this->multiWebhook = $this->createMock(MultiWebhookService::class);
        $this->em           = $this->createMock(EntityManagerInterface::class);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => '/dialoghsm/webhook/'.rawurlencode($params['phoneNumber']).'/'.$params['token']
        );

        $this->multiWebhook->method('register')->willReturnCallback(function (string $apiKey, string $url): array {
            $this->registeredUrls[] = $url;

            return ['success' => true, 'action' => 'updated', 'message' => 'OK'];
        });

        $this->urlGenerator = $urlGenerator;
        $this->registrar    = new WebhookRegistrar($this->multiWebhook, $urlGenerator, $this->em);
    }

    /**
     * Registrador com o POST de teste trocado: devolve $reaches e guarda as URLs testadas.
     *
     * @param list<string> $probed
     */
    private function registrarProbing(bool $reaches, array &$probed): WebhookRegistrar
    {
        $registrar = $this->getMockBuilder(WebhookRegistrar::class)
            ->setConstructorArgs([$this->multiWebhook, $this->urlGenerator, $this->em])
            ->onlyMethods(['reachesThisInstance'])
            ->getMock();
        $registrar->method('reachesThisInstance')->willReturnCallback(static function (string $url) use ($reaches, &$probed): bool {
            $probed[] = $url;

            return $reaches;
        });

        return $registrar;
    }

    private function withOldDestination(): void
    {
        $this->multiWebhook->method('check')->willReturn(['enabled' => true, 'destinations' => [
            ['name' => 'mautic', 'url' => 'https://dominio-antigo.cliente.br/dialoghsm/webhook/%2B5511911703871/'.str_repeat('ab', 24)],
        ]]);
    }

    public function testNewInstanceAddressReplacesOldHostWhenItAnswersWithTheToken(): void
    {
        $this->withOldDestination();
        $probed = [];
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), new \DateTime('-3 days'));

        $result = $this->registrarProbing(true, $probed)->register($number, 'https://mkt.cliente.educa.dev.br/');

        $expected = 'https://mkt.cliente.educa.dev.br/dialoghsm/webhook/%2B5511911703871/'.str_repeat('ab', 24);
        $this->assertSame([$expected], $probed, 'o teste usa a URL nova com o token gravado');
        $this->assertSame([$expected], $this->registeredUrls);
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('https://dominio-antigo.cliente.br → https://mkt.cliente.educa.dev.br', $result['message']);
    }

    public function testOldHostStaysWhenNewAddressDoesNotReachThisInstance(): void
    {
        $this->withOldDestination();
        $probed = [];
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), new \DateTime('-3 days'));

        $result = $this->registrarProbing(false, $probed)->register($number, 'https://mkt.outra-instancia.br');

        $this->assertCount(1, $probed);
        $this->assertStringStartsWith('https://dominio-antigo.cliente.br/', $this->registeredUrls[0]);
        $this->assertStringContainsString('mantido https://dominio-antigo.cliente.br', $result['message']);
    }

    public function testNumberWithoutTokenKeepsOldHostWithoutProbing(): void
    {
        $this->withOldDestination();
        $probed = [];

        $this->registrarProbing(true, $probed)->register($this->number(), 'https://mkt.cliente.educa.dev.br');

        $this->assertSame([], $probed, 'token novo ainda não está na instância: o teste não provaria nada');
        $this->assertStringStartsWith('https://dominio-antigo.cliente.br/', $this->registeredUrls[0]);
    }

    public function testSameHostIsNotProbed(): void
    {
        $this->withOldDestination();
        $probed = [];
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), new \DateTime('-3 days'));

        $result = $this->registrarProbing(false, $probed)->register($number, 'https://Dominio-Antigo.cliente.br/');

        $this->assertSame([], $probed);
        $this->assertSame('OK', $result['message']);
    }

    public function testPathOfTheInstanceAddressIsIgnored(): void
    {
        $this->withOldDestination();
        $probed = [];
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), new \DateTime('-3 days'));

        $result = $this->registrarProbing(false, $probed)->register($number, 'https://dominio-antigo.cliente.br/index.php');

        $this->assertSame([], $probed, 'mesmo host com /index.php no site_url não é troca de domínio');
        $this->assertSame('OK', $result['message']);
        $this->assertStringStartsWith('https://dominio-antigo.cliente.br/dialoghsm/', $this->registeredUrls[0]);
    }

    public function testDryRunShowsTheAddressChangeWithoutRegistering(): void
    {
        $this->withOldDestination();
        $probed = [];
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), new \DateTime('-3 days'));

        $result = $this->registrarProbing(true, $probed)->register($number, 'https://mkt.cliente.educa.dev.br', true);

        $this->assertSame([], $this->registeredUrls);
        $this->assertSame('https://mkt.cliente.educa.dev.br/dialoghsm/webhook/%2B5511911703871/••••', $result['url']);
        $this->assertStringContainsString('Endereço trocado', $result['message']);
    }

    private function number(): WhatsAppNumber
    {
        return (new WhatsAppNumber())->setPhoneNumber('+5511911703871')->setApiKey('KEY');
    }

    public function testUsesHostOfExistingMauticDestinationAndStoresTokenAfterSuccess(): void
    {
        $this->multiWebhook->method('check')->willReturn(['enabled' => true, 'destinations' => [
            ['name' => 'mautic', 'url' => 'https://mkt.cliente.com.br/dialoghsm/webhook/%2B5511911703871'],
        ]]);
        $this->em->expects($this->once())->method('flush');
        $number = $this->number();

        $result = $this->registrar->register($number, 'https://site-url-errado.com.br');

        $this->assertTrue($result['success']);
        $this->assertNotNull($number->getWebhookToken());
        $this->assertSame(48, strlen((string) $number->getWebhookToken()));
        $this->assertSame(['https://mkt.cliente.com.br/dialoghsm/webhook/%2B5511911703871/'.$number->getWebhookToken()], $this->registeredUrls);
        $this->assertStringNotContainsString((string) $number->getWebhookToken(), $result['url'], 'o token não volta para a tela');
    }

    public function testFallsBackToGivenBaseWhenThereIsNoMauticDestination(): void
    {
        $this->multiWebhook->method('check')->willReturn(['enabled' => false, 'destinations' => []]);

        $this->registrar->register($this->number(), 'https://cs.cliente.educa.dev.br/');

        $this->assertStringStartsWith('https://cs.cliente.educa.dev.br/dialoghsm/webhook/', $this->registeredUrls[0]);
    }

    public function testExistingTokenIsReused(): void
    {
        $this->multiWebhook->method('check')->willReturn(['destinations' => []]);
        $since  = new \DateTime('-3 days');
        $number = $this->number()->setWebhookToken(str_repeat('ab', 24), $since);
        $this->em->expects($this->never())->method('flush');

        $this->registrar->register($number, 'https://x.com.br');

        $this->assertSame(str_repeat('ab', 24), $number->getWebhookToken());
        $this->assertSame($since, $number->getWebhookTokenDate(), 'reaproveitar o token não reabre o prazo da URL antiga');
        $this->assertStringEndsWith('/'.str_repeat('ab', 24), $this->registeredUrls[0]);
    }

    public function testTokenIsNotStoredWhenRegistrationFails(): void
    {
        $multiWebhook = $this->createMock(MultiWebhookService::class);
        $multiWebhook->method('check')->willReturn(['destinations' => []]);
        $multiWebhook->method('register')->willReturn(['success' => false, 'action' => 'update', 'message' => '401']);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/dialoghsm/webhook/x/t');
        $this->em->expects($this->never())->method('flush');
        $number = $this->number();

        $result = (new WebhookRegistrar($multiWebhook, $urlGenerator, $this->em))->register($number, 'https://x.com.br');

        $this->assertFalse($result['success']);
        $this->assertNull($number->getWebhookToken(), 'sem registro na 360dialog o número continua na URL antiga');
    }

    public function testDryRunNeitherRegistersNorStores(): void
    {
        $this->multiWebhook->method('check')->willReturn(['destinations' => []]);
        $this->em->expects($this->never())->method('flush');
        $number = $this->number();

        $result = $this->registrar->register($number, 'https://x.com.br', true);

        $this->assertSame('dry_run', $result['action']);
        $this->assertSame([], $this->registeredUrls);
        $this->assertNull($number->getWebhookToken());
    }

    public function testOtherDestinationsPointingToThePluginAreReported(): void
    {
        $this->multiWebhook->method('check')->willReturn(['destinations' => [
            ['name' => 'mautic', 'url' => 'https://mkt.x.com.br/dialoghsm/webhook/%2B55'],
            ['name' => 'mautic-manual', 'url' => 'https://mkt.x.com.br/dialoghsm/webhook/+55'],
            ['name' => 'chatwoot', 'url' => 'https://chat.x.com.br/webhooks/whatsapp/+55'],
        ]]);

        $result = $this->registrar->register($this->number(), null);

        $this->assertSame([['name' => 'mautic-manual', 'url' => 'https://mkt.x.com.br/dialoghsm/webhook/+55']], $result['other_destinations']);
    }

    public function testCheckErrorStopsBeforeRegistering(): void
    {
        $this->multiWebhook->method('check')->willReturn(['error' => 'Client error 401']);

        $result = $this->registrar->register($this->number(), 'https://x.com.br');

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->registeredUrls);
    }

    public function testUnpublishedNumberIsRefusedWithoutCallingThe360dialog(): void
    {
        $this->multiWebhook->expects($this->never())->method('check');
        $this->em->expects($this->never())->method('flush');
        $number = $this->number();
        $number->setIsPublished(false);

        $result = $this->registrar->register($number, 'https://x.com.br');

        $this->assertFalse($result['success']);
        $this->assertSame('unpublished', $result['action']);
        $this->assertSame([], $this->registeredUrls);
        $this->assertNull($number->getWebhookToken());
    }

    public function testUnpublishedNumberIsRefusedAlsoInDryRun(): void
    {
        $this->multiWebhook->expects($this->never())->method('check');
        $number = $this->number();
        $number->setIsPublished(false);

        $this->assertSame('unpublished', $this->registrar->register($number, 'https://x.com.br', true)['action']);
    }

    public function testMaskHidesToken(): void
    {
        $this->assertSame(
            'https://x.com.br/dialoghsm/webhook/%2B55/••••',
            WebhookRegistrar::mask('https://x.com.br/dialoghsm/webhook/%2B55/'.str_repeat('a1', 24))
        );
    }
}
