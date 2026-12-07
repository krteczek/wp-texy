<?php

declare(strict_types=1);

namespace WpTexy;

use Texy\Texy;

/**
 * Cache vykresleného HTML.
 *
 * Cache je jen optimalizace: klíč obsahuje zdroj, politiku, locale,
 * konfiguraci, verzi enginu i „epochu“ (tu zvedá změna nastavení nebo
 * upgrade). Bez shody otisku se HTML nikdy nepoužije.
 */
final class Cache
{
    public const HTML_META = '_wp_texy_html';

    public const FINGERPRINT_META = '_wp_texy_html_fingerprint';

    public const EPOCH_OPTION = 'wp_texy_cache_epoch';

    public function fingerprint(string $source, Policy $policy, string $locale, RenderConfig $config): string
    {
        return hash('sha256', implode('|', [
            'wp-texy:' . $this->pluginVersion(),
            'texy:' . Texy::Version,
            'epoch:' . $this->epoch(),
            'source:' . hash('sha256', $source),
            'policy:' . $policy->fingerprint(),
            'locale:' . $locale,
            'config:' . $config->fingerprint(),
        ]));
    }

    public function get(int $postId, string $fingerprint): ?string
    {
        if ($postId <= 0) {
            return null;
        }

        $stored = get_post_meta($postId, self::FINGERPRINT_META, true);

        if (!is_string($stored) || $stored === '' || !hash_equals($stored, $fingerprint)) {
            return null;
        }

        $html = get_post_meta($postId, self::HTML_META, true);

        return is_string($html) ? $html : null;
    }

    public function put(int $postId, string $fingerprint, string $html): void
    {
        if ($postId <= 0) {
            return;
        }

        update_post_meta($postId, self::HTML_META, $html);
        update_post_meta($postId, self::FINGERPRINT_META, $fingerprint);
    }

    public function forget(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        delete_post_meta($postId, self::HTML_META);
        delete_post_meta($postId, self::FINGERPRINT_META);
    }

    public function epoch(): string
    {
        $epoch = get_option(self::EPOCH_OPTION, '0');

        return is_scalar($epoch) ? (string) $epoch : '0';
    }

    private function pluginVersion(): string
    {
        $version = defined('WP_TEXY_VERSION') ? constant('WP_TEXY_VERSION') : 'dev';

        return is_string($version) ? $version : 'dev';
    }

    public function bumpEpoch(): void
    {
        update_option(self::EPOCH_OPTION, (string) time(), false);
    }

    /**
     * @return list<int>
     */
    public function texyPostIds(): array
    {
        $ids = get_posts([
            'post_type' => 'any',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_key' => PostMeta::FLAG,
            'meta_value' => '1',
        ]);

        return array_values(array_filter($ids, 'is_int'));
    }

    /**
     * Smaže vykreslené HTML všem Texy příspěvkům.
     */
    public function flushAll(): int
    {
        $ids = $this->texyPostIds();

        foreach ($ids as $postId) {
            $this->forget($postId);
        }

        return count($ids);
    }
}
