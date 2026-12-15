<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Registra na 360dialog a URL do webhook com o token secreto do número.
 *
 * O token só é gravado depois que a 360dialog aceitou a URL nova: se o registro falhar, o número
 * continua na URL antiga (sem token) e nada se perde. Registrar de novo reaproveita o token.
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
     * @param string|null $fallbackBase esquema+host (ex.: https://mkt.cliente.com.br) usado quando a
     *                                  360dialog ainda não tem destino "mautic" deste número; o host do
     *                                  destino existente tem preferência, porque é o que a 360dialog já
     *                                  alcança (o site_url de algumas instâncias aponta para outro domínio)
     * @param bool        $dryRun       só calcula a URL, sem chamar a 360dialog nem gravar o token
     *
     * @return array{success: bool, action: string, message: string, url: string, other_destinations: list<array{name: string, url: string}>}
     */
    public function register(WhatsAppNumber $number, ?string $fallbackBase, bool $dryRun = false): array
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
        $base ??= null !== $fallbackBase ? rtrim($fallbackBase, '/') : null;
        if (null === $base || '' === $base) {
            return $this->result(false, 'base_url', 'Sem destino "mautic" na 360dialog e sem endereço da instância para montar a URL.', '', $others);
        }

        $token = $number->getWebhookToken() ?? self::newToken();
        $url   = $base.$this->urlGenerator->generate(
            'mautic_dialoghsm_webhook_token',
            ['phoneNumber' => $number->getPhoneNumber(), 'token' => $token],
            UrlGeneratorInterface::ABSOLUTE_PATH
        );

        if ($dryRun) {
            return $this->result(true, 'dry_run', 'OK', self::mask($url), $others);
        }

        $result = $this->multiWebhookService->register($apiKey, $url);
        if ($result['success'] && $number->getWebhookToken() !== $token) {
            $number->setWebhookToken($token);
            $this->em->persist($number);
            $this->em->flush();
        }

        return $this->result($result['success'], $result['action'], $result['message'], self::mask($url), $others);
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
