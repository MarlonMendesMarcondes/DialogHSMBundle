<?php

declare(strict_types=1);

use MauticPlugin\DialogHSMBundle\Api\ProviderUrl;
use PHPUnit\Framework\TestCase;

class ProviderUrlTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedUrls(): iterable
    {
        yield 'marketing messages'   => ['https://waba-v2.360dialog.io/marketing_messages'];
        yield 'mensagens'            => ['https://waba-v2.360dialog.io/messages'];
        yield 'barra no fim'         => ['https://waba-v2.360dialog.io/messages/'];
        yield 'espaço em volta'      => [' https://waba-v2.360dialog.io/marketing_messages '];
    }

    /**
     * @dataProvider allowedUrls
     */
    public function testListedUrlsAreAllowed(string $url): void
    {
        $this->assertTrue(ProviderUrl::isAllowed($url));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'vazio'                    => [''];
        yield 'nulo'                     => [null];
        yield 'http'                     => ['http://waba-v2.360dialog.io/messages'];
        yield 'servidor qualquer'        => ['https://atacante.example.com/messages'];
        yield 'outro host da 360dialog'  => ['https://api.360dialog.com/v1/messages'];
        yield 'outro caminho'            => ['https://waba-v2.360dialog.io/v1/configs/webhook'];
        yield 'domínio parecido'         => ['https://waba-v2.360dialog.io.atacante.com/messages'];
        yield 'usuário na URL'           => ['https://waba-v2.360dialog.io@atacante.com/messages'];
        yield 'outra porta'              => ['https://waba-v2.360dialog.io:8443/messages'];
        yield 'Meta (ainda sem provider)' => ['https://graph.facebook.com/v21.0/123/messages'];
        yield 'query string'             => ['https://waba-v2.360dialog.io/messages?x=1'];
    }

    /**
     * @dataProvider refusedUrls
     */
    public function testOtherUrlsAreRefused(?string $url): void
    {
        $this->assertFalse(ProviderUrl::isAllowed($url));
    }
}
