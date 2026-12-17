<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Registra na 360dialog a URL do webhook com o token secreto do número.
 *
 * O token só é gravado depois que a 360dialog aceitou a URL nova: se o registro falhar, o número
 * continua na URL antiga (sem token) e nada se perde. Registrar de novo reaproveita o token.
 *
 * Quando o endereço da instância muda (site_url ou domínio de acesso novo), o registro troca o host da URL,
 * mas só depois de confirmar que o endereço novo chega nesta instância: um POST vazio na URL com o token do
 * número precisa responder 200. Sem essa confirmação (domínio que leva a outra instância, DNS ainda não
 * propagado, número sem token) o host do destino atual fica.
 */
class WebhookRegistrar
{
    public const WEBHOOK_PATH = '/dialoghsm/webhook/';

    public function __construct(
        private readonly MultiWebhookService $multiWebhookService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @param string|null $instanceBase esquema+host atual da instância (ex.: https://mkt.cliente.com.br): o
     *                                  domínio da tela, no botão, ou o site_url, no comando. Usado quando a
     *                                  360dialog ainda não tem destino "mautic" deste número, ou no lugar do
     *                                  host desse destino quando o POST de teste confirma que chega aqui
     * @param bool        $dryRun       só calcula a URL, sem chamar a 360dialog para registrar nem gravar o token
     *
     * @return array{success: bool, action: string, message: string, url: string, other_destinations: list<array{name: string, url: string}>}
     */
    public function register(WhatsAppNumber $number, ?string $instanceBase, bool $dryRun = false): array
    {
        // Número despublicado pode ter o mesmo telefone de um número ativo de outra instância (número que mudou
        // de instância): registrar daqui trocaria o token da URL que a outra instância recebe e ela recusaria os status.
        if (!$number->getIsPublished()) {
            return $this->result(false, 'unpublished', 'Número despublicado: publique o número antes de registrar o webhook.', '', []);
        }

        $apiKey = $number->getApiKey() ?? '';
        $state  = $this->multiWebhookService->check($apiKey);
        if (isset($state['error'])) {
            return $this->result(false, 'check', (string) $state['error'], '', []);
        }

        $base   = null;
        $others = [];
        foreach ($state['destinations'] ?? [] as $dest) {
            $url  = (string) ($dest['url'] ?? '');
            $name = (string) ($dest['name'] ?? '');
            if (MultiWebhookService::DEST_NAME === $name) {
                $base = $this->baseOf($url);
            } elseif (str_contains($url, self::WEBHOOK_PATH)) {
                // Outro destino apontando para o webhook do plugin (cadastrado à mão): depois do prazo de
                // transição ele passa a receber 404. Quem opera precisa apagá-lo na 360dialog.
                $others[] = ['name' => $name, 'url' => self::mask($url)];
            }
        }
        // Só esquema+host: o site_url de algumas instâncias vem com caminho (ex.: /index.php).
        $instanceBase = null !== $instanceBase ? ($this->baseOf($instanceBase) ?? '') : '';
        $token        = $number->getWebhookToken() ?? self::newToken();
        $note         = '';

        if (null === $base) {
            $base = '' !== $instanceBase ? $instanceBase : null;
        } elseif ('' !== $instanceBase && 0 !== strcasecmp($base, $instanceBase)) {
            // Só um token já gravado prova que o endereço novo é desta instância: ela responde 200 a ele.
            if (null !== $number->getWebhookToken() && $this->reachesThisInstance($this->webhookUrl($instanceBase, $number, $token))) {
                $note = sprintf('Endereço trocado: %s → %s', $base, $instanceBase);
                $base = $instanceBase;
            } else {
                $note = sprintf('%s não respondeu por esta instância; mantido %s', $instanceBase, $base);
            }
        }

        if (null === $base || '' === $base) {
            return $this->result(false, 'base_url', 'Sem destino "mautic" na 360dialog e sem endereço da instância para montar a URL.', '', $others);
        }

        $url = $this->webhookUrl($base, $number, $token);

        if ($dryRun) {
            return $this->result(true, 'dry_run', '' !== $note ? $note : 'OK', self::mask($url), $others);
        }

        $result = $this->multiWebhookService->register($apiKey, $url);
        if ($result['success'] && $number->getWebhookToken() !== $token) {
            $number->setWebhookToken($token);
            $this->em->persist($number);
            $this->em->flush();
        }

        $message = $result['success'] && '' !== $note ? $note : $result['message'];

        return $this->result($result['success'], $result['action'], $message, self::mask($url), $others);
    }

    /**
     * POST de webhook vazio (não altera nada): 200 só se a instância que atende o endereço tem este número com
     * este token. Outra instância, ou o token errado, dá 404; DNS/TLS/timeout viram exceção.
     */
    protected function reachesThisInstance(string $url): bool
    {
        try {
            $response = (new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false]))
                ->post($url, ['json' => ['entry' => []]]);

            return 200 === $response->getStatusCode();
        } catch (GuzzleException) {
            return false;
        }
    }

    private function webhookUrl(string $base, WhatsAppNumber $number, string $token): string
    {
        return $base.$this->urlGenerator->generate(
            'mautic_dialoghsm_webhook_token',
            ['phoneNumber' => $number->getPhoneNumber(), 'token' => $token],
            UrlGeneratorInterface::ABSOLUTE_PATH
        );
    }

    /**
     * Esconde o token em URLs mostradas na tela ou no terminal.
     */
    public static function mask(string $url): string
    {
        return (string) preg_replace('#('.preg_quote(self::WEBHOOK_PATH, '#').'[^/]+/)[A-Za-z0-9]{32,64}#', '$1••••', $url);
    }

    public static function newToken(): string
    {
        return WhatsAppNumber::newWebhookToken();
    }

    private function baseOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * @param list<array{name: string, url: string}> $others
     *
     * @return array{success: bool, action: string, message: string, url: string, other_destinations: list<array{name: string, url: string}>}
     */
    private function result(bool $success, string $action, string $message, string $url, array $others): array
    {
        return ['success' => $success, 'action' => $action, 'message' => $message, 'url' => $url, 'other_destinations' => $others];
    }
}
