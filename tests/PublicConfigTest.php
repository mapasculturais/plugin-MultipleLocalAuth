<?php

namespace MultipleLocalAuth\Tests;

use MultipleLocalAuth\PublicConfig;
use PHPUnit\Framework\TestCase;

/**
 * A configuração enviada ao navegador não pode conter segredos.
 * Rodar a partir deste plugin:
 *   composer install
 *   vendor/bin/phpunit
 */
class PublicConfigTest extends TestCase
{
    private function config(): array
    {
        return [
            'salt' => 'SAL-456',
            'google-recaptcha-secret' => 'SECRETO-RECAPTCHA-123',
            'google-recaptcha-sitekey' => 'CHAVE-PUBLICA',
            'enableLoginByCPF' => true,
            'strategies' => [
                'Google' => ['visible' => 'id', 'client_id' => 'x', 'client_secret' => 'SECRETO-GOOGLE-789'],
                'govbr' => ['visible' => false, 'client_secret' => 'SECRETO-GOVBR-012', 'code_verifier' => 'v'],
                'Facebook' => ['visible' => false, 'app_secret' => 'SECRETO-FB-345'],
                'LinkedIn' => ['visible' => false, 'secret_key' => 'CHAVE-LINKEDIN-678'],
                'decidim' => ['visible' => true, 'button_text' => 'Entrar com Decidim', 'client_secret' => 'outro'],
            ],
        ];
    }

    public function testNoSecretReachesTheBrowser(): void
    {
        $json = json_encode(PublicConfig::filter($this->config()));

        foreach (['SAL-456', 'SECRETO-RECAPTCHA-123', 'SECRETO-GOOGLE-789', 'SECRETO-GOVBR-012', 'SECRETO-FB-345', 'CHAVE-LINKEDIN-678', 'outro'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function testSecretKeysAreRemoved(): void
    {
        $public = PublicConfig::filter($this->config());

        $this->assertArrayNotHasKey('salt', $public);
        $this->assertArrayNotHasKey('google-recaptcha-secret', $public);
    }

    public function testWhatTheFrontendUsesIsKept(): void
    {
        $public = PublicConfig::filter($this->config());

        $this->assertSame('CHAVE-PUBLICA', $public['google-recaptcha-sitekey']);
        $this->assertTrue($public['enableLoginByCPF']);
        $this->assertSame('id', $public['strategies']['Google']['visible']);
        $this->assertSame('Entrar com Decidim', $public['strategies']['decidim']['button_text']);
    }

    public function testStrategiesOnlyKeepVisibleAndButtonText(): void
    {
        foreach (PublicConfig::filter($this->config())['strategies'] as $strategy) {
            $this->assertSame([], array_diff(array_keys($strategy), ['visible', 'button_text']));
        }
    }

    public function testOriginalConfigIsNotModified(): void
    {
        $config = $this->config();
        PublicConfig::filter($config);

        $this->assertSame('SAL-456', $config['salt']);
    }

    public function testEmptyOrOddInputDoesNotBreak(): void
    {
        $this->assertSame(['strategies' => []], PublicConfig::filter([]));
        $this->assertSame(['strategies' => []], PublicConfig::filter(['strategies' => null]));
    }
}
