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
 *
 * Záznam (jedno meta) drží několik slotů otisk => HTML: celý obsah,
 * stránka po <!--nextpage-->, detail s kotvou <!--more--> i excerpt
 * mají každý svůj otisk a nesmí se navzájem přepisovat (thrash).
 * Při souběžných
 * zápisech zůstane celý záznam jedné generace; nejhůř se ztratí slot,
 * nikdy se nepoužije HTML patřící k jinému otisku.
 */
final class Cache
{
    public const HTML_META = '_wp_texy_html';

    /** Samostatný otisk ze starších verzí; zůstal jen kvůli úklidu. */
    public const LEGACY_FINGERPRINT_META = '_wp_texy_html_fingerprint';

    public const EPOCH_OPTION = 'wp_texy_cache_epoch';

    /**
     * Verze formátu cache. Změna invaliduje i otisky vytvořené starší verzí
     * pluginu (4: více slotů otisk => HTML v jednom záznamu).
     */
    private const FORMAT = 4;

    /** Kolik segmentů jednoho příspěvku se drží (celek, stránky, detail, excerpt). */
    private const MAX_ENTRIES = 6;

    /** Strop velikosti záznamu; větší HTML se prostě nekešuje. */
    private const MAX_RECORD_BYTES = 1048576;

    public function fingerprint(
        string $source,
        Policy $policy,
        string $locale,
        RenderConfig $config,
        string $syntaxFingerprint = '',
        string $variant = '',
    ): string {
        $parts = [
            'wp-texy:' . $this->pluginVersion(),
            'texy:' . Texy::Version,
            'format:' . self::FORMAT,
            'epoch:' . $this->epoch(),
            'source:' . hash('sha256', $source),
            'policy:' . $policy->fingerprint(),
            'locale:' . $locale,
            'config:' . $config->fingerprint(),
            'syntax:' . $syntaxFingerprint,
        ];

        // Varianta odlišuje excerpt od plného HTML téhož zdroje;
        // prázdná varianta drží otisky plného obsahu beze změny.
        if ($variant !== '') {
            $parts[] = 'variant:' . $variant;
        }

        return hash('sha256', implode('|', $parts));
    }

    public function get(int $postId, string $fingerprint): ?string
    {
        $entries = $this->entries($postId);

        foreach ($entries as $storedFingerprint => $html) {
            if (hash_equals($storedFingerprint, $fingerprint)) {
                return $html;
            }
        }

        return null;
    }

    /**
     * Otisk naposledy uloženého slotu (pro diagnostiku a testy).
     */
    public function storedFingerprint(int $postId): ?string
    {
        $entries = $this->entries($postId);

        return $entries === [] ? null : array_key_last($entries);
    }

    /**
     * Otisky všech uložených slotů (pro diagnostiku a testy).
     *
     * @return list<string>
     */
    public function storedFingerprints(int $postId): array
    {
        return array_keys($this->entries($postId));
    }

    public function put(int $postId, string $fingerprint, string $html): void
    {
        if ($postId <= 0 || strlen($html) > self::MAX_RECORD_BYTES) {
            return;
        }

        $entries = $this->entries($postId);
        unset($entries[$fingerprint]);
        $entries[$fingerprint] = $html;

        // Nejstarší sloty vypadnou první; záznam nesmí nafouknout post meta.
        while (count($entries) > self::MAX_ENTRIES || $this->entriesBytes($entries) > self::MAX_RECORD_BYTES) {
            unset($entries[array_key_first($entries)]);
        }

        $record = json_encode(['e' => $entries]);

        // Nevalidní UTF-8 json_encode odmítne; takové HTML se nekešuje.
        if ($record === false) {
            return;
        }

        // Jedno meta = jeden zápis: sloty nemohou patřit k různým generacím.
        // update_post_meta() hodnotu unslashuje (update_metadata() volá wp_unslash()),
        // takže bez wp_slash() by záznam přišel o backslashe.
        update_post_meta($postId, self::HTML_META, wp_slash($record));
    }

    /**
     * @param array<string, string> $entries
     */
    private function entriesBytes(array $entries): int
    {
        $bytes = 0;

        foreach ($entries as $fingerprint => $html) {
            $bytes += strlen($fingerprint) + strlen($html);
        }

        return $bytes;
    }

    public function forget(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        delete_post_meta($postId, self::HTML_META);
        delete_post_meta($postId, self::LEGACY_FINGERPRINT_META);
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
        // Monotónní i při dvou změnách v téže sekundě nebo po posunu času zpět.
        $next = max(time(), (int) $this->epoch() + 1);

        update_option(self::EPOCH_OPTION, (string) $next, false);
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

    /**
     * Sloty uloženého záznamu; poškozený nebo starší formát = prázdná cache.
     *
     * @return array<string, string>
     */
    private function entries(int $postId): array
    {
        if ($postId <= 0) {
            return [];
        }

        $stored = get_post_meta($postId, self::HTML_META, true);

        if (!is_string($stored) || $stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        if (!is_array($decoded) || !is_array($decoded['e'] ?? null)) {
            return [];
        }

        $entries = [];

        foreach ($decoded['e'] as $fingerprint => $html) {
            if (is_string($fingerprint) && is_string($html)) {
                $entries[$fingerprint] = $html;
            }
        }

        return $entries;
    }
}
