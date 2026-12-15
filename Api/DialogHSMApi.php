<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use MauticPlugin\DialogHSMBundle\Service\PartnerConfigProvider;
use MauticPlugin\DialogHSMBundle\Service\TemplateCategoryResolver;
use MauticPlugin\DialogHSMBundle\Service\TemplatePreflightValidator;
use Psr\Log\LoggerInterface;

class DialogHSMApi
{
    /**
     * Sem timeout o Guzzle espera para sempre: uma requisição pendurada prendia o worker até o
     * time-limit do cron, e o dialoghsm:consume matava (SIGKILL) todos os workers irmãos.
     */
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const REQUEST_TIMEOUT_SECONDS = 30;

    private const URL_OK          = 'ok';
    private const URL_BLOCKED     = 'blocked';
    private const URL_DNS_FAILURE = 'dns_failure';

    // A Meta aceita de 2 a 10 cards num carrossel.
    private const CAROUSEL_MIN_CARDS = 2;
    private const CAROUSEL_MAX_CARDS = 10;

    private const MARKETING_MESSAGES_PATH = 'marketing_messages';
    private const ERROR_MARKETING_ONLY    = 131055;
    private const CATEGORY_MARKETING      = 'MARKETING';

    /**
     * Chave do payloadData com o valor original (com token) de cada variável, gravada por quem
     * resolve os tokens. buildPayload não a lê; serve só para a mensagem da pré-validação dizer
     * qual token ficou vazio.
     */
    public const TOKENS_KEY = '_tokens';

    public const PREFLIGHT_ERROR_PREFIX = 'Pré-validação: ';

    /** @var callable(string): string */
    private $hostnameResolver;

    /**
     * URL de marketing + template já recusados com 131055. O serviço vive o processo inteiro do
     * worker, então só o primeiro envio de cada template paga a tentativa recusada.
     *
     * @var array<string, true>
     */
    private array $rejectedByMarketingEndpoint = [];

    /**
     * @param callable(string): string|null $hostnameResolver Injetável para testes (evita DNS real).
     *                                                         Padrão: gethostbyname().
     */
    public function __construct(
        private Client $httpClient,
        private LoggerInterface $logger,
        ?callable $hostnameResolver = null,
        private ?TemplateCategoryResolver $categoryResolver = null,
        private ?TemplatePreflightValidator $preflightValidator = null,
    ) {
        $this->hostnameResolver = $hostnameResolver ?? static fn (string $h): string => gethostbyname($h);
    }

    /**
     * Envia mensagem WhatsApp HSM via 360dialog API.
     *
     * @param array<string, string> $payloadData key-value pairs configurados na campanha
     *
     * invalid=true: a pré-validação (modo enforce) reprovou o envio e a API não foi chamada.
     *
     * @param bool $preflight false pula a pré-validação (ações de campanha legadas)
     *
     * @return array{success: bool, response: array|null, error: string|null, http_status: int|null, wamid: string|null, retryable: bool, invalid?: bool}
     */
    public function sendMessage(string $apiKey, string $baseUrl, string $mobile, array $payloadData, bool $preflight = true): array
    {
        $url = rtrim($baseUrl, '/');

        // Montado uma vez, antes de tudo: a pré-validação precisa do payload final, e o mesmo
        // payload serve às duas tentativas da rota de Marketing Messages. Dado inválido no
        // payload (ex.: data de limited_time_offer) é erro permanente — antes ficava dentro do
        // try da requisição e virava retry.
        try {
            $payload = $this->buildPayload($mobile, $payloadData);
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: payload inválido', ['error' => $e->getMessage()]);

            return [
                'success'     => false,
                'response'    => null,
                'error'       => 'Payload inválido: '.$e->getMessage(),
                'http_status' => null,
                'wamid'       => null,
                'retryable'   => false,
            ];
        }

        $checked = $preflight ? $this->preflight($apiKey, $url, $payload, $payloadData) : $payload;
        if (is_string($checked)) {
            return [
                'success'     => false,
                'response'    => null,
                'error'       => $checked,
                'http_status' => null,
                'wamid'       => null,
                'retryable'   => false,
                'invalid'     => true,
            ];
        }
        $payload = $checked;

        $fallbackUrl = $this->messagesUrlFor($url);

        if (null === $fallbackUrl) {
            return $this->send($apiKey, $url, $payload);
        }

        $templateName = (string) ($payloadData['content'] ?? '');
        $memoKey      = $url."\n".$templateName;

        if (isset($this->rejectedByMarketingEndpoint[$memoKey])) {
            return $this->send($apiKey, $fallbackUrl, $payload);
        }

        // O endpoint de Marketing Messages só aceita template de categoria MARKETING. Com a
        // categoria conhecida, utilidade e autenticação já saem pelo /messages; desconhecida,
        // tenta o MM e o tratamento do 131055 abaixo corrige a rota.
        $category = $this->categoryResolver?->getCategory($apiKey, $url, $templateName);

        if (null !== $category && self::CATEGORY_MARKETING !== $category) {
            return $this->send($apiKey, $fallbackUrl, $payload);
        }

        $result = $this->send($apiKey, $url, $payload);

        if (self::ERROR_MARKETING_ONLY !== ($result['response']['error']['code'] ?? null)) {
            return $result;
        }

        // 131055 vem de template que não é de marketing com a categoria desconhecida ou
        // desatualizada (a Meta reclassifica templates) e também de número sem os termos do MM
        // aceitos. Em todos os casos o /messages do mesmo host envia normalmente. A resposta vale
        // para o template: os próximos envios dele neste worker já vão direto para o /messages.
        $this->rejectedByMarketingEndpoint[$memoKey] = true;

        $this->logger->info('DialogHSM: template recusado pelo endpoint de Marketing Messages — reenviando por /messages', [
            'template' => $templateName,
            'error'    => $result['error'],
        ]);

        return $this->send($apiKey, $fallbackUrl, $payload);
    }

    /**
     * Pré-validação do template (TemplatePreflightValidator), conforme o modo da configuração:
     * off não valida; log valida e só registra o que reprovaria, enviando o payload original;
     * enforce envia o payload normalizado e barra o que reprovar.
     *
     * Um erro inesperado na validação libera o envio: ela existe para evitar falhas, nunca
     * para criar uma.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $payloadData
     *
     * @return array<string, mixed>|string payload a enviar, ou o motivo da reprovação (enforce)
     */
    private function preflight(string $apiKey, string $url, array $payload, array $payloadData): array|string
    {
        if (null === $this->preflightValidator) {
            return $payload;
        }

        try {
            $mode = $this->preflightValidator->getMode();

            if (PartnerConfigProvider::PREFLIGHT_OFF === $mode) {
                return $payload;
            }

            $check = $this->preflightValidator->validate($apiKey, $url, $payload['template'], [
                'body_labels' => '' !== (string) ($payloadData['vars'] ?? '') ? array_map('trim', explode(',', (string) $payloadData['vars'])) : [],
                'tokens'      => is_array($payloadData[self::TOKENS_KEY] ?? null) ? $payloadData[self::TOKENS_KEY] : [],
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('DialogHSM: erro na pré-validação do template — envio liberado', [
                'template' => $payload['template']['name'] ?? '',
                'error'    => $e->getMessage(),
            ]);

            return $payload;
        }

        if (PartnerConfigProvider::PREFLIGHT_ENFORCE !== $mode) {
            // A cópia reduzida da imagem é correção, não reprovação: vale também no modo log.
            if ([] !== $check->replacedMedia) {
                $payload['template'] = TemplatePreflightValidator::replaceMediaLinks($payload['template'], $check->replacedMedia);
            }

            if (!$check->valid) {
                $this->logger->warning('DialogHSM: pré-validação (modo log) reprovaria o envio — enviado mesmo assim', [
                    'template' => $payload['template']['name'] ?? '',
                    'language' => $payload['template']['language']['code'] ?? '',
                    'reason'   => $check->reason,
                ]);
            }

            return $payload;
        }

        if (!$check->valid) {
            return self::PREFLIGHT_ERROR_PREFIX.$check->reason;
        }

        $payload['template'] = $check->template;

        return $payload;
    }

    /**
     * URL de /messages equivalente a uma URL de /marketing_messages; null para qualquer outra.
     */
    private function messagesUrlFor(string $url): ?string
    {
        if (!str_ends_with($url, '/'.self::MARKETING_MESSAGES_PATH)) {
            return null;
        }

        return substr($url, 0, -strlen(self::MARKETING_MESSAGES_PATH)).'messages';
    }

    /**
     * @param array<string, mixed> $payload payload pronto (buildPayload + pré-validação)
     *
     * @return array{success: bool, response: array|null, error: string|null, http_status: int|null, wamid: string|null, retryable: bool}
     */
    private function send(string $apiKey, string $url, array $payload): array
    {

        // DIALOGHSM_DISABLE_SSRF_CHECK=1 desativa a validação SSRF.
        // Usar APENAS em desenvolvimento local com fake API.
        // Nunca definir em produção.
        $ssrfCheckEnabled = '1' !== getenv('DIALOGHSM_DISABLE_SSRF_CHECK');

        $parsedBase = parse_url($url);
        $baseHost   = $parsedBase['host'] ?? '';
        $basePort   = (int) ($parsedBase['port'] ?? 443);
        $resolvedIp = null;

        if ($ssrfCheckEnabled) {
            // Só os endereços da lista fixa (ProviderUrl): a chave vai no header, e um baseUrl antigo no banco
            // (anterior à validação do formulário) não pode levá-la para outro servidor.
            if (!ProviderUrl::isAllowed($url)) {
                $this->logger->error('DialogHSM: URL da API fora da lista de endereços permitidos', ['host' => $baseHost]);

                return [
                    'success'     => false,
                    'response'    => null,
                    'error'       => 'URL da API fora da lista de endereços permitidos.',
                    'http_status' => null,
                    'wamid'       => null,
                    'retryable'   => false,
                ];
            }

            // Valida o endpoint antes de fazer qualquer request (previne SSRF via baseUrl configurada).
            // resolveUrlSafely() resolve o hostname UMA vez; o IP é fixado via CURLOPT_RESOLVE abaixo
            // para que um DNS rebinding entre a validação e o request seja ineficaz.
            ['result' => $urlCheck, 'ip' => $resolvedIp] = $this->resolveUrlSafely($url);

            // DNS sem resposta é instabilidade, não configuração errada: vale retry. Antes caía no
            // mesmo caminho da URL bloqueada e a mensagem virava falha definitiva.
            if (self::URL_DNS_FAILURE === $urlCheck) {
                $this->logger->warning('DialogHSM: falha ao resolver o DNS da API', ['url' => $url]);

                return [
                    'success'     => false,
                    'response'    => null,
                    'error'       => sprintf('Falha ao resolver o DNS de %s.', $baseHost),
                    'http_status' => null,
                    'wamid'       => null,
                    'retryable'   => true,
                ];
            }

            if (self::URL_OK !== $urlCheck) {
                $this->logger->error('DialogHSM: URL da API rejeitada (SSRF/esquema inválido)', ['url' => $url]);

                return [
                    'success'     => false,
                    'response'    => null,
                    'error'       => 'URL da API inválida ou aponta para endereço interno.',
                    'http_status' => null,
                    'wamid'       => null,
                    'retryable'   => false,  // erro de configuração — retry não resolve
                ];
            }
        } else {
            $this->logger->warning('DialogHSM: verificação SSRF desabilitada (DIALOGHSM_DISABLE_SSRF_CHECK=1)', [
                'url' => $url,
            ]);
        }

        $this->logger->debug('DialogHSM: Enviando mensagem', [
            'url'      => $url,
            'template' => $payload['template']['name'] ?? '',
        ]);

        $isMeta  = str_contains($url, 'graph.facebook.com');
        $headers = $isMeta
            ? ['Authorization' => 'Bearer '.$apiKey, 'Content-Type' => 'application/json']
            : ['D360-API-KEY' => $apiKey, 'Content-Type' => 'application/json'];

        try {
            $requestOptions = [
                'headers'         => $headers,
                'json'            => $payload,
                'http_errors'     => false,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'timeout'         => self::REQUEST_TIMEOUT_SECONDS,
                // Redirecionamento levaria o pedido (com o header D360-API-KEY, que o Guzzle não
                // remove ao trocar de host) para um destino que não passou pela validação SSRF.
                'allow_redirects' => false,
            ];

            // Fixa o IP já resolvido e validado: mesmo que o DNS seja alterado entre a validação
            // acima e a abertura do socket (DNS rebinding), o curl usará este IP e não vai
            // re-resolver. Só disponível quando a validação SSRF está ativa.
            if (null !== $resolvedIp) {
                $requestOptions['curl'] = [
                    \CURLOPT_RESOLVE => ["{$baseHost}:{$basePort}:{$resolvedIp}"],
                ];
                // Com HTTP(S)_PROXY no ambiente quem resolve o DNS é o proxy e o IP fixado acima
                // deixa de valer.
                $requestOptions['proxy'] = '';
            }

            $response = $this->httpClient->request('POST', $url, $requestOptions);

            $statusCode   = $response->getStatusCode();
            $responseBody = json_decode($response->getBody()->getContents(), true);


            if ($statusCode >= 200 && $statusCode < 300) {
                $wamid = $responseBody['messages'][0]['id'] ?? null;

                $this->logger->info('DialogHSM: Mensagem enviada com sucesso', [
                    'http_status' => $statusCode,
                    'template'    => $payload['template']['name'] ?? '',
                    'wamid'       => $wamid,
                ]);

                return [
                    'success'     => true,
                    'response'    => $responseBody,
                    'error'       => null,
                    'http_status' => $statusCode,
                    'wamid'       => $wamid,
                    'retryable'   => false,
                ];
            }

            $firstError  = is_array($responseBody['errors'] ?? null) ? ($responseBody['errors'][0] ?? null) : null;
            $errorDetail = $responseBody['error']['message']
                ?? ($firstError['details'] ?? null)
                ?? $responseBody['message']
                ?? json_encode($responseBody);

            // 429 (rate limit) e 5xx (falha do servidor) são transitórios — vale retry.
            // 4xx (exceto 429) são erros de validação/autenticação — retry não resolve.
            $retryable = ($statusCode === 429 || $statusCode >= 500);

            $this->logger->error('DialogHSM: API retornou erro', [
                'http_status' => $statusCode,
                'retryable'   => $retryable,
                'error'       => $errorDetail,
            ]);

            return [
                'success'     => false,
                'response'    => $responseBody,
                'error'       => "HTTP {$statusCode}: {$errorDetail}",
                'http_status' => $statusCode,
                'wamid'       => null,
                'retryable'   => $retryable,
            ];
        } catch (RequestException $e) {
            $statusCode   = null;
            $responseBody = null;

            if ($e->hasResponse()) {
                $statusCode   = $e->getResponse()->getStatusCode();
                $responseBody = json_decode($e->getResponse()->getBody()->getContents(), true);
            }

            // Sem resposta = erro de rede (timeout, DNS) = transitório.
            // Com resposta: aplica mesma classificação do bloco HTTP acima.
            $retryable = ($statusCode === null || $statusCode === 429 || $statusCode >= 500);

            $this->logger->error('DialogHSM: Erro ao enviar mensagem', [
                'http_status' => $statusCode,
                'retryable'   => $retryable,
                'error'       => $e->getMessage(),
            ]);

            return [
                'success'     => false,
                'response'    => $responseBody,
                'error'       => $e->getMessage(),
                'http_status' => $statusCode,
                'wamid'       => null,
                'retryable'   => $retryable,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('DialogHSM: Erro inesperado', [
                'error' => $e->getMessage(),
            ]);

            return [
                'success'     => false,
                'response'    => null,
                'error'       => $e->getMessage(),
                'http_status' => null,
                'wamid'       => null,
                'retryable'   => true,  // causa desconhecida — tenta novamente por segurança
            ];
        }
    }
    /**
     * Monta o payload no formato esperado pela 360dialog.
     */
    private function buildPayload(string $mobile, array $data): array
    {
        $variables   = $data['vars'] ?? '';
        $urlArquivo  = $data['url_arquivo'] ?? '';
        $buttons     = $data['buttons'] ?? '';
        $buttonsVars = $data['buttons_vars'] ?? '';
        // Só uma lista vale: as ações de campanha montam o payload com pares rótulo => texto, e um rótulo "cards"
        // (texto) nunca foi lido; continua ignorado.
        $cards       = is_array($data['cards'] ?? null) ? $data['cards'] : [];

        // Template de carrossel não tem header próprio: os dois juntos seria um payload que a Meta recusa.
        if ([] !== $cards && '' !== $urlArquivo) {
            throw new \InvalidArgumentException('cards e url_arquivo não podem ser usados juntos.');
        }

        // Montar components
        $components = [];

        // Header component (se tem url_arquivo)
        if ('' !== $urlArquivo) {
            $headerParams = $this->buildHeaderParameter($urlArquivo);
            if (null !== $headerParams) {
                $components[] = [
                    'type'       => 'header',
                    'parameters' => [$headerParams],
                ];
            }
        }

        // Body component (se tem vars)
        if ('' !== $variables) {
            $bodyParameters = [];
            $varItems = array_map('trim', explode(',', $variables));

            foreach ($varItems as $varName) {
                $bodyParameters[] = [
                    'type' => 'text',
                    'text' => $data[$varName] ?? '',
                ];
            }

            $components[] = [
                'type'       => 'body',
                'parameters' => $bodyParameters,
            ];
        }

        // Carousel component (se tem cards): vem depois do body, que fica fora do carrossel.
        if ([] !== $cards) {
            $components[] = $this->buildCarouselComponent($cards);
        }

        // Limited time offer component (se tem limited_time_offer)
        $limitedTimeOffer = $data['limited_time_offer'] ?? '';
        if ('' !== $limitedTimeOffer) {
            $expirationMs = (new \DateTime($limitedTimeOffer))->getTimestamp() * 1000;
            $components[] = [
                'type'       => 'limited_time_offer',
                'parameters' => [
                    [
                        'type'               => 'limited_time_offer',
                        'limited_time_offer' => [
                            'expiration_time_ms' => $expirationMs,
                        ],
                    ],
                ],
            ];
        }

        // Button components (se tem buttons)
        if ('' !== $buttons) {
            $buttonNodes = array_map('trim', explode(',', $buttons));
            $buttonVars  = '' !== $buttonsVars ? array_map('trim', explode(',', $buttonsVars)) : [];

            foreach ($buttonNodes as $idx => $buttonType) {
                // Posição vazia ("," antes do tipo) = botão sem variável naquele índice. O índice
                // enviado é a posição do botão no template, então os seguintes não podem andar.
                if ('' === $buttonType) {
                    continue;
                }

                $components[] = [
                    'type'       => 'button',
                    'sub_type'   => $buttonType,
                    'index'      => $idx,
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => $buttonVars[$idx] ?? '',
                        ],
                    ],
                ];
            }
        }

        // Formatar telefone: preserva código de país existente.
        // Se começar com '+': remove o '+', limpa dígitos e recoloca '+'.
        // Se não começar com '+' mas tiver >= 12 dígitos começando com '55':
        //   assume que já possui DDI Brasil → apenas adiciona '+'.
        // Caso contrário: assume número local brasileiro → prefixa com '+55'.
        $cleanmobile   = preg_replace('/\D/', '', $mobile);
        $startWithPlus = str_starts_with(trim($mobile), '+');

        if ($startWithPlus || (strlen($cleanmobile) >= 12 && str_starts_with($cleanmobile, '55'))) {
            $formattedmobile = '+'.$cleanmobile;
        } else {
            $formattedmobile = '+55'.$cleanmobile;
        }

        // Montar payload apenas com os campos esperados pela API 360dialog.
        // Campos de controle interno do plugin (vars, buttons, url_arquivo, etc.)
        // não devem ser enviados à API.
        return [
            'recipient_type'    => 'individual',
            'messaging_product' => 'whatsapp',
            'type'              => 'template',
            'to'                => $formattedmobile,
            'template'          => [
                'name'       => $data['content'] ?? '',
                'language'   => ['code' => $data['language'] ?? 'pt_BR'],
                'components' => $components,
            ],
        ];
    }

    /**
     * Monta o componente carousel a partir de cards de imagem: [{card_index?, header_image_link}, ...].
     * A Meta exige de 2 a 10 cards, e o envio tem de ter o mesmo número de cards do template aprovado (isso só a Meta sabe).
     *
     * @param array<mixed> $cards
     *
     * @return array{type: string, cards: list<array<string, mixed>>}
     *
     * @throws \InvalidArgumentException dado inválido é erro permanente: retry não resolve
     */
    private function buildCarouselComponent(array $cards): array
    {
        if (count($cards) < self::CAROUSEL_MIN_CARDS || count($cards) > self::CAROUSEL_MAX_CARDS) {
            throw new \InvalidArgumentException(sprintf(
                'o carrossel exige de %d a %d cards.',
                self::CAROUSEL_MIN_CARDS,
                self::CAROUSEL_MAX_CARDS
            ));
        }

        $built = [];
        foreach (array_values($cards) as $position => $card) {
            $built[] = $this->buildCarouselCard($position, is_array($card) ? $card : []);
        }

        return ['type' => 'carousel', 'cards' => $built];
    }

    /**
     * Um card: o header de imagem.
     * O link só precisa ser https (sem exigir extensão): uma CDN pode servir a imagem sem ela, e o que o formulário
     * de templates aceita tem de chegar à API.
     *
     * @param array<string, mixed> $card
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private function buildCarouselCard(int $position, array $card): array
    {
        // card_index segue a posição, de 0 em diante e sem pular: a Meta lê o índice como a ordem dos cards.
        $index = $card['card_index'] ?? $position;
        if (filter_var($index, FILTER_VALIDATE_INT) !== $position) {
            throw new \InvalidArgumentException(sprintf(
                'card_index inválido na posição %d: esperado %d, recebido %s. Os índices começam em 0 e seguem em ordem.',
                $position,
                $position,
                is_scalar($index) ? (string) $index : gettype($index)
            ));
        }

        $link   = trim((string) ($card['header_image_link'] ?? ''));
        $parsed = parse_url($link);
        if ('https' !== strtolower($parsed['scheme'] ?? '') || empty($parsed['host'])) {
            throw new \InvalidArgumentException(sprintf('o card %d precisa de um link de imagem https.', $position));
        }

        return [
            'card_index' => $position,
            'components' => [[
                'type'       => 'header',
                'parameters' => [['type' => 'image', 'image' => ['link' => $link]]],
            ]],
        ];
    }

    /**
     * Monta o parâmetro de header baseado na extensão do arquivo.
     * Retorna null se a URL não usar HTTPS ou não tiver extensão reconhecida.
     *
     * Não fazemos validação SSRF aqui: a URL vai no payload JSON e quem
     * a busca é a 360dialog, não este servidor. Validar DNS a partir do
     * servidor de produção causaria rejeição indevida quando o hostname
     * resolve para loopback localmente (ex: próprio domínio do servidor).
     */
    private function buildHeaderParameter(string $url): ?array
    {
        $parsed = parse_url($url);

        if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) {
            return null;
        }

        if ('https' !== strtolower($parsed['scheme'])) {
            $this->logger->warning('DialogHSM: URL de mídia ignorada (não é HTTPS)', ['url' => $url]);

            return null;
        }

        $lowerUrl = strtolower($url);

        if (preg_match('/\.(jpg|jpeg|png)(\?.*)?$/', $lowerUrl)) {
            return [
                'type'  => 'image',
                'image' => ['link' => $url],
            ];
        }

        if (preg_match('/\.mp4(\?.*)?$/', $lowerUrl)) {
            return [
                'type'  => 'video',
                'video' => ['link' => $url],
            ];
        }

        if (preg_match('/\.pdf(\?.*)?$/', $lowerUrl)) {
            return [
                'type'     => 'document',
                'document' => ['link' => $url],
            ];
        }

        return null;
    }

    /**
     * Resolve o hostname da URL, valida que o IP resultante é público e retorna o IP.
     * result = URL_BLOCKED se a URL for inválida, não usar HTTPS ou o IP for privado/reservado;
     * URL_DNS_FAILURE se o hostname não resolver (instabilidade de DNS, retryable).
     *
     * O retorno do IP (em vez de bool) permite ao chamador fixar o IP na requisição via
     * CURLOPT_RESOLVE, eliminando a janela de DNS rebinding (TOCTOU).
     *
     * @return array{result: string, ip: string|null}
     */
    private function resolveUrlSafely(string $url): array
    {
        $parsed = parse_url($url);

        $blocked = ['result' => self::URL_BLOCKED, 'ip' => null];

        if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) {
            return $blocked;
        }

        if ('https' !== strtolower($parsed['scheme'])) {
            return $blocked;
        }

        $host = strtolower($parsed['host']);

        // Rejeita localhost e variações antes de tentar resolver
        if (in_array($host, ['localhost', 'localhost.localdomain'], true)) {
            return $blocked;
        }

        // Se já é um IP literal, valida diretamente sem resolução DNS
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ip = $host;
        } else {
            $ip = ($this->hostnameResolver)($host);
            // gethostbyname() retorna o host original se a resolução falhar
            if ($ip === $host || !filter_var($ip, FILTER_VALIDATE_IP)) {
                return ['result' => self::URL_DNS_FAILURE, 'ip' => null];
            }
        }

        // Rejeita IPs privados, loopback e link-local
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
            return $blocked;
        }

        return ['result' => self::URL_OK, 'ip' => $ip];
    }

}
