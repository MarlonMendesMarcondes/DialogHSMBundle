<?php

declare(strict_types=1);

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use MauticPlugin\DialogHSMBundle\Service\HeaderImageCompressor;
use MauticPlugin\DialogHSMBundle\Service\MediaUrlChecker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Cópia reduzida da imagem do header acima de 5 MB. Usa o GD de verdade: o que se testa é o
 * arquivo gerado (dimensão, formato, transparência), não só o fluxo.
 */
class HeaderImageCompressorTest extends TestCase
{
    private const ORIGINAL = 'https://cdn.exemplo.com.br/banner.png';
    private const SITE     = 'https://mkt.exemplo.com.br';

    private MediaUrlChecker&MockObject $checker;
    private string $imagesDir;
    private int $now = 1_700_000_000;
    private int $downloads = 0;

    /** @var string|null conteúdo devolvido pelo download */
    private ?string $remote = null;

    /** @var array<string, string|null> link da cópia → motivo devolvido pela checagem */
    private array $copyCheck = [];

    private HeaderImageCompressor $compressor;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD indisponível');
        }

        $this->imagesDir = sys_get_temp_dir().'/dialoghsm_compress_'.bin2hex(random_bytes(4));
        mkdir($this->imagesDir.'/media/images', 0777, true);

        $this->checker = $this->createMock(MediaUrlChecker::class);
        $this->checker->method('download')->willReturnCallback(function (): ?string {
            ++$this->downloads;

            return $this->remote;
        });
        $this->checker->method('check')->willReturnCallback(fn (string $type, string $url): ?string => $this->copyCheck[$url] ?? null);

        $paths = $this->createMock(PathsHelper::class);
        $paths->method('getSystemPath')->willReturnCallback(
            fn (string $name, bool $full = false): string => $full ? $this->imagesDir.'/media/images' : 'media/images'
        );

        $params = $this->createMock(CoreParametersHelper::class);
        $params->method('get')->willReturnCallback(static fn (string $key): mixed => 'site_url' === $key ? self::SITE.'/' : null);

        $this->compressor = new HeaderImageCompressor($this->checker, $paths, $params, new NullLogger(), fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imagesDir.'/media/images/'.HeaderImageCompressor::SUBDIR.'/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->imagesDir.'/media/images/'.HeaderImageCompressor::SUBDIR);
        @rmdir($this->imagesDir.'/media/images');
        @rmdir($this->imagesDir.'/media');
        @rmdir($this->imagesDir);
    }

    private static function png(int $width, int $height, bool $transparentCorner = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 20, 80, 160));
        imagefilledrectangle($image, (int) ($width / 4), (int) ($height / 4), (int) ($width / 2), (int) ($height / 2), imagecolorallocate($image, 250, 200, 0));

        if ($transparentCorner) {
            imagefilledrectangle($image, 0, 0, (int) ($width / 10), (int) ($height / 10), imagecolorallocatealpha($image, 0, 0, 0, 127));
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private static function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 200, 30, 30));

        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    private function copyPath(string $url): string
    {
        $this->assertStringStartsWith(self::SITE.'/media/images/'.HeaderImageCompressor::SUBDIR.'/', $url);

        return $this->imagesDir.'/media/images/'.HeaderImageCompressor::SUBDIR.'/'.basename($url);
    }

    public function testLargePngBecomesPngWith1600pxOnTheLongestSide(): void
    {
        $this->remote = self::png(3780, 1890);

        $url = $this->compressor->compress(self::ORIGINAL);

        $this->assertNotNull($url);
        $this->assertStringEndsWith('.png', $url);
        $size = getimagesize($this->copyPath((string) $url));
        $this->assertSame([1600, 800, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
    }

    public function testPortraitImageIsLimitedByItsHeight(): void
    {
        $this->remote = self::png(1800, 3600);

        $size = getimagesize($this->copyPath((string) $this->compressor->compress(self::ORIGINAL)));

        $this->assertSame([800, 1600], [$size[0], $size[1]]);
    }

    public function testJpegStaysJpeg(): void
    {
        $this->remote = self::jpeg(4000, 2000);

        $url = (string) $this->compressor->compress(self::ORIGINAL);

        $this->assertStringEndsWith('.jpg', $url);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($this->copyPath($url))[2]);
    }

    public function testPngTransparencyIsKept(): void
    {
        $this->remote = self::png(3200, 1600, transparentCorner: true);

        $copy  = imagecreatefrompng($this->copyPath((string) $this->compressor->compress(self::ORIGINAL)));
        $alpha = (imagecolorat($copy, 5, 5) >> 24) & 0x7F;

        $this->assertSame(127, $alpha);
    }

    /**
     * PNG de ruído não comprime: mesmo com 1600 px passa de 5 MB e vira JPEG (fundo branco).
     */
    public function testPngStillOverTheLimitFallsBackToJpeg(): void
    {
        $image = imagecreatetruecolor(1600, 1600);
        for ($y = 0; $y < 1600; ++$y) {
            for ($x = 0; $x < 1600; ++$x) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image, null, 0);
        $this->remote = (string) ob_get_clean();

        $url = (string) $this->compressor->compress(self::ORIGINAL);

        $this->assertStringEndsWith('.jpg', $url);
        $this->assertLessThanOrEqual(MediaUrlChecker::MAX_BYTES['image'], filesize($this->copyPath($url)));
    }

    public function testSameContentReusesTheSameFile(): void
    {
        $this->remote = self::png(3200, 1600);

        $first = $this->compressor->compress(self::ORIGINAL);
        $this->now += 601;
        $second = $this->compressor->compress('https://outro.exemplo.com.br/mesma-imagem.png');

        $this->assertSame($first, $second);
        $this->assertCount(1, glob($this->imagesDir.'/media/images/'.HeaderImageCompressor::SUBDIR.'/*') ?: []);
    }

    public function testResultIsCachedPerUrl(): void
    {
        $this->remote = self::png(3200, 1600);

        $this->compressor->compress(self::ORIGINAL);
        $this->compressor->compress(self::ORIGINAL);

        $this->assertSame(1, $this->downloads);
    }

    public function testCopyWhoseLinkDoesNotRespondIsNotUsed(): void
    {
        $this->remote = self::png(3200, 1600);
        $hash         = substr(sha1($this->remote), 0, 20);

        $this->copyCheck[self::SITE.'/media/images/'.HeaderImageCompressor::SUBDIR."/{$hash}.png"] = 'a URL do arquivo de imagem do header responde HTTP 404';

        $this->assertNull($this->compressor->compress(self::ORIGINAL));
    }

    public function testSiteUrlWithoutHttpsIsNotUsed(): void
    {
        $params = $this->createMock(CoreParametersHelper::class);
        $params->method('get')->willReturn('http://mkt.exemplo.com.br');
        $paths = $this->createMock(PathsHelper::class);
        $paths->method('getSystemPath')->willReturn($this->imagesDir.'/media/images');

        $this->remote = self::png(3200, 1600);
        $compressor   = new HeaderImageCompressor($this->checker, $paths, $params, new NullLogger());

        $this->assertNull($compressor->compress(self::ORIGINAL));
        $this->assertSame(0, $this->downloads, 'Sem HTTPS nem baixa a imagem.');
    }

    /**
     * @dataProvider unusableDownloads
     */
    public function testUnusableDownloadReturnsNull(?string $content): void
    {
        $this->remote = $content;

        $this->assertNull($this->compressor->compress(self::ORIGINAL));
        $this->assertSame([], glob($this->imagesDir.'/media/images/'.HeaderImageCompressor::SUBDIR.'/*') ?: []);
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function unusableDownloads(): iterable
    {
        yield 'download falhou'   => [null];
        yield 'não é imagem'      => ['<html>login</html>'];
        yield 'gif'               => [base64_decode('R0lGODlhAQABAAAAACw=')];
        // Só o cabeçalho de um PNG 10000×10000: o tamanho é lido sem decodificar a imagem.
        yield 'pixels demais'     => ["\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 10000, 10000)."\x08\x02\x00\x00\x00".pack('N', 0)];
    }

    // =========================================================================
    // Memória do worker: imagem que não cabe não é decodificada
    // =========================================================================

    public function testPhonePhotoFitsInA512MbWorker(): void
    {
        $this->assertTrue(HeaderImageCompressor::fitsInMemory(4000, 3000, '512M', 100 * 1_048_576));
    }

    public function testLargeImageDoesNotFitInA128MbWorker(): void
    {
        // 30 MP ≈ 150 MB só para decodificar
        $this->assertFalse(HeaderImageCompressor::fitsInMemory(6000, 5000, '128M', 40 * 1_048_576));
    }

    public function testUnlimitedMemoryAlwaysFits(): void
    {
        $this->assertTrue(HeaderImageCompressor::fitsInMemory(6000, 5000, '-1', 400 * 1_048_576));
    }

    public function testGigabyteLimitIsUnderstood(): void
    {
        $this->assertTrue(HeaderImageCompressor::fitsInMemory(6000, 5000, '1G', 100 * 1_048_576));
    }
}
