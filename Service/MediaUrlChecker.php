<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Confere a mídia do header antes do envio. A API aceita a mensagem com qualquer link (HTTP 200)
 * e só depois a Meta baixa o arquivo: se ele passar do limite, não existir ou não for do tipo
 * certo, o status volta pelo webhook como failed #131053 "Media upload error", com a ação da
 * campanha já dada como executada. Visto em produção com PNGs de 5,4 a 7,2 MB.
 *
 * Uma requisição HEAD por URL (GET de 1 byte se o servidor recusar HEAD, caso das URLs
 * pré-assinadas do S3), com o resultado guardado no processo do worker.
 *
 * Regra de ouro, a mesma do TemplatePreflightValidator: sem dado, o envio segue. Timeout, erro
 * de rede, 5xx, 429, redirecionamento demais, tipo genérico (application/octet-stream) ou tamanho
 * ausente nunca reprovam. Só reprova o que a Meta recusaria com certeza.
 *
 * SSRF: o link pode vir de campo de contato (formulário público). Endereço privado, loopback ou
 * reservado não é consultado (o envio segue, quem baixa é a Meta), o IP resolvido é fixado na
 * conexão e os redirecionamentos são seguidos à mão, validando cada destino.
 */
class MediaUrlChecker
{
    private const MIB = 1_048_576;

    /**
     * Limites de mídia do WhatsApp Cloud API. A Meta escreve "5 MB" sem dizer se é 10^6 ou 2^20:
     * usamos 2^20 para nunca barrar um arquivo que ela aceitaria.
     */
    public const MAX_BYTES = [
        'image'    => 5 * self::MIB,
        'video'    => 16 * self::MIB,
        'document' => 100 * self::MIB,
    ];

    // O plugin só monta header de .jpg/.jpeg/.png, .mp4 e .pdf (DialogHSMApi::buildHeaderParameter).
    private const ACCEPTED_TYPES = [
        'image'    => ['image/jpeg', 'image/jpg', 'image/png'],
        'video'    => ['video/mp4', 'video/3gpp'],
        'document' => ['application/pdf'],
    ];

    // Tipos que não dizem nada sobre o conteúdo: não reprovam.
    private const GENERIC_TYPES = ['application/octet-stream', 'binary/octet-stream', 'application/download', 'application/force-download'];

    // Status que a Meta também receberia ao baixar o arquivo: falha certa.
    private const DEFINITIVE_STATUSES = [401, 403, 404, 410];

    private const TYPE_LABELS = ['image' => 'imagem', 'video' => 'vídeo', 'document' => 'documento'];

    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const REQUEST_TIMEOUT_SECONDS = 5;
    private const MAX_REDIRECTS           = 3;

    // O arquivo pode ser trocado no servidor (foi como o caso de produção se resolveu).
    private const RESULT_CACHE_SECONDS  = 600;
    private const UNKNOWN_CACHE_SECONDS = 60;
    private const CACHE_MAX_ENTRIES     = 500;

    /** @var callable(string): string */
    private $hostnameResolver;

    /** @var callable(): int */
    private $clock;

    // Download da imagem para compressão (HeaderImageCompressor): arquivo inteiro, não 1 byte.
    private const DOWNLOAD_TIMEOUT_SECONDS = 30;

    /** @var array<string, array{reason: string|null, oversized: bool, expiresAt: int}> */
    private array $cache = [];

    /**
     * @param callable(string): string|null $hostnameResolver injetável para testes; padrão gethostbyname()
     * @param callable(): int|null          $clock            injetável para testes; padrão time()
     */
    public function __construct(
        private Client $httpClient,
        private LoggerInterface $logger,
        ?callable $hostnameResolver = null,
        ?callable $clock = null,
    ) {
        $this->hostnameResolver = $hostnameResolver ?? static fn (string $h): string => gethostbyname($h);
        $this->clock            = $clock ?? static fn (): int => time();
    }

    /**
     * @param string $type tipo do parâmetro de header: image, video ou document
     *
     * @return string|null motivo da reprovação; null = ok ou não deu para saber
     */
    public function check(string $type, string $url): ?string
    {
        if (!isset(self::MAX_BYTES[$type]) || '' === $url) {
            return null;
        }

        $key = $type."\n".$url;
        $now = ($this->clock)();

        if (isset($this->cache[$key]) && $this->cache[$key]['expiresAt'] > $now) {
            return $this->cache[$key]['reason'];
        }

        [$reason, $known, $oversized] = $this->probe($type, $url);

        if (count($this->cache) >= self::CACHE_MAX_ENTRIES) {
            $this->cache = array_slice($this->cache, (int) (self::CACHE_MAX_ENTRIES / 2), null, true);
        }

        unset($this->cache[$key]);
        $this->cache[$key] = [
            'reason'    => $reason,
            'oversized' => $oversized,
            'expiresAt' => $now + ($known ? self::RESULT_CACHE_SECONDS : self::UNKNOWN_CACHE_SECONDS),
        ];

        return $reason;
    }

    /**
     * A imagem foi reprovada só por passar do limite de tamanho (tipo aceito, link respondendo):
     * o único caso que a compressão resolve.
     */
    public function isOversizedImage(string $url): bool
    {
        $this->check('image', $url);

        return $this->cache["image\n".$url]['oversized'] ?? false;
    }

    /**
     * Baixa o arquivo inteiro, com as mesmas proteções de SSRF da consulta.
     *
     * @return string|null conteúdo; null se não der para baixar ou se passar de $maxBytes
     */
    public function download(string $url, int $maxBytes): ?string
    {
        try {
            $response = $this->fetch($url, 'GET', false);
        } catch (\Throwable $e) {
            $this->logger->info('DialogHSM: falha ao baixar a imagem do header', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        if (null === $response || 200 !== $response->getStatusCode()) {
            return null;
        }

        $body    = $response->getBody();
        $content = '';

        while (!$body->eof()) {
            $content .= $body->read(1_048_576);

            if (strlen($content) > $maxBytes) {
                $body->close();

                return null;
            }
        }

        return $content;
    }

    /**
     * @return array{0: string|null, 1: bool, 2: bool} [motivo, a resposta foi conclusiva, reprovada só pelo tamanho]
     */
    private function probe(string $type, string $url): array
    {
        try {
            $response = $this->fetch($url, 'HEAD');

            // HEAD recusado (405/501, ou 403 de URL pré-assinada só para GET): tenta 1 byte por GET.
            if (null !== $response && $response->getStatusCode() >= 400) {
                $response = $this->fetch($url, 'GET') ?? $response;
            }
        } catch (\Throwable $e) {
            $this->logger->info('DialogHSM: não foi possível consultar a mídia do header — envio segue', [
                'url'   => $url,
                'error' => $e->getMessage(),
            ]);

            return [null, false, false];
        }

        if (null === $response) {
            return [null, false, false];
        }

        $status = $response->getStatusCode();

        if (in_array($status, self::DEFINITIVE_STATUSES, true)) {
            return [sprintf('a URL do arquivo de %s do header responde HTTP %d (%s)', $this->label($type), $status, $url), true, false];
        }

        if ($status < 200 || $status >= 300) {
            return [null, false, false];
        }

        $reason = $this->checkContentType($type, $response, $url);
        if (null !== $reason) {
            return [$reason, true, false];
        }

        $reason = $this->checkSize($type, $response);

        return [$reason, true, null !== $reason];
    }

    /**
     * Segue até MAX_REDIRECTS redirecionamentos, validando cada destino contra SSRF.
     *
     * @param bool $firstByteOnly GET de 1 byte (Range) em vez do arquivo inteiro
     *
     * @return ResponseInterface|null null = endereço não consultável (privado, sem DNS, redirecionamento demais)
     */
    private function fetch(string $url, string $method, bool $firstByteOnly = true): ?ResponseInterface
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            $target = $this->resolvePublic($url);
            if (null === $target) {
                return null;
            }

            $options = [
                'http_errors'     => false,
                'allow_redirects' => false,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'timeout'         => self::REQUEST_TIMEOUT_SECONDS,
                'curl'            => [\CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $target['host'], $target['port'], $target['ip'])]],
                // Com HTTP(S)_PROXY no ambiente quem resolve o DNS é o proxy e o IP fixado acima
                // deixa de valer.
                'proxy'           => '',
            ];

            if ('GET' === $method) {
                // stream: o corpo só é lido por quem pede; com Range o servidor manda só 1 byte.
                $options['stream'] = true;

                if ($firstByteOnly) {
                    $options['headers'] = ['Range' => 'bytes=0-0'];
                } else {
                    $options['timeout'] = self::DOWNLOAD_TIMEOUT_SECONDS;
                }
            }

            $response = $this->httpClient->request($method, $url, $options);
            $status   = $response->getStatusCode();

            if ($status < 300 || $status >= 400 || !$response->hasHeader('Location')) {
                return $response;
            }

            $url = $this->absoluteUrl($url, $response->getHeaderLine('Location'));
        }

        return null;
    }

    /**
     * @return array{host: string, port: int, ip: string}|null
     */
    private function resolvePublic(string $url): ?array
    {
        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host   = strtolower((string) ($parsed['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || '' === $host) {
            return null;
        }

        $host = trim($host, '[]');
        $ip   = filter_var($host, FILTER_VALIDATE_IP) ? $host : ($this->hostnameResolver)($host);

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
            return null;
        }

        return [
            'host' => $host,
            'port' => (int) ($parsed['port'] ?? ('https' === $scheme ? 443 : 80)),
            'ip'   => $ip,
        ];
    }

    private function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parsed = parse_url($base);
        $origin = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');

        if (str_starts_with($location, '//')) {
            return $parsed['scheme'].':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $dir = rtrim(dirname($parsed['path'] ?? '/'), '/');

        return $origin.$dir.'/'.$location;
    }

    private function checkContentType(string $type, ResponseInterface $response, string $url): ?string
    {
        $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));

        if ('' === $contentType || in_array($contentType, self::GENERIC_TYPES, true) || in_array($contentType, self::ACCEPTED_TYPES[$type], true)) {
            return null;
        }

        if ('text/html' === $contentType) {
            return sprintf('a URL do arquivo de %s do header devolve uma página (text/html), não o arquivo (%s)', $this->label($type), $url);
        }

        return sprintf(
            'o arquivo de %s do header é %s; o WhatsApp aceita %s',
            $this->label($type),
            $contentType,
            implode(', ', self::ACCEPTED_TYPES[$type])
        );
    }

    private function checkSize(string $type, ResponseInterface $response): ?string
    {
        $size = $this->size($response);
        $max  = self::MAX_BYTES[$type];

        if (null === $size || $size <= $max) {
            return null;
        }

        return sprintf(
            'o arquivo de %s do header tem %s MB; o limite do WhatsApp para %s é %d MB',
            $this->label($type),
            number_format($size / self::MIB, 2, ',', '.'),
            $this->label($type),
            intdiv($max, self::MIB)
        );
    }

    /**
     * Tamanho total do arquivo: do Content-Range ("bytes 0-0/5394450") numa resposta parcial,
     * senão do Content-Length.
     */
    private function size(ResponseInterface $response): ?int
    {
        if (206 === $response->getStatusCode()) {
            return preg_match('#/(\d+)\s*$#', $response->getHeaderLine('Content-Range'), $m) ? (int) $m[1] : null;
        }

        $length = $response->getHeaderLine('Content-Length');

        return ctype_digit($length) ? (int) $length : null;
    }

    private function label(string $type): string
    {
        return self::TYPE_LABELS[$type] ?? $type;
    }
}
