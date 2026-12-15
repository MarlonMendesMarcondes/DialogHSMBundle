<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Api;

/**
 * Endereços da API para onde a chave pode ir: lista fixa no código. Quem edita o número ou a
 * configuração do plugin só escolhe entre eles, e não consegue apontar o envio (com a chave no
 * header) para outro servidor. Se o provedor mudar um endereço, a mudança vem em uma atualização
 * do plugin.
 */
final class ProviderUrl
{
    public const MARKETING_MESSAGES = 'https://waba-v2.360dialog.io/marketing_messages';
    public const MESSAGES           = 'https://waba-v2.360dialog.io/messages';

    /**
     * @return array<string, string> rótulo (chave de tradução) => endereço
     */
    public static function choices(): array
    {
        return [
            'dialoghsm.provider_url.marketing_messages' => self::MARKETING_MESSAGES,
            'dialoghsm.provider_url.messages'           => self::MESSAGES,
        ];
    }

    public static function isAllowed(?string $url): bool
    {
        return in_array(rtrim(trim((string) $url), '/'), self::choices(), true);
    }

    /**
     * Mesmo interruptor da proteção de SSRF: só o ambiente de desenvolvimento com API falsa o
     * desliga (DIALOGHSM_DISABLE_SSRF_CHECK=1). Nunca definir em produção.
     */
    public static function isEnforced(): bool
    {
        return '1' !== getenv('DIALOGHSM_DISABLE_SSRF_CHECK');
    }
}
