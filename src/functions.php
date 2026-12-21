<?php

declare(strict_types=1);

use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\PostMeta;
use WpTexy\PostTypes;
use WpTexy\Profiles;
use WpTexy\RenderConfig;
use WpTexy\Renderer;
use WpTexy\Settings;

if (!function_exists('_wp_texy_apply_policy_filter')) {
    /**
     * Filtr `wp_texy_policy` smí politiku jen zúžit.
     *
     * @param array<string, mixed> $context
     */
    function _wp_texy_apply_policy_filter(Policy $policy, array $context): Policy
    {
        if (!function_exists('apply_filters')) {
            return $policy;
        }

        $filtered = apply_filters('wp_texy_policy', $policy, $context);

        if ($filtered instanceof Policy && $filtered->isSubsetOf($policy, Renderer::builtinSyntaxes())) {
            return $filtered;
        }

        if ($filtered !== $policy && defined('WP_DEBUG') && WP_DEBUG) {
            error_log('WP Texy!: filtr wp_texy_policy se pokusil politiku rozšířit; vrácena původní politika.');
        }

        return $policy;
    }
}

if (!function_exists('_wp_texy_resolve_snapshot')) {
    /**
     * Rozhodne, jestli se použije snapshot politiky uložený u příspěvku.
     *
     * Snapshot drží vzhled stabilní, ale nikdy nesmí rozšířit práva:
     * výsledkem je průnik snapshotu, aktuální politiky autora a aktuální
     * definice profilu, ke kterému snapshot patří. Odebrání práv autorovi
     * i zpřísnění definice profilu se tak projeví okamžitě i u starých
     * příspěvků a podvržený snapshot nic nezíská. Průnik zároveň zachová
     * zúžení podle ukládajícího (snapshot `author` u trusted příspěvku),
     * místo aby při neshodě spadl zpět na širší politiku autora.
     *
     * Schémata URL a nofollow se ze snapshotu nikdy nepřebírají.
     */
    function _wp_texy_resolve_snapshot(?Policy $stored, Policy $current, string $context = 'post'): Policy
    {
        if ($stored === null) {
            return $current;
        }

        $candidate = $stored->withLinkPolicyOf($current)->intersect($current);

        if (in_array($stored->id, [Profiles::GUEST, Profiles::AUTHOR, Profiles::TRUSTED], true)) {
            $candidate = $candidate->intersect(Profiles::forProfile($stored->id, $context));
        }

        // Průnik převzal URL schémata z první politiky; platí aktuální autorova.
        return $candidate->withLinkPolicyOf($current);
    }
}

if (!function_exists('_wp_texy_syntax_registrars')) {
    /**
     * Vlastní serverové syntaxe z filtru `wp_texy_syntaxes`.
     *
     * @return list<callable>
     */
    function _wp_texy_syntax_registrars(): array
    {
        if (!function_exists('apply_filters')) {
            return [];
        }

        $registrars = apply_filters('wp_texy_syntaxes', []);

        if (!is_array($registrars)) {
            return [];
        }

        $valid = [];

        foreach ($registrars as $registrar) {
            if (is_callable($registrar)) {
                $valid[] = $registrar;
            }
        }

        return $valid;
    }
}

if (!function_exists('_wp_texy_syntax_fingerprint')) {
    /**
     * Stabilní verze registru vlastních syntaxí pro cache.
     */
    function _wp_texy_syntax_fingerprint(): string
    {
        if (!function_exists('apply_filters')) {
            return '';
        }

        $fingerprint = apply_filters('wp_texy_syntaxes_fingerprint', '');

        return is_string($fingerprint) ? $fingerprint : '';
    }
}

if (!function_exists('_wp_texy_syntax_cache_usable')) {
    /**
     * Smí se pro tento request použít cache?
     *
     * Vlastní syntaxe bez stabilní verze by mohly vrátit zastaralé HTML;
     * v takovém případě se cache nečte ani nezapisuje.
     */
    function _wp_texy_syntax_cache_usable(): bool
    {
        if (_wp_texy_syntax_registrars() === []) {
            return true;
        }

        return trim(_wp_texy_syntax_fingerprint()) !== '';
    }
}

if (!function_exists('wp_texy_policy')) {
    /**
     * Vrátí bezpečnostní politiku pro daný kontext.
     *
     * Politika se odvozuje od autora obsahu, nikdy od návštěvníka.
     * S `post_id` se autor bere z příspěvku a uložený snapshot se použije
     * jen tehdy, když politiku autora nerozšiřuje; bez `post_id` platí
     * profil autora z `author_id`.
     *
     * @param array<string, mixed> $context author_id, post_id, context
     */
    function wp_texy_policy(array $context = []): Policy
    {
        $postId = isset($context['post_id']) && is_int($context['post_id'])
            ? $context['post_id']
            : 0;

        $contextName = isset($context['context']) && is_string($context['context'])
            ? $context['context']
            : 'post';

        if ($postId > 0) {
            $post = function_exists('get_post') ? get_post($postId) : null;

            if ($post instanceof \WP_Post) {
                $current = Profiles::forUser((int) $post->post_author, $contextName);
                $stored = function_exists('get_post_meta') ? PolicyStore::forPost($postId) : null;

                return _wp_texy_apply_policy_filter(
                    _wp_texy_resolve_snapshot($stored, $current, $contextName),
                    $context,
                );
            }

            // Příspěvek neexistuje (nebo WP API chybí): nikdy nepoužij
            // podvržený author_id, skonči na nejpřísnějším profilu.
            return _wp_texy_apply_policy_filter(Profiles::forUser(0, $contextName), $context);
        }

        $authorId = isset($context['author_id']) && is_int($context['author_id'])
            ? $context['author_id']
            : 0;

        return _wp_texy_apply_policy_filter(Profiles::forUser($authorId, $contextName), $context);
    }
}

if (!function_exists('wp_texy_render')) {
    /**
     * Vykreslí Texy zdroj na HTML podle politiky autora.
     *
     * Při jakékoli chybě se vrací escapovaný zdroj, nikdy surové HTML.
     * Chybu zaloguje jen při zapnutém WP_DEBUG.
     *
     * @param array<string, mixed> $context author_id, post_id, context, locale, render_config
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

            return (new Renderer(_wp_texy_syntax_registrars()))->render($source, $policy, $locale, $config);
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

if (!function_exists('wp_texy_config')) {
    /**
     * Konfigurace pro editory. WP Texy! nezná konkrétní editor; vrací jen
     * obecná data, která si konzument namapuje do svého UI.
     *
     * @param array<string, mixed> $context author_id, post_id, context, locale, render_config
     * @return array<string, mixed>
     */
    function wp_texy_config(array $context = []): array
    {
        $policy = wp_texy_policy($context);

        $postId = isset($context['post_id']) && is_int($context['post_id'])
            ? $context['post_id']
            : 0;

        $locale = isset($context['locale']) && is_string($context['locale'])
            ? $context['locale']
            : (function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE);

        $renderConfig = isset($context['render_config']) && $context['render_config'] instanceof RenderConfig
            ? $context['render_config']
            : (function_exists('get_option') ? (new Settings())->renderConfig() : new RenderConfig());

        $isTexy = $postId > 0 && function_exists('get_post_meta')
            ? PostMeta::isTexy($postId)
            : null;

        return [
            'api_version' => defined('WP_TEXY_API_VERSION') ? WP_TEXY_API_VERSION : 1,
            'profile_id' => $policy->id,
            'policy_version' => $policy->version,
            'is_texy' => $isTexy,
            'allowed_syntax' => $policy->allowedSyntax,
            'locale' => $locale,
            'render_config' => [
                'heading_top' => $renderConfig->headingTop,
                'typography' => $renderConfig->typography,
                'hyphenation' => $renderConfig->hyphenation,
            ],
            'post_types' => function_exists('get_option') ? PostTypes::effective(new Settings()) : [],
        ];
    }
}
