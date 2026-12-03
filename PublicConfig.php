<?php

namespace MultipleLocalAuth;

/**
 * Configuração que pode ser enviada ao navegador.
 *
 * As views de login e cadastro entregam a configuração aos componentes Vue; a configuração completa
 * do provider inclui segredos (salt, segredo do reCAPTCHA, client_secret das estratégias) que não podem
 * ir no HTML. Esta classe devolve uma cópia filtrada.
 */
class PublicConfig
{
    /** Chaves de primeiro nível que nunca vão ao navegador. */
    private const SECRET_KEYS = ['salt', 'google-recaptcha-secret'];

    /** Das estratégias, só o que o front usa. */
    private const STRATEGY_PUBLIC_KEYS = ['visible', 'button_text'];

    public static function filter($config): array
    {
        $config = (array) $config;

        foreach (self::SECRET_KEYS as $key) {
            unset($config[$key]);
        }

        $strategies = [];
        foreach ((array) ($config['strategies'] ?? []) as $name => $strategy) {
            $strategies[$name] = array_intersect_key((array) $strategy, array_flip(self::STRATEGY_PUBLIC_KEYS));
        }
        $config['strategies'] = $strategies;

        return $config;
    }

    /**
     * JSON do filtro, seguro para o atributo HTML config='...'.
     */
    public static function encode($config): string
    {
        $json = json_encode(
            self::filter($config),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? '{}' : $json;
    }
}
