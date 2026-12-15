<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Psr\Log\LoggerInterface;

/**
 * Gera uma cópia reduzida da imagem do header que passou do limite do WhatsApp (5 MB) e devolve
 * o link público dela. A original não é tocada: a cópia fica em media/images/dialoghsm/, com o
 * nome tirado do hash do conteúdo — a mesma imagem vira sempre o mesmo arquivo, e uma imagem
 * trocada no mesmo link gera outro.
 *
 * Lado maior reduzido a MAX_SIDE px: mais que isso não aparece na tela do celular. PNG continua
 * PNG (texto e logo nítidos, transparência mantida); se ainda passar do limite, vira JPEG.
 * JPEG continua JPEG.
 *
 * Qualquer falha (download, formato, imagem grande demais para a memória, gravação, link da cópia
 * que não responde) devolve null: quem chama segue com a reprovação de antes.
 */
class HeaderImageCompressor
{
    public const SUBDIR = 'dialoghsm';

    private const MAX_SIDE     = 1600;
    private const JPEG_QUALITY = 85;

    // Acima disso o GD precisaria de centenas de MB para decodificar (~5 bytes por pixel).
    private const MAX_PIXELS = 30_000_000;

    // Folga para a imagem redimensionada e o encode, além da decodificação.
    private const MEMORY_MARGIN_BYTES = 32 * 1_048_576;

    // Imagem maior que isso nem é baixada.
    private const MAX_DOWNLOAD_BYTES = 50 * 1_048_576;

    private const CACHE_SECONDS     = 600;
    private const CACHE_MAX_ENTRIES = 200;

    /** @var callable(): int */
    private $clock;

    /** @var array<string, array{url: string|null, expiresAt: int}> */
    private array $cache = [];

    /**
     * @param callable(): int|null $clock injetável para testes; padrão time()
     */
    public function __construct(
        private MediaUrlChecker $checker,
        private PathsHelper $pathsHelper,
        private CoreParametersHelper $coreParameters,
        private LoggerInterface $logger,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return string|null link público da cópia reduzida; null se não deu para gerar
     */
    public function compress(string $url): ?string
    {
        $now = ($this->clock)();

        if (isset($this->cache[$url]) && $this->cache[$url]['expiresAt'] > $now) {
            return $this->cache[$url]['url'];
        }

        try {
            $result = $this->createCopy($url);
        } catch (\Throwable $e) {
            $this->logger->warning('DialogHSM: falha ao comprimir a imagem do header', ['url' => $url, 'error' => $e->getMessage()]);
            $result = null;
        }

        if (count($this->cache) >= self::CACHE_MAX_ENTRIES) {
            $this->cache = array_slice($this->cache, (int) (self::CACHE_MAX_ENTRIES / 2), null, true);
        }

        $this->cache[$url] = ['url' => $result, 'expiresAt' => $now + self::CACHE_SECONDS];

        return $result;
    }

    private function createCopy(string $url): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        // A Meta só baixa mídia por HTTPS: com o site_url em http a cópia falharia do mesmo jeito.
        if (!str_starts_with(strtolower((string) $this->coreParameters->get('site_url')), 'https://')) {
            $this->logger->warning('DialogHSM: imagem do header não comprimida: site_url sem HTTPS');

            return null;
        }

        $original = $this->checker->download($url, self::MAX_DOWNLOAD_BYTES);
        if (null === $original) {
            return null;
        }

        $info = @getimagesizefromstring($original);
        if (false === $info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS
            || !self::fitsInMemory($width, $height, (string) ini_get('memory_limit'), memory_get_usage())) {
            $this->logger->warning('DialogHSM: imagem do header grande demais para comprimir', ['url' => $url, 'width' => $width, 'height' => $height]);

            return null;
        }

        $dir  = rtrim($this->pathsHelper->getSystemPath('images', true), '/').'/'.self::SUBDIR;
        $hash = substr(sha1($original), 0, 20);

        foreach (['png', 'jpg'] as $existing) {
            if (is_file("{$dir}/{$hash}.{$existing}")) {
                return $this->verified($this->publicUrl("{$hash}.{$existing}"));
            }
        }

        [$data, $extension] = $this->encode($original, IMAGETYPE_PNG === $info[2], $width, $height);
        if (null === $data) {
            return null;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->logger->warning('DialogHSM: não foi possível criar a pasta das imagens comprimidas', ['dir' => $dir]);

            return null;
        }

        $file = "{$dir}/{$hash}.{$extension}";
        $tmp  = $file.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (false === @file_put_contents($tmp, $data) || !@rename($tmp, $file)) {
            @unlink($tmp);
            $this->logger->warning('DialogHSM: não foi possível gravar a imagem comprimida', ['file' => $file]);

            return null;
        }
        @chmod($file, 0644);

        $copyUrl = $this->verified($this->publicUrl("{$hash}.{$extension}"));

        if (null !== $copyUrl) {
            $this->logger->info('DialogHSM: imagem do header acima do limite substituída por cópia reduzida', [
                'original'       => $url,
                'original_bytes' => strlen($original),
                'copy'           => $copyUrl,
                'copy_bytes'     => strlen($data),
            ]);
        }

        return $copyUrl;
    }

    /**
     * @return array{0: string|null, 1: string} [conteúdo, extensão]
     */
    private function encode(string $original, bool $isPng, int $width, int $height): array
    {
        $source = imagecreatefromstring($original);
        if (false === $source) {
            return [null, ''];
        }

        $scale     = min(1.0, self::MAX_SIDE / max($width, $height));
        $newWidth  = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $image = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        unset($source);

        $limit = MediaUrlChecker::MAX_BYTES['image'];

        if ($isPng) {
            $png = $this->capture(static fn () => imagepng($image, null, 9));
            if (null !== $png && strlen($png) <= $limit) {
                return [$png, 'png'];
            }
        }

        // JPEG não tem transparência: o fundo transparente vira branco, não preto.
        $flat = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, $newWidth, $newHeight);
        unset($image);

        $jpeg = $this->capture(static fn () => imagejpeg($flat, null, self::JPEG_QUALITY));

        return null !== $jpeg && strlen($jpeg) <= $limit ? [$jpeg, 'jpg'] : [null, ''];
    }

    /**
     * @param callable(): bool $write
     */
    private function capture(callable $write): ?string
    {
        ob_start();

        try {
            $ok = $write();
        } finally {
            $data = (string) ob_get_clean();
        }

        return $ok && '' !== $data ? $data : null;
    }

    private function publicUrl(string $file): string
    {
        $siteUrl = rtrim((string) $this->coreParameters->get('site_url'), '/');
        $relPath = trim($this->pathsHelper->getSystemPath('images', false), '/');

        return "{$siteUrl}/{$relPath}/".self::SUBDIR."/{$file}";
    }

    /**
     * A Meta vai baixar a cópia pelo link: confere que ele responde antes de usá-lo (site_url
     * errado ou pasta fora do docroot dariam o mesmo "Media upload error").
     */
    private function verified(string $copyUrl): ?string
    {
        if (null !== $this->checker->check('image', $copyUrl)) {
            $this->logger->warning('DialogHSM: o link da imagem comprimida não responde como esperado', ['copy' => $copyUrl]);

            return null;
        }

        return $copyUrl;
    }

    /**
     * A decodificação pelo GD usa ~5 bytes por pixel. Sem memória livre para isso (mais a folga),
     * a imagem não é comprimida: um worker com memory_limit baixo não cai por causa dela.
     */
    public static function fitsInMemory(int $width, int $height, string $memoryLimit, int $memoryUsed): bool
    {
        $limit = self::toBytes($memoryLimit);
        if ($limit <= 0) {
            return true;
        }

        return $width * $height * 5 + self::MEMORY_MARGIN_BYTES <= $limit - $memoryUsed;
    }

    private static function toBytes(string $value): int
    {
        $value = trim($value);
        if ('' === $value || '-1' === $value) {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g'     => $number * 1_073_741_824,
            'm'     => $number * 1_048_576,
            'k'     => $number * 1024,
            default => $number,
        };
    }
}
