<?php

declare(strict_types=1);

use WpTexy\FilteredSourceStore;
use WpTexy\Plugin;
use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\PostMeta;
use WpTexy\PostTypes;
use WpTexy\Profiles;
use WpTexy\RenderConfig;
use WpTexy\Renderer;
use WpTexy\Settings;

if (!function_exists('_wp_texy_log_error')) {
    /**
     * Logs an error only when WP_DEBUG is on; never breaks the output.
     */
    function _wp_texy_log_error(Throwable $error): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log(sprintf(
                'WP Texy!: %s: %s',
                $error::class,
                $error->getMessage(),
            ));
        }
    }
}

if (!function_exists('_wp_texy_fail_closed_policy')) {
    /**
     * The strictest policy for error states: no syntax, no HTML.
     * Built without filters so it cannot fail the same way.
     */
    function _wp_texy_fail_closed_policy(): Policy
    {
        return new Policy(Profiles::GUEST, [], allowedTags: false, version: Profiles::VERSION);
    }
}

if (!function_exists('_wp_texy_apply_policy_filter')) {
    /**
     * The `wp_texy_policy` filter may only narrow the policy.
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
            error_log('WP Texy!: the wp_texy_policy filter tried to broaden the policy; the original policy was returned.');
        }

        return $policy;
    }
}

if (!function_exists('_wp_texy_resolve_snapshot')) {
    /**
     * Decides whether the policy snapshot stored with the post is used.
     *
     * The snapshot keeps the appearance stable but must never broaden
     * rights: the result is the intersection of the snapshot, the author's
     * current policy and the current definition of the profile the
     * snapshot belongs to. Revoking the author's rights and tightening
     * the profile definition thus take effect immediately even on old
     * posts, and a forged snapshot gains nothing. The intersection also
     * preserves the narrowing by whoever saved it (an `author` snapshot on
     * a trusted post) instead of falling back to the author's broader
     * policy on a mismatch.
     *
     * URL schemes and nofollow are never taken from the snapshot.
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

        // URL schemes and nofollow are never taken from the snapshot;
        // the author's current ones apply.
        return $candidate->withLinkPolicyOf($current);
    }
}

if (!function_exists('_wp_texy_syntax_registrars')) {
    /**
     * Custom server-side syntaxes from the `wp_texy_syntaxes` filter.
     *
     * @return list<callable>
     */
    function _wp_texy_syntax_registrars(): array
    {
        if (!function_exists('apply_filters')) {
            return [];
        }

        try {
            $registrars = apply_filters('wp_texy_syntaxes', []);
        } catch (Throwable $error) {
            // Without registrars the custom syntaxes simply are not
            // registered; the output must not fail because of a foreign filter.
            _wp_texy_log_error($error);

            return [];
        }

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
     * Stable version of the custom syntax registry for the cache.
     */
    function _wp_texy_syntax_fingerprint(): string
    {
        if (!function_exists('apply_filters')) {
            return '';
        }

        try {
            $fingerprint = apply_filters('wp_texy_syntaxes_fingerprint', '');
        } catch (Throwable $error) {
            // Without a version the cache is not used (see _wp_texy_syntax_cache_usable()).
            _wp_texy_log_error($error);

            return '';
        }

        return is_string($fingerprint) ? $fingerprint : '';
    }
}

if (!function_exists('_wp_texy_syntax_cache_usable')) {
    /**
     * May the cache be used for this request?
     *
     * Custom syntaxes without a stable version could return stale HTML;
     * in that case the cache is neither read nor written.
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
     * Returns the security policy for the given context.
     *
     * The policy is derived from the content author, never from the
     * visitor. With `post_id` the author is taken from the post and the
     * stored snapshot is used only when it does not broaden the author's
     * policy; without `post_id` the profile of the author from
     * `author_id` applies.
     *
     * @param array<string, mixed> $context author_id, post_id, context
     */
    function wp_texy_policy(array $context = []): Policy
    {
        try {
            return _wp_texy_policy_unchecked($context);
        } catch (Throwable $error) {
            // A throwing filter, corrupted data or a DB error must not
            // break the output or broaden rights: the strictest policy applies.
            _wp_texy_log_error($error);

            return _wp_texy_fail_closed_policy();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    function _wp_texy_policy_unchecked(array $context = []): Policy
    {
        $contextName = isset($context['context']) && is_string($context['context'])
            ? $context['context']
            : 'post';

        // A present but invalid post_id (a string from the request, 0, a
        // negative) must not silently switch to author_id: the caller meant
        // a specific post, so without a verifiable identity guest applies.
        if (array_key_exists('post_id', $context)
            && (!is_int($context['post_id']) || $context['post_id'] <= 0)
        ) {
            return _wp_texy_apply_policy_filter(Profiles::forUser(0, $contextName), $context);
        }

        $postId = isset($context['post_id']) && is_int($context['post_id'])
            ? $context['post_id']
            : 0;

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

            // The post does not exist (or the WP API is missing): never use
            // a forged author_id, end up with the strictest profile.
            return _wp_texy_apply_policy_filter(Profiles::forUser(0, $contextName), $context);
        }

        $authorId = isset($context['author_id']) && is_int($context['author_id'])
            ? $context['author_id']
            : 0;

        return _wp_texy_apply_policy_filter(Profiles::forUser($authorId, $contextName), $context);
    }
}

if (!function_exists('_wp_texy_saver_policy')) {
    /**
     * Policy of the user who is saving (or previewing) the post content.
     *
     * The `wp_texy_policy` filter may only narrow it, just like the
     * author's policy; in the context it also gets `saver_id` so it knows
     * whose policy it is narrowing. This is the single path used both
     * when the snapshot is stored on save and when a preview asks for
     * the effective policy, so a filter narrowing by `saver_id` applies
     * in both places.
     */
    function _wp_texy_saver_policy(\WP_Post $post, int $saverId): Policy
    {
        return _wp_texy_apply_policy_filter(Profiles::forUser($saverId), [
            'author_id' => (int) $post->post_author,
            'post_id' => $post->ID,
            'saver_id' => $saverId,
        ]);
    }
}

if (!function_exists('wp_texy_effective_policy')) {
    /**
     * Effective policy for editing or previewing a post: the intersection
     * of the post policy (author and stored snapshot, as in
     * `wp_texy_policy(['post_id' => …])`) and the saver's policy built
     * the same way as when the snapshot is stored on save.
     *
     * Consumers must use this instead of intersecting two
     * `wp_texy_policy()` calls themselves: the saver's policy built from
     * `author_id` would not carry `saver_id`/`post_id` in the filter
     * context, so a `wp_texy_policy` filter narrowing by `saver_id`
     * would apply on save but not in the preview.
     *
     * A saver id of 0 means no user (programmatic save) and yields the
     * guest profile, like on save. An invalid post or saver id, a
     * missing post, or any error fails closed to the strictest policy
     * (guest without syntax or HTML), consistent with `wp_texy_policy()`.
     */
    function wp_texy_effective_policy(int $post_id, int $saver_id): Policy
    {
        try {
            if ($post_id <= 0 || $saver_id < 0) {
                return _wp_texy_fail_closed_policy();
            }

            $post = function_exists('get_post') ? get_post($post_id) : null;

            if (!$post instanceof \WP_Post) {
                return _wp_texy_fail_closed_policy();
            }

            $postPolicy = wp_texy_policy([
                'post_id' => $post_id,
                'author_id' => (int) $post->post_author,
            ]);

            return $postPolicy->intersect(_wp_texy_saver_policy($post, $saver_id));
        } catch (Throwable $error) {
            _wp_texy_log_error($error);

            return _wp_texy_fail_closed_policy();
        }
    }
}

if (!function_exists('wp_texy_source')) {
    /**
     * Texy source of a post, for editor and other server-side
     * integrations that must not guess where the source lives: the
     * `post_content_filtered` field, or for a legacy unmigrated post
     * the source still sitting in `post_content`.
     *
     * Returns null for an invalid ID, a missing post, a post that is
     * not Texy, and on any error — never the fallback HTML. The source
     * may contain hidden notes (`/--comment` blocks), so the caller is
     * responsible for authorization before showing it to anyone; the
     * REST `texy_source` field requires `edit_post` for the same
     * reason. Writing the source stays with the form and the REST
     * field, which regenerate the fallback HTML and the policy
     * snapshot together. Additive within API version 1; detect it
     * with `function_exists('wp_texy_source')`.
     */
    function wp_texy_source(int $post_id): ?string
    {
        try {
            if ($post_id <= 0 || !function_exists('get_post')) {
                return null;
            }

            $post = get_post($post_id);

            if (!$post instanceof \WP_Post || !PostMeta::isTexy($post_id)) {
                return null;
            }

            return FilteredSourceStore::sourceForPost($post);
        } catch (Throwable $error) {
            _wp_texy_log_error($error);

            return null;
        }
    }
}

if (!function_exists('wp_texy_render')) {
    /**
     * Renders Texy source to HTML according to the author's policy.
     *
     * On any error the escaped source is returned, never raw HTML.
     * The error is logged only when WP_DEBUG is on.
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
                    'WP Texy!: rendering failed (%s): %s',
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
     * Configuration for editors. WP Texy! does not know any specific
     * editor; it returns only generic data that the consumer maps into
     * its own UI.
     *
     * @param array<string, mixed> $context author_id, post_id, context, locale, render_config
     * @return array<string, mixed>
     */
    function wp_texy_config(array $context = []): array
    {
        try {
            return _wp_texy_config_unchecked($context);
        } catch (Throwable $error) {
            // The editor gets a safe generic configuration (guest without
            // syntaxes), not an exception and not broader rights than can
            // be verified.
            _wp_texy_log_error($error);

            return [
                'api_version' => defined('WP_TEXY_API_VERSION') ? WP_TEXY_API_VERSION : 1,
                'profile_id' => Profiles::GUEST,
                'policy_version' => Profiles::VERSION,
                'is_texy' => null,
                'allowed_syntax' => [],
                'locale' => isset($context['locale']) && is_string($context['locale'])
                    ? $context['locale']
                    : Renderer::DEFAULT_LOCALE,
                'render_config' => [
                    'heading_top' => 2,
                    'typography' => true,
                    'hyphenation' => true,
                ],
                'post_types' => [],
                // Fail closed: without a verifiable configuration the
                // consumer must not offer the comment editor.
                'comments' => false,
                'terms' => false,
                'excerpt_words' => Settings::DEFAULTS['excerpt_words'],
                'guest_source_limit' => Plugin::MAX_GUEST_SOURCE_LENGTH,
            ];
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    function _wp_texy_config_unchecked(array $context = []): array
    {
        $policy = wp_texy_policy($context);

        $postId = isset($context['post_id']) && is_int($context['post_id'])
            ? $context['post_id']
            : 0;

        $locale = isset($context['locale']) && is_string($context['locale'])
            ? $context['locale']
            : (function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE);

        $settings = function_exists('get_option') ? (new Settings())->all() : Settings::DEFAULTS;

        $renderConfig = isset($context['render_config']) && $context['render_config'] instanceof RenderConfig
            ? $context['render_config']
            : RenderConfig::fromArray($settings);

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
            // Feature switches under the same names as in the settings,
            // so an editor integration can tell whether the owner
            // consciously enabled Texy comments / term descriptions
            // without reaching into the settings itself.
            'comments' => ($settings['comments'] ?? false) === true,
            'terms' => ($settings['terms'] ?? false) === true,
            'excerpt_words' => is_int($settings['excerpt_words'] ?? null)
                ? $settings['excerpt_words']
                : Settings::DEFAULTS['excerpt_words'],
            // Byte ceiling for guest content (comments, term
            // descriptions): above it the source is printed escaped
            // instead of rendered. Straight from the render constant,
            // so an editor byte counter cannot drift from the cap.
            'guest_source_limit' => Plugin::MAX_GUEST_SOURCE_LENGTH,
        ];
    }
}
