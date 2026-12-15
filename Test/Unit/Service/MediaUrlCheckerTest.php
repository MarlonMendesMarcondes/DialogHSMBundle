<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MauticPlugin\DialogHSMBundle\Service\MediaUrlChecker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Mídia do header que a Meta recusaria depois de aceitar o envio (#131053 "Media upload error").
 * Caso de produção: PNG de 5,4 MB no header de imagem (limite de 5 MB).
 */
class MediaUrlCheckerTest extends TestCase
{
    private const URL = 'https://midia.exemplo.com.br/media/images/banner.png';

    private Client&MockObject $client;
    private int $now = 1_700_000_000;

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<Response|\Throwable> respostas, em ordem */
    private array $responses = [];

    /** @var array<string, string> host → IP */
    private array $dns = ['midia.exemplo.com.br' => '93.184.215.14', 'cdn.exemplo.com.br' => '93.184.215.20'];

    private MediaUrlChecker $checker;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Client::class);
        $this->client->method('request')->willReturnCallback(function (string $method, string $url, array $options): Response {
            $this->calls[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $next          = array_shift($this->responses) ?? new Response(500);

            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next;
        });

        $this->checker = new MediaUrlChecker(
            $this->client,
            new NullLogger(),
            fn (string $host): string => $this->dns[$host] ?? $host,
            fn (): int => $this->now,
        );
    }

    public function testImageOverFiveMegabytesIsRejected(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '5394450'])];

        $reason = $this->checker->check('image', self::URL);

        $this->assertSame('o arquivo de imagem do header tem 5,14 MB; o limite do WhatsApp para imagem é 5 MB', $reason);
        $this->assertSame('HEAD', $this->calls[0]['method']);
    }

    public function testImageWithinLimitPasses(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '878609'])];

        $this->assertNull($this->checker->check('image', self::URL));
    }

    public function testImageExactlyAtLimitPasses(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (5 * 1_048_576)])];

        $this->assertNull($this->checker->check('image', self::URL));
    }

    public function testVideoAndDocumentUseTheirOwnLimits(): void
    {
        $this->responses = [
            new Response(200, ['Content-Type' => 'video/mp4', 'Content-Length' => (string) (10 * 1_048_576)]),
            new Response(200, ['Content-Type' => 'video/mp4', 'Content-Length' => (string) (17 * 1_048_576)]),
            new Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) (90 * 1_048_576)]),
        ];

        $this->assertNull($this->checker->check('video', 'https://midia.exemplo.com.br/a.mp4'));
        $this->assertStringContainsString('limite do WhatsApp para vídeo é 16 MB', (string) $this->checker->check('video', 'https://midia.exemplo.com.br/b.mp4'));
        $this->assertNull($this->checker->check('document', 'https://midia.exemplo.com.br/c.pdf'));
    }

    public function testNotFoundIsRejectedAfterGetFallback(): void
    {
        $this->responses = [new Response(404), new Response(404)];

        $reason = $this->checker->check('image', self::URL);

        $this->assertSame('a URL do arquivo de imagem do header responde HTTP 404 ('.self::URL.')', $reason);
        $this->assertSame(['HEAD', 'GET'], array_column($this->calls, 'method'));
    }

    /**
     * URL pré-assinada do S3 vale só para GET: o HEAD volta 403, o GET de 1 byte funciona e o
     * tamanho total vem do Content-Range.
     */
    public function testHeadRefusedFallsBackToRangedGet(): void
    {
        $this->responses = [
            new Response(403),
            new Response(206, ['Content-Type' => 'image/png', 'Content-Range' => 'bytes 0-0/7150591', 'Content-Length' => '1']),
        ];

        $reason = $this->checker->check('image', self::URL);

        $this->assertStringContainsString('6,82 MB', (string) $reason);
        $this->assertSame('bytes=0-0', $this->calls[1]['options']['headers']['Range']);
        $this->assertTrue($this->calls[1]['options']['stream']);
    }

    public function testHtmlPageInsteadOfFileIsRejected(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Length' => '3000'])];

        $this->assertStringContainsString('devolve uma página (text/html)', (string) $this->checker->check('image', self::URL));
    }

    public function testWrongMediaTypeIsRejected(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/webp', 'Content-Length' => '3000'])];

        $this->assertSame(
            'o arquivo de imagem do header é image/webp; o WhatsApp aceita image/jpeg, image/jpg, image/png',
            $this->checker->check('image', self::URL)
        );
    }

    public function testGenericContentTypeAndMissingLengthPass(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'application/octet-stream'])];

        $this->assertNull($this->checker->check('image', self::URL));
    }

    /**
     * @dataProvider inconclusiveResponses
     */
    public function testInconclusiveResponsesLetTheSendGoOn(Response|\Throwable $first, Response|\Throwable|null $second): void
    {
        $this->responses = array_values(array_filter([$first, $second]));

        $this->assertNull($this->checker->check('image', self::URL));
    }

    /**
     * @return iterable<string, array{0: Response|\Throwable, 1: Response|\Throwable|null}>
     */
    public static function inconclusiveResponses(): iterable
    {
        yield 'erro 5xx'          => [new Response(503), new Response(503)];
        yield 'rate limit'        => [new Response(429), new Response(429)];
        yield 'timeout'           => [new ConnectException('timeout', new Request('HEAD', self::URL)), null];
        yield 'timeout no GET'    => [new Response(405), new ConnectException('timeout', new Request('GET', self::URL))];
    }

    public function testPrivateAddressIsNeverRequested(): void
    {
        $this->dns['interno.exemplo.com.br'] = '10.0.0.5';

        $this->assertNull($this->checker->check('image', 'https://interno.exemplo.com.br/a.png'));
        $this->assertNull($this->checker->check('image', 'https://127.0.0.1/a.png'));
        $this->assertNull($this->checker->check('image', 'https://169.254.169.254/latest/meta-data/a.png'));
        // CGNAT (100.64.0.0/10) não é privado nem reservado para o PHP; só cai com FILTER_FLAG_GLOBAL_RANGE
        $this->assertNull($this->checker->check('image', 'https://100.64.0.1/a.png'));
        $this->assertSame([], $this->calls);
    }

    public function testResolvedIpIsPinnedOnTheConnection(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '100'])];

        $this->checker->check('image', self::URL);

        $this->assertSame(['midia.exemplo.com.br:443:93.184.215.14'], $this->calls[0]['options']['curl'][\CURLOPT_RESOLVE]);
        $this->assertFalse($this->calls[0]['options']['allow_redirects']);
        $this->assertSame('', $this->calls[0]['options']['proxy']);
    }

    public function testRedirectIsFollowedAndValidated(): void
    {
        $this->responses = [
            new Response(302, ['Location' => 'https://cdn.exemplo.com.br/x/banner.png']),
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '9000000']),
        ];

        $this->assertStringContainsString('8,58 MB', (string) $this->checker->check('image', self::URL));
        $this->assertSame('https://cdn.exemplo.com.br/x/banner.png', $this->calls[1]['url']);
        $this->assertSame(['cdn.exemplo.com.br:443:93.184.215.20'], $this->calls[1]['options']['curl'][\CURLOPT_RESOLVE]);
    }

    public function testRedirectToPrivateAddressIsNotFollowed(): void
    {
        $this->responses = [new Response(301, ['Location' => 'http://192.168.0.10/admin.png'])];

        $this->assertNull($this->checker->check('image', self::URL));
        $this->assertCount(1, $this->calls);
    }

    public function testRelativeRedirectKeepsTheOrigin(): void
    {
        $this->responses = [
            new Response(301, ['Location' => '/novo/banner.png']),
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '100']),
        ];

        $this->checker->check('image', self::URL);

        $this->assertSame('https://midia.exemplo.com.br/novo/banner.png', $this->calls[1]['url']);
    }

    public function testResultIsCachedPerUrl(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '5394450'])];

        $first  = $this->checker->check('image', self::URL);
        $second = $this->checker->check('image', self::URL);

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->calls);
    }

    /**
     * O caso de produção se resolveu trocando o arquivo: depois do prazo do cache, a URL é
     * consultada de novo.
     */
    public function testCacheExpiresSoAReplacedFileIsSeen(): void
    {
        $this->responses = [
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '5394450']),
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '878609']),
        ];

        $this->assertNotNull($this->checker->check('image', self::URL));

        $this->now += 601;

        $this->assertNull($this->checker->check('image', self::URL));
    }

    public function testInconclusiveResultIsRetriedSooner(): void
    {
        $this->responses = [
            new Response(503),
            new Response(503),
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '5394450']),
        ];

        $this->assertNull($this->checker->check('image', self::URL));

        $this->now += 61;

        $this->assertNotNull($this->checker->check('image', self::URL));
    }

    public function testUnknownTypeIsNotChecked(): void
    {
        $this->assertNull($this->checker->check('text', self::URL));
        $this->assertSame([], $this->calls);
    }

    public function testOnlyASizeRejectionCountsAsOversizedImage(): void
    {
        $this->responses = [
            new Response(200, ['Content-Type' => 'image/png', 'Content-Length' => '5394450']),
            new Response(200, ['Content-Type' => 'image/webp', 'Content-Length' => '9000000']),
            new Response(404),
            new Response(404),
        ];

        $this->assertTrue($this->checker->isOversizedImage(self::URL));
        $this->assertFalse($this->checker->isOversizedImage('https://midia.exemplo.com.br/b.webp'));
        $this->assertFalse($this->checker->isOversizedImage('https://midia.exemplo.com.br/sumiu.png'));
        $this->assertCount(4, $this->calls, 'isOversizedImage usa o resultado em cache da checagem.');
        $this->assertTrue($this->checker->isOversizedImage(self::URL));
        $this->assertCount(4, $this->calls);
    }

    public function testDownloadReadsTheWholeFileWithoutRange(): void
    {
        $this->responses = [new Response(200, ['Content-Type' => 'image/png'], 'conteudo-da-imagem')];

        $this->assertSame('conteudo-da-imagem', $this->checker->download(self::URL, 1000));
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertArrayNotHasKey('headers', $this->calls[0]['options']);
        $this->assertSame(30, $this->calls[0]['options']['timeout']);
    }

    public function testDownloadAboveTheLimitIsAbandoned(): void
    {
        $this->responses = [new Response(200, [], str_repeat('x', 2000))];

        $this->assertNull($this->checker->download(self::URL, 1000));
    }

    public function testDownloadOfPrivateAddressOrErrorReturnsNull(): void
    {
        $this->responses = [new Response(404)];

        $this->assertNull($this->checker->download('https://10.0.0.1/a.png', 1000));
        $this->assertNull($this->checker->download(self::URL, 1000));
        $this->assertCount(1, $this->calls);
    }
}
