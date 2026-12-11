<?php

declare(strict_types=1);

use WpTexy\Policy;
use WpTexy\Profiles;
use WpTexy\RenderConfig;
use WpTexy\Renderer;
use WpTexy\Settings;

if (!function_exists('wp_texy_policy')) {
    /**
     * Vrátí bezpečnostní politiku pro daný kontext.
     *
     * Politika se odvozuje od autora obsahu, nikdy od návštěvníka.
     * Bez uvedeného autora se použije nejpřísnější profil hosta.
     *
     * @param array<string, mixed> $context
     */
    function wp_texy_policy(array $context = []): Policy
    {
        $authorId = isset($context['author_id']) && is_int($context['author_id'])
            ? $context['author_id']
            : 0;

        $contextName = isset($context['context']) && is_string($context['context'])
            ? $context['context']
            : 'post';

        return Profiles::forUser($authorId, $contextName);
    }
}

if (!function_exists('wp_texy_render')) {
    /**
     * Vykreslí Texy zdroj na HTML podle politiky autora.
     *
     * Při jakékoli chybě se vrací escapovaný zdroj, nikdy surové HTML.
     * Chybu zaloguje jen při zapnutém WP_DEBUG.
     *
     * @param array<string, mixed> $context author_id, context, locale, render_config
     */
    function wp_texy_render(string $source, array $context = []): string
    {
        try {
            $policy = wp_texy_policy($context);

            $locale = isset($context['locale']) && is_string($context['locale'])
                ? $context['locale']
                : (function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE);

            $config = isset($context['render_config']) && $context['render_config'] instanceof RenderConfig
                ? $context['render_config']
                : (function_exists('get_option') ? (new Settings())->renderConfig() : null);

            return (new Renderer())->render($source, $policy, $locale, $config);
        } catch (Throwable $error) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf(
                    'WP Texy!: render selhal (%s): %s',
                    $error::class,
                    $error->getMessage(),
                ));
            }

            return Renderer::fallback($source);
        }
    }
}
