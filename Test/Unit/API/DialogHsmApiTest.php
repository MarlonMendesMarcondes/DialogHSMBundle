<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use MauticPlugin\DialogHSMBundle\Api\DialogHSMApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DialogHsmApiTest extends TestCase
{
    private Client&MockObject $mockClient;
    private LoggerInterface&MockObject $mockLogger;
    private DialogHSMApi $api;

    /**
     * DNS resolver stub: retorna IPs fixos e determinísticos para os testes.
     * Evita resolução DNS real e permite simular rebinding retornando IPs privados.
     *
     * Domínios "bons" → IPs públicos.
     * Domínios "ruins" → IPs privados (simulam alvo de SSRF).
     * Desconhecidos → retorna o próprio hostname (comportamento do gethostbyname ao falhar).
     */
    private static function createDnsResolver(): callable
    {
        return static function (string $host): string {
            return match ($host) {
                // Endpoints legítimos de API
                'waba-v2.360dialog.io'     => '1.2.3.4',
                'graph.facebook.com'       => '1.2.3.6',
                // CDNs de mídia usados nos testes de payload
                'example.com'              => '1.2.3.7',
                'cdn.example.com'          => '1.2.3.8',
                // Alvos internos usados nos testes de SSRF
                'internal.corp'            => '10.0.0.1',     // RFC1918
                // hostname desconhecido → gethostbyname retorna o próprio host (falha)
                default                    => $host,
            };
        };
    }

    protected function setUp(): void
    {
        // Garante que o SSRF check está ativo nos testes, independente do ambiente Docker
        // (DIALOGHSM_DISABLE_SSRF_CHECK=1 é setado no container de dev para fake API local)
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=0');

        $this->mockClient = $this->createMock(Client::class);
        $this->mockLogger = $this->createMock(LoggerInterface::class);
        $this->api        = new DialogHSMApi($this->mockClient, $this->mockLogger, self::createDnsResolver());
    }

    protected function tearDown(): void
    {
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK');
    }

    // =========================================================================
    // Envio básico — sucesso e erros HTTP
    // =========================================================================

    public function testSendMessageSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode(['messages' => [['id' => 'wamid.abc']]]));
        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
            'vars'     => 'nome',
            'nome'     => 'João',
        ]);

        $this->assertTrue($result['success']);
        $this->assertEquals('wamid.abc', $result['wamid']);
        $this->assertNull($result['error']);
        $this->assertEquals(200, $result['http_status']);
    }

    public function testSendMessageHttpError404(): void
    {
        $mockResponse = new Response(404, [], json_encode(['error' => ['message' => 'Not Found']]));
        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('404', $result['error']);
        $this->assertEquals(404, $result['http_status']);
    }

    public function testSendMessageHttpError500(): void
    {
        $mockResponse = new Response(500, [], json_encode(['error' => ['message' => 'Internal Server Error']]));
        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('500', $result['error']);
        $this->assertEquals(500, $result['http_status']);
    }

    public function testSendMessageRequestException(): void
    {
        $guzzleRequest = new GuzzleRequest('POST', 'https://waba-v2.360dialog.io/messages');
        $this->mockClient->method('request')->willThrowException(
            new RequestException('Network error', $guzzleRequest)
        );

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertEquals('Network error', $result['error']);
        $this->assertNull($result['http_status']);
    }

    public function testSendMessageGenericException(): void
    {
        $this->mockClient->method('request')->willThrowException(new \Exception('Unexpected error'));

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertEquals('Unexpected error', $result['error']);
        $this->assertNull($result['http_status']);
    }

    public function testSendMessageInvalidJsonResponse(): void
    {
        $mockResponse = new Response(400, [], 'Invalid JSON');
        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('400', $result['error']);
        $this->assertEquals(400, $result['http_status']);
    }

    // =========================================================================
    // Componentes de payload — header de mídia
    // =========================================================================

    public function testHeaderWithJpgImage(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'nome_template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/image.jpg',
        ]);

        $header = $capturedPayload['template']['components'][0];
        $this->assertEquals('header', $header['type']);
        $this->assertEquals('image', $header['parameters'][0]['type']);
        $this->assertEquals('https://example.com/image.jpg', $header['parameters'][0]['image']['link']);
    }

    public function testHeaderWithPngImage(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'nome_template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/banner.png',
        ]);

        $header = $capturedPayload['template']['components'][0];
        $this->assertEquals('image', $header['parameters'][0]['type']);
        $this->assertEquals('https://example.com/banner.png', $header['parameters'][0]['image']['link']);
    }

    public function testHeaderWithMp4Video(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'nome_template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/video.mp4',
        ]);

        $header = $capturedPayload['template']['components'][0];
        $this->assertEquals('video', $header['parameters'][0]['type']);
        $this->assertEquals('https://example.com/video.mp4', $header['parameters'][0]['video']['link']);
    }

    public function testHeaderWithPdfDocument(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'nome_template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/contrato.pdf',
        ]);

        $header = $capturedPayload['template']['components'][0];
        $this->assertEquals('document', $header['parameters'][0]['type']);
        $this->assertEquals('https://example.com/contrato.pdf', $header['parameters'][0]['document']['link']);
    }

    public function testHeaderWithUnknownExtensionProducesNoHeaderComponent(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'nome_template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/arquivo.txt',
        ]);

        $this->assertEmpty($capturedPayload['template']['components']);
    }

    // =========================================================================
    // Componentes de payload — body, buttons, limited_time_offer
    // =========================================================================

    public function testBodyVariablesAreIncludedAsTextParameters(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
            'vars'     => 'nome, cidade',
            'nome'     => 'João',
            'cidade'   => 'São Paulo',
        ]);

        $components = $capturedPayload['template']['components'];
        $body       = array_values(array_filter($components, fn ($c) => $c['type'] === 'body'))[0] ?? null;

        $this->assertNotNull($body);
        $this->assertCount(2, $body['parameters']);
        $this->assertEquals('João', $body['parameters'][0]['text']);
        $this->assertEquals('São Paulo', $body['parameters'][1]['text']);
    }

    public function testButtonComponentsAreIncludedInPayload(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'      => 'nome_template',
            'language'     => 'pt_BR',
            'buttons'      => 'url, quick_reply',
            'buttons_vars' => 'pagina, sim',
        ]);

        $buttons = array_values(array_filter($capturedPayload['template']['components'], fn ($c) => $c['type'] === 'button'));

        $this->assertCount(2, $buttons);
        $this->assertEquals('url', $buttons[0]['sub_type']);
        $this->assertEquals('pagina', $buttons[0]['parameters'][0]['text']);
        $this->assertEquals('quick_reply', $buttons[1]['sub_type']);
        $this->assertEquals('sim', $buttons[1]['parameters'][0]['text']);
    }

    public function testLimitedTimeOfferComponentIsIncludedInPayload(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'            => 'nome_template',
            'language'           => 'pt_BR',
            'limited_time_offer' => '2024-12-31T23:59:59',
        ]);

        $lto = array_values(array_filter($capturedPayload['template']['components'], fn ($c) => $c['type'] === 'limited_time_offer'))[0] ?? null;

        $this->assertNotNull($lto);
        $expectedMs = (new \DateTime('2024-12-31T23:59:59'))->getTimestamp() * 1000;
        $this->assertEquals($expectedMs, $lto['parameters'][0]['limited_time_offer']['expiration_time_ms']);
    }

    public function testLimitedTimeOfferComponentIsAbsentWhenNotProvided(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);

        $lto = array_values(array_filter($capturedPayload['template']['components'], fn ($c) => $c['type'] === 'limited_time_offer'));
        $this->assertEmpty($lto);
    }

    public function testLimitedTimeOfferComponentIsPositionedBeforeButtons(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'            => 'nome_template',
            'language'           => 'pt_BR',
            'limited_time_offer' => '2025-06-01T00:00:00',
            'buttons'            => 'url',
            'buttons_vars'       => 'pagina',
        ]);

        $types       = array_column($capturedPayload['template']['components'], 'type');
        $ltoIndex    = array_search('limited_time_offer', $types);
        $buttonIndex = array_search('button', $types);

        $this->assertNotFalse($ltoIndex);
        $this->assertNotFalse($buttonIndex);
        $this->assertLessThan($buttonIndex, $ltoIndex);
    }

    public function testLimitedTimeOfferWithAllComponents(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'            => 'nome_template',
            'language'           => 'pt_BR',
            'url_arquivo'        => 'https://example.com/banner.jpg',
            'vars'               => 'nome',
            'nome'               => 'Maria',
            'limited_time_offer' => '2025-06-01T12:00:00',
            'buttons'            => 'url',
            'buttons_vars'       => 'link',
        ]);

        $types = array_column($capturedPayload['template']['components'], 'type');
        $this->assertContains('header', $types);
        $this->assertContains('body', $types);
        $this->assertContains('limited_time_offer', $types);
        $this->assertContains('button', $types);
        $this->assertLessThan(array_search('limited_time_offer', $types), array_search('body', $types));
        $this->assertLessThan(array_search('button', $types), array_search('limited_time_offer', $types));
    }

    // =========================================================================
    // Formatação de telefone
    // =========================================================================

    public function testPhoneWithPlusPrefixIsPreservedWithoutDoubleDdi(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '+5511999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertEquals('+5511999999999', $capturedPayload['to']);
    }

    public function testPhoneWith55PrefixGetsLeadingPlus(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '5511999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertEquals('+5511999999999', $capturedPayload['to']);
    }

    public function testPhoneWithoutCountryCodeGetsBrazilPrefix(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertEquals('+5511999999999', $capturedPayload['to']);
    }

    public function testBaseUrlTrailingSlashIsStripped(): void
    {
        $capturedUrl  = null;
        $mockResponse = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $url, array $options) use (&$capturedUrl, $mockResponse) {
                $capturedUrl = $url;
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages/', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertEquals('https://waba-v2.360dialog.io/messages', $capturedUrl);
    }

    // =========================================================================
    // Meta Cloud API (Facebook Graph)
    // =========================================================================

    public function testMetaCloudUrlUsesAuthorizationBearerHeader(): void
    {
        // Meta direto ainda não está na lista de endereços: o ramo do Bearer é coberto com a checagem desligada.
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=1');

        $capturedHeaders = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'wamid.abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedHeaders, $mockResponse) {
                $capturedHeaders = $options['headers'];
                return $mockResponse;
            });

        $this->api->sendMessage(
            'EAABsToken123',
            'https://graph.facebook.com/v18.0/123456789/messages',
            '11999999999',
            ['content' => 'template', 'language' => 'pt_BR']
        );

        $this->assertEquals('Bearer EAABsToken123', $capturedHeaders['Authorization']);
        $this->assertArrayNotHasKey('D360-API-KEY', $capturedHeaders);
    }

    public function testDialog360UrlUsesD360ApiKeyHeader(): void
    {
        $capturedHeaders = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedHeaders, $mockResponse) {
                $capturedHeaders = $options['headers'];
                return $mockResponse;
            });

        $this->api->sendMessage(
            'MY_360_KEY',
            'https://waba-v2.360dialog.io/messages',
            '11999999999',
            ['content' => 'template', 'language' => 'pt_BR']
        );

        $this->assertEquals('MY_360_KEY', $capturedHeaders['D360-API-KEY']);
        $this->assertArrayNotHasKey('Authorization', $capturedHeaders);
    }

    public function testMetaCloudSuccessResponse(): void
    {
        // Meta direto ainda não está na lista de endereços: o ramo do Bearer é coberto com a checagem desligada.
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=1');

        $mockResponse = new Response(200, [], json_encode([
            'messaging_product' => 'whatsapp',
            'messages'          => [['id' => 'wamid.HBgN']],
        ]));

        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage(
            'EAABsToken123',
            'https://graph.facebook.com/v18.0/123456789/messages',
            '11999999999',
            ['content' => 'template', 'language' => 'pt_BR']
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('wamid.HBgN', $result['wamid']);
    }

    public function testMetaCloudHttpError401(): void
    {
        // Meta direto ainda não está na lista de endereços: o ramo do Bearer é coberto com a checagem desligada.
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=1');

        $mockResponse = new Response(401, [], json_encode([
            'error' => ['message' => 'Invalid OAuth access token', 'code' => 190],
        ]));
        $this->mockClient->method('request')->willReturn($mockResponse);

        $result = $this->api->sendMessage(
            'token_invalido',
            'https://graph.facebook.com/v18.0/123456789/messages',
            '11999999999',
            ['content' => 'template', 'language' => 'pt_BR']
        );

        $this->assertFalse($result['success']);
        $this->assertEquals(401, $result['http_status']);
        $this->assertStringContainsString('Invalid OAuth access token', $result['error']);
    }

    // =========================================================================
    // Endpoint de Marketing Messages — fallback para /messages
    // =========================================================================

    private const MM_URL       = 'https://waba-v2.360dialog.io/marketing_messages';
    private const MESSAGES_URL = 'https://waba-v2.360dialog.io/messages';

    private static function marketingOnlyRejection(): Response
    {
        return new Response(400, [], json_encode(['error' => [
            'message'    => '(#131055) Method not allowed',
            'type'       => 'OAuthException',
            'code'       => 131055,
            'error_data' => ['messaging_product' => 'whatsapp', 'details' => 'Only marketing template messages are supported'],
        ]]));
    }

    /**
     * @return array<string, mixed>
     */
    private function sendTo(string $url, string $template = 'cs_ativacao_disc1'): array
    {
        return $this->api->sendMessage('API_KEY', $url, '11999999999', ['content' => $template, 'language' => 'pt_BR']);
    }

    public function testUtilityTemplateRejectedByMarketingEndpointIsResentToMessages(): void
    {
        $urls = [];
        $this->mockClient->expects($this->exactly(2))->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return 1 === count($urls)
                    ? self::marketingOnlyRejection()
                    : new Response(200, [], json_encode(['messages' => [['id' => 'wamid.utility']]]));
            });

        $result = $this->sendTo(self::MM_URL);

        $this->assertTrue($result['success']);
        $this->assertSame('wamid.utility', $result['wamid']);
        $this->assertSame([self::MM_URL, self::MESSAGES_URL], $urls);
    }

    public function testRejectedTemplateGoesStraightToMessagesOnNextSend(): void
    {
        $urls = [];
        $this->mockClient->expects($this->exactly(3))->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return 1 === count($urls)
                    ? self::marketingOnlyRejection()
                    : new Response(200, [], json_encode(['messages' => [['id' => 'wamid.x']]]));
            });

        $this->sendTo(self::MM_URL);
        $this->sendTo(self::MM_URL);

        $this->assertSame([self::MM_URL, self::MESSAGES_URL, self::MESSAGES_URL], $urls);
    }

    public function testRejectionOfOneTemplateDoesNotRerouteOthers(): void
    {
        $urls = [];
        $this->mockClient->expects($this->exactly(3))->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return 1 === count($urls)
                    ? self::marketingOnlyRejection()
                    : new Response(200, [], json_encode(['messages' => [['id' => 'wamid.x']]]));
            });

        $this->sendTo(self::MM_URL, 'cs_ativacao_disc1');
        $this->sendTo(self::MM_URL, 'promo_black_friday');

        $this->assertSame([self::MM_URL, self::MESSAGES_URL, self::MM_URL], $urls);
    }

    public function testMarketingTemplateStaysOnMarketingEndpoint(): void
    {
        $urls = [];
        $this->mockClient->expects($this->once())->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return new Response(200, [], json_encode(['messages' => [['id' => 'wamid.mkt']]]));
            });

        $result = $this->sendTo(self::MM_URL.'/');

        $this->assertTrue($result['success']);
        $this->assertSame([self::MM_URL], $urls);
    }

    public function testOtherMarketingEndpointErrorIsNotRetriedOnMessages(): void
    {
        $this->mockClient->expects($this->once())->method('request')
            ->willReturn(new Response(400, [], json_encode(['error' => ['message' => '(#132001) Template name does not exist', 'code' => 132001]])));

        $result = $this->sendTo(self::MM_URL);

        $this->assertFalse($result['success']);
        $this->assertSame(400, $result['http_status']);
    }

    public function testMessagesEndpointErrorWithSameCodeIsNotRetried(): void
    {
        $this->mockClient->expects($this->once())->method('request')
            ->willReturn(self::marketingOnlyRejection());

        $result = $this->sendTo(self::MESSAGES_URL);

        $this->assertFalse($result['success']);
    }

    public function testFallbackFailureIsReturnedAsTheResult(): void
    {
        $urls = [];
        $this->mockClient->expects($this->exactly(2))->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return 1 === count($urls)
                    ? self::marketingOnlyRejection()
                    : new Response(503, [], json_encode(['error' => ['message' => 'Service unavailable']]));
            });

        $result = $this->sendTo(self::MM_URL);

        $this->assertFalse($result['success']);
        $this->assertSame(503, $result['http_status']);
        $this->assertTrue($result['retryable']);
    }

    // =========================================================================
    // Roteamento pela categoria do template
    // =========================================================================

    /**
     * @param array<int, string> $urls recebe as URLs chamadas, na ordem
     */
    private function apiWithCategory(?string $category, array &$urls): DialogHSMApi
    {
        $resolver = $this->createMock(\MauticPlugin\DialogHSMBundle\Service\TemplateCategoryResolver::class);
        $resolver->method('getCategory')->willReturn($category);

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return new Response(200, [], json_encode(['messages' => [['id' => 'wamid.cat']]]));
            });

        return new DialogHSMApi($this->mockClient, $this->mockLogger, self::createDnsResolver(), $resolver);
    }

    public function testUtilityTemplateGoesStraightToMessages(): void
    {
        $urls   = [];
        $result = $this->apiWithCategory('UTILITY', $urls)
            ->sendMessage('API_KEY', self::MM_URL, '11999999999', ['content' => 'cs_ativacao_disc1', 'language' => 'pt_BR']);

        $this->assertTrue($result['success']);
        $this->assertSame([self::MESSAGES_URL], $urls);
    }

    public function testAuthenticationTemplateGoesStraightToMessages(): void
    {
        $urls = [];
        $this->apiWithCategory('AUTHENTICATION', $urls)
            ->sendMessage('API_KEY', self::MM_URL, '11999999999', ['content' => 'otp', 'language' => 'pt_BR']);

        $this->assertSame([self::MESSAGES_URL], $urls);
    }

    public function testMarketingCategoryKeepsMarketingEndpoint(): void
    {
        $urls = [];
        $this->apiWithCategory('MARKETING', $urls)
            ->sendMessage('API_KEY', self::MM_URL, '11999999999', ['content' => 'promo', 'language' => 'pt_BR']);

        $this->assertSame([self::MM_URL], $urls);
    }

    public function testUnknownCategoryKeepsMarketingEndpoint(): void
    {
        $urls = [];
        $this->apiWithCategory(null, $urls)
            ->sendMessage('API_KEY', self::MM_URL, '11999999999', ['content' => 'novo', 'language' => 'pt_BR']);

        $this->assertSame([self::MM_URL], $urls);
    }

    public function testCategoryIsNotConsultedForMessagesEndpoint(): void
    {
        $resolver = $this->createMock(\MauticPlugin\DialogHSMBundle\Service\TemplateCategoryResolver::class);
        $resolver->expects($this->never())->method('getCategory');
        $this->mockClient->method('request')->willReturn(new Response(200, [], json_encode(['messages' => [['id' => 'w']]])));

        (new DialogHSMApi($this->mockClient, $this->mockLogger, self::createDnsResolver(), $resolver))
            ->sendMessage('API_KEY', self::MESSAGES_URL, '11999999999', ['content' => 'promo', 'language' => 'pt_BR']);
    }

    public function testStaleMarketingCategoryStillFallsBackOn131055(): void
    {
        $resolver = $this->createMock(\MauticPlugin\DialogHSMBundle\Service\TemplateCategoryResolver::class);
        $resolver->method('getCategory')->willReturn('MARKETING');

        $urls = [];
        $this->mockClient->expects($this->exactly(2))->method('request')
            ->willReturnCallback(function (string $m, string $url) use (&$urls) {
                $urls[] = $url;

                return 1 === count($urls)
                    ? self::marketingOnlyRejection()
                    : new Response(200, [], json_encode(['messages' => [['id' => 'wamid.x']]]));
            });

        $result = (new DialogHSMApi($this->mockClient, $this->mockLogger, self::createDnsResolver(), $resolver))
            ->sendMessage('API_KEY', self::MM_URL, '11999999999', ['content' => 'reclassificado', 'language' => 'pt_BR']);

        $this->assertTrue($result['success']);
        $this->assertSame([self::MM_URL, self::MESSAGES_URL], $urls);
    }

    public function testMetaCloudPayloadFormatIsIdenticalTo360dialog(): void
    {
        // Meta direto ainda não está na lista de endereços: o ramo do Bearer é coberto com a checagem desligada.
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=1');

        $payloadDialog = null;
        $payloadMeta   = null;
        $mockResponse  = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->expects($this->exactly(2))->method('request')
            ->willReturnCallback(function (string $m, string $url, array $options) use (&$payloadDialog, &$payloadMeta, $mockResponse) {
                if (str_contains($url, 'graph.facebook.com')) {
                    $payloadMeta = $options['json'];
                } else {
                    $payloadDialog = $options['json'];
                }
                return $mockResponse;
            });

        $data = [
            'content'     => 'template_promo',
            'language'    => 'pt_BR',
            'vars'        => 'nome',
            'nome'        => 'Carlos',
            'url_arquivo' => 'https://example.com/img.jpg',
        ];

        $this->api->sendMessage('KEY_360', 'https://waba-v2.360dialog.io/messages', '11999999999', $data);
        $this->api->sendMessage('TOKEN_META', 'https://graph.facebook.com/v18.0/999/messages', '11999999999', $data);

        $this->assertEquals($payloadDialog, $payloadMeta, 'O payload deve ser idêntico para ambos os provedores');
    }

    // =========================================================================
    // SSRF — rejeição de URLs de mídia (url_arquivo)
    // =========================================================================

    public function testMediaHttpUrlIsRejected(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'http://example.com/image.jpg', // HTTP → rejeitado
        ]);

        $this->assertEmpty($capturedPayload['template']['components']);
    }

    public function testMediaMalformedUrlIsRejected(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'not-a-url',
        ]);

        $this->assertEmpty($capturedPayload['template']['components']);
    }

    // =========================================================================
    // SSRF — rejeição de baseUrl (novo: o endpoint da API também é validado)
    // =========================================================================

    public function testPrivateIpBaseUrlIsBlockedBeforeRequest(): void
    {
        // Garante que o Guzzle NÃO é chamado quando a baseUrl for privada
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'https://10.0.0.1/api', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('fora da lista de endereços permitidos', $result['error']);
        $this->assertNull($result['http_status']);
        $this->assertNull($result['wamid']);
    }

    public function testLocalhostBaseUrlIsBlocked(): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'https://localhost/api', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('fora da lista de endereços permitidos', $result['error']);
    }

    public function testHttpSchemeBaseUrlIsBlocked(): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'http://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('fora da lista de endereços permitidos', $result['error']);
    }

    public function testLoopbackBaseUrlIsBlocked(): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'https://127.0.0.1/api', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
    }

    public function testAwsMetadataBaseUrlIsBlocked(): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'https://169.254.169.254/api', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
    }

    public function testBaseUrlWithHostnameThatResolvesToPrivateIpIsBlocked(): void
    {
        // Endereço da lista cujo DNS passa a apontar para IP interno: a lista não dispensa a checagem do IP
        $this->mockClient->expects($this->never())->method('request');
        $api = new DialogHSMApi($this->mockClient, $this->mockLogger, static fn (string $host): string => '172.16.0.1');

        $result = $api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('URL da API inválida', $result['error']);
    }

    public function testBaseUrlWithHostnameThatResolvesToCgnatIsBlocked(): void
    {
        // CGNAT (100.64.0.0/10) não é privado nem reservado para o PHP; só cai com FILTER_FLAG_GLOBAL_RANGE
        $this->mockClient->expects($this->never())->method('request');
        $api = new DialogHSMApi($this->mockClient, $this->mockLogger, static fn (string $host): string => '100.64.0.1');

        $result = $api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('URL da API inválida', $result['error']);
    }

    public function testBaseUrlWithUnresolvableHostnameIsBlocked(): void
    {
        // hostname não mapeado no stub → gethostbyname retorna o próprio hostname → falha de resolução
        $this->mockClient->expects($this->never())->method('request');

        $api = new DialogHSMApi($this->mockClient, $this->mockLogger, static fn (string $host): string => $host);

        $result = $api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['retryable'], 'DNS sem resposta é instabilidade: precisa de retry, não falha definitiva.');
        $this->assertStringContainsString('DNS', $result['error']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function urlsOutsideProviders(): iterable
    {
        yield 'servidor público qualquer' => ['https://atacante.example.com/messages'];
        yield 'domínio parecido'          => ['https://waba-v2.360dialog.io.atacante.com/messages'];
        yield 'sufixo sem ponto'          => ['https://evil360dialog.io/messages'];
        yield 'usuário na URL'            => ['https://waba-v2.360dialog.io@atacante.com/messages'];
        yield 'porta fora da padrão'      => ['https://waba-v2.360dialog.io:8443/messages'];
    }

    /**
     * @dataProvider urlsOutsideProviders
     */
    public function testBaseUrlOutsideProvidersNeverReceivesTheKey(string $url): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', $url, '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertStringContainsString('fora da lista de endereços permitidos', $result['error']);
    }

    public function testBlockedUrlIsNotRetryable(): void
    {
        $result = $this->api->sendMessage('API_KEY', 'https://10.0.0.1/api', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($result['retryable']);
    }

    public function testRequestHasConnectAndTotalTimeout(): void
    {
        $this->mockClient->expects($this->once())
            ->method('request')
            ->with('POST', $this->anything(), $this->callback(function (array $options): bool {
                $this->assertGreaterThan(0, $options['connect_timeout'] ?? 0);
                $this->assertGreaterThan(0, $options['timeout'] ?? 0);

                return true;
            }))
            ->willReturn(new Response(200, [], json_encode(['messages' => [['id' => 'wamid.t']]])));

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);
    }

    public function testInvalidPayloadDataIsAPermanentFailureWithoutRequest(): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR', 'limited_time_offer' => 'não é uma data',
        ]);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertStringContainsString('Payload inválido', $result['error']);
    }

    // =========================================================================
    // DNS Pinning — CURLOPT_RESOLVE fixa o IP no socket (anti-rebinding)
    // =========================================================================

    public function testSendMessagePinsBaseUrlIpViaCurlResolve(): void
    {
        // Verifica que o CURLOPT_RESOLVE é enviado com o IP resolvido pelo stub (1.2.3.4)
        $capturedCurl = null;
        $mockResponse = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedCurl, $mockResponse) {
                $capturedCurl = $options['curl'] ?? [];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertArrayHasKey(\CURLOPT_RESOLVE, $capturedCurl, 'CURLOPT_RESOLVE deve estar presente nas opções curl');
        $resolveEntries = $capturedCurl[\CURLOPT_RESOLVE];
        $this->assertNotEmpty($resolveEntries);
        // Formato esperado: "hostname:porta:ip"
        $this->assertEquals('waba-v2.360dialog.io:443:1.2.3.4', $resolveEntries[0]);
    }

    public function testCurlResolveUsesCorrectPortForDefaultHttps(): void
    {
        // Porta 443 deve ser usada quando a URL não especifica porta explicitamente
        $capturedCurl = null;
        $mockResponse = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedCurl, $mockResponse) {
                $capturedCurl = $options['curl'] ?? [];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertStringContainsString(':443:', $capturedCurl[\CURLOPT_RESOLVE][0]);
    }

    public function testCurlResolveContainsResolvedIpNotHostname(): void
    {
        // O IP no CURLOPT_RESOLVE deve ser o IP numérico (stub retorna 1.2.3.4), não o hostname
        $capturedCurl = null;
        $mockResponse = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedCurl, $mockResponse) {
                $capturedCurl = $options['curl'] ?? [];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $entry = $capturedCurl[\CURLOPT_RESOLVE][0] ?? '';
        $this->assertStringEndsWith(':1.2.3.4', $entry, 'O valor deve terminar com o IP resolvido');
        $this->assertStringNotContainsString('waba-v2.360dialog.io:waba-v2.360dialog.io', $entry);
    }

    public function testSendMessageDoesNotFollowRedirectsNorUseProxy(): void
    {
        // Redirect levaria o D360-API-KEY a um host não validado; proxy resolveria o DNS por conta
        // própria e anularia o CURLOPT_RESOLVE.
        $capturedOptions = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedOptions, $mockResponse) {
                $capturedOptions = $options;
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($capturedOptions['allow_redirects']);
        $this->assertSame('', $capturedOptions['proxy']);
    }

    public function testRedirectResponseIsNotFollowedAndCountsAsFailure(): void
    {
        $calls = 0;
        $this->mockClient->method('request')
            ->willReturnCallback(function () use (&$calls) {
                ++$calls;
                return new Response(302, ['Location' => 'https://internal.corp/roubar']);
            });

        $result = $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertSame(1, $calls);
        $this->assertFalse($result['success']);
        $this->assertSame(302, $result['http_status']);
    }

    public function testRedirectsStayOffWhenSsrfCheckIsDisabled(): void
    {
        // Sem a checagem (só em dev, fake API local) não há IP fixado: o proxy do ambiente fica
        // valendo, mas o redirect continua desligado.
        putenv('DIALOGHSM_DISABLE_SSRF_CHECK=1');
        $capturedOptions = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedOptions, $mockResponse) {
                $capturedOptions = $options;
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content' => 'template', 'language' => 'pt_BR',
        ]);

        $this->assertFalse($capturedOptions['allow_redirects']);
        $this->assertArrayNotHasKey('proxy', $capturedOptions);
    }

    public function testMediaUrlOriginalHostnameIsPreserved(): void
    {
        // A URL de mídia é enviada ao 360dialog com o hostname original —
        // quem faz o fetch é o 360dialog, não o Mautic, então substituir por IP
        // causaria falha de TLS (certificado é para o domínio, não para o IP).
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://cdn.example.com/banner.jpg',
        ]);

        $link = $capturedPayload['template']['components'][0]['parameters'][0]['image']['link'];
        $this->assertEquals('https://cdn.example.com/banner.jpg', $link);
    }

    public function testMediaUrlPathAndQueryArePreserved(): void
    {
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/pasta/arquivo.pdf?v=2&token=abc',
        ]);

        $link = $capturedPayload['template']['components'][0]['parameters'][0]['document']['link'];
        $this->assertEquals('https://example.com/pasta/arquivo.pdf?v=2&token=abc', $link);
    }

    public function testMediaUrlWithQueryStringIsAccepted(): void
    {
        // A regex de extensão deve aceitar URLs com query string (ex: imagem.jpg?v=3)
        $capturedPayload = null;
        $mockResponse    = new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$capturedPayload, $mockResponse) {
                $capturedPayload = $options['json'];
                return $mockResponse;
            });

        $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', [
            'content'     => 'template',
            'language'    => 'pt_BR',
            'url_arquivo' => 'https://example.com/imagem.jpg?v=3&cache=bust',
        ]);

        $components = $capturedPayload['template']['components'];
        $this->assertNotEmpty($components);
        $this->assertEquals('image', $components[0]['parameters'][0]['type']);
    }

    // =========================================================================
    // Componente carousel — cards de imagem
    // =========================================================================

    /**
     * Envia pela API com os dados padrão do template.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> o resultado de sendMessage
     */
    private function send(array $data): array
    {
        return $this->api->sendMessage('API_KEY', 'https://waba-v2.360dialog.io/messages', '11999999999', $data + [
            'content'  => 'nome_template',
            'language' => 'pt_BR',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> o payload enviado à API
     */
    private function sendAndCapture(array $data): array
    {
        $captured = null;

        $this->mockClient->method('request')
            ->willReturnCallback(function (string $m, string $u, array $options) use (&$captured) {
                $captured = $options['json'];

                return new Response(200, [], json_encode(['messages' => [['id' => 'abc']]]));
            });

        $this->send($data);

        return $captured;
    }

    /**
     * @param array<string, mixed> $result o resultado de sendMessage
     */
    private function assertRefused(array $result, string $needle): void
    {
        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertStringContainsString($needle, $result['error']);
    }

    /**
     * @return list<array{card_index: int, header_image_link: string}>
     */
    private static function cards(int $count): array
    {
        $cards = [];
        for ($i = 0; $i < $count; ++$i) {
            $cards[] = ['card_index' => $i, 'header_image_link' => "https://example.com/card{$i}.png"];
        }

        return $cards;
    }

    public function testCarouselComponentIsBuiltFromCards(): void
    {
        $payload  = $this->sendAndCapture(['vars' => 'nome', 'nome' => 'Ana', 'cards' => self::cards(3)]);
        $carousel = $payload['template']['components'][1];

        $this->assertSame(['body', 'carousel'], array_column($payload['template']['components'], 'type'));
        $this->assertCount(3, $carousel['cards']);
        foreach ($carousel['cards'] as $i => $card) {
            $this->assertSame([
                'card_index' => $i,
                'components' => [[
                    'type'       => 'header',
                    'parameters' => [['type' => 'image', 'image' => ['link' => "https://example.com/card{$i}.png"]]],
                ]],
            ], $card);
        }
    }

    public function testCarouselWithoutBodyVariablesHasNoBodyComponent(): void
    {
        $payload = $this->sendAndCapture(['cards' => self::cards(2)]);

        $this->assertSame(['carousel'], array_column($payload['template']['components'], 'type'));
    }

    public function testNoCardsMeansNoCarouselComponent(): void
    {
        $payload = $this->sendAndCapture(['vars' => 'nome', 'nome' => 'Ana']);

        $this->assertNotContains('carousel', array_column($payload['template']['components'], 'type'));
    }

    public function testATextCardsLabelFromACampaignPayloadIsNotACarousel(): void
    {
        // As ações de campanha montam o payload com pares rótulo => texto: um rótulo "cards" já era uma variável comum
        // do corpo e continua sendo. Só uma lista vira carrossel.
        $payload = $this->sendAndCapture(['vars' => 'nome,cards', 'nome' => 'Ana', 'cards' => 'qualquer coisa']);

        $this->assertSame(['body'], array_column($payload['template']['components'], 'type'));
        $this->assertSame('qualquer coisa', $payload['template']['components'][0]['parameters'][1]['text']);
    }

    public function testCardIndexDefaultsToThePositionOfTheCard(): void
    {
        $payload = $this->sendAndCapture(['cards' => [
            ['header_image_link' => 'https://example.com/a.png'],
            ['header_image_link' => 'https://example.com/b.png'],
        ]]);

        $this->assertSame([0, 1], array_column($payload['template']['components'][0]['cards'], 'card_index'));
    }

    public function testCardLinkWithoutImageExtensionIsAccepted(): void
    {
        // O que o formulário de templates aceita (https) tem de chegar à API: uma CDN pode servir a imagem sem extensão.
        $payload = $this->sendAndCapture(['cards' => [
            ['header_image_link' => 'https://cdn.example.com/media/123'],
            ['header_image_link' => 'https://cdn.example.com/media/456'],
        ]]);

        $this->assertSame(
            'https://cdn.example.com/media/123',
            $payload['template']['components'][0]['cards'][0]['components'][0]['parameters'][0]['image']['link']
        );
    }

    public function testTenCardsAreAccepted(): void
    {
        $payload = $this->sendAndCapture(['cards' => self::cards(10)]);

        $this->assertCount(10, $payload['template']['components'][0]['cards']);
    }

    /**
     * Dado inválido é erro permanente e a API nem é chamada.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}> [dados do payload, trecho do erro]
     */
    public static function invalidCardsProvider(): array
    {
        $outOfOrder                         = self::cards(3);
        $outOfOrder[2]['card_index']        = 3;
        $nonNumeric                         = self::cards(2);
        $nonNumeric[0]['card_index']        = 'abc'; // (int) 'abc' é 0: sem a checagem de número passaria na posição 0
        $decimal                            = self::cards(2);
        $decimal[1]['card_index']           = 1.9;   // (int) 1.9 é 1: sem a checagem de inteiro passaria na posição 1
        $scientific                         = self::cards(2);
        $scientific[1]['card_index']        = '1e0'; // is_numeric aceita notação científica
        $http                               = self::cards(2);
        $http[1]['header_image_link']       = 'http://example.com/card1.png';
        $noHost                             = self::cards(2);
        $noHost[0]['header_image_link']     = 'https:/arquivo.png'; // esquema https, nenhum servidor
        $noLink                             = self::cards(2);
        unset($noLink[0]['header_image_link']);

        return [
            'um card só'            => [['cards' => self::cards(1)], 'o carrossel exige de 2 a 10 cards'],
            'onze cards'            => [['cards' => self::cards(11)], 'o carrossel exige de 2 a 10 cards'],
            'card_index fora de ordem' => [['cards' => $outOfOrder], 'card_index inválido na posição 2'],
            'card_index não numérico' => [['cards' => $nonNumeric], 'card_index inválido na posição 0'],
            'card_index decimal'    => [['cards' => $decimal], 'card_index inválido na posição 1'],
            'card_index em notação científica' => [['cards' => $scientific], 'card_index inválido na posição 1'],
            'link http'             => [['cards' => $http], 'o card 1 precisa de um link de imagem https'],
            'link sem host'         => [['cards' => $noHost], 'o card 0 precisa de um link de imagem https'],
            'card sem link'         => [['cards' => $noLink], 'o card 0 precisa de um link de imagem https'],
            // Template de carrossel não tem header próprio: os dois juntos formam um payload que a Meta recusa.
            'cards com url_arquivo' => [['cards' => self::cards(2), 'url_arquivo' => 'https://example.com/image.jpg'], 'cards e url_arquivo não podem ser usados juntos'],
        ];
    }

    /**
     * @dataProvider invalidCardsProvider
     *
     * @param array<string, mixed> $data
     */
    public function testInvalidCardsAreRefusedWithoutARequest(array $data, string $needle): void
    {
        $this->mockClient->expects($this->never())->method('request');

        $this->assertRefused($this->send($data), $needle);
    }
}
