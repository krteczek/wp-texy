<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Cache;
use WpTexy\Policy;
use WpTexy\RenderConfig;

final class CacheTest extends TestCase
{
    private Cache $cache;

    private Policy $policy;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        $this->cache = new Cache();
        $this->policy = new Policy('guest', ['phrase/strong' => true], false);
    }

    #[Test]
    public function fingerprintIsStable(): void
    {
        $first = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());
        $second = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        self::assertSame($first, $second);
    }

    #[Test]
    public function fingerprintChangesWithSource(): void
    {
        self::assertNotSame(
            $this->cache->fingerprint('a', $this->policy, 'cs', new RenderConfig()),
            $this->cache->fingerprint('b', $this->policy, 'cs', new RenderConfig()),
        );
    }

    #[Test]
    public function fingerprintChangesWithPolicy(): void
    {
        $other = new Policy('author', ['phrase/strong' => true], false);

        self::assertNotSame(
            $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig()),
            $this->cache->fingerprint('text', $other, 'cs', new RenderConfig()),
        );
    }

    #[Test]
    public function fingerprintChangesWithLocaleAndConfig(): void
    {
        $base = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        self::assertNotSame($base, $this->cache->fingerprint('text', $this->policy, 'en', new RenderConfig()));
        self::assertNotSame($base, $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(headingTop: 3)));
    }

    #[Test]
    public function fingerprintChangesWithSyntaxFingerprint(): void
    {
        $base = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        self::assertSame($base, $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(), ''));
        self::assertNotSame($base, $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(), 'v2'));
    }

    #[Test]
    public function fingerprintChangesWithVariant(): void
    {
        $base = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        // Excerpt téhož zdroje nesmí sdílet slot s plným HTML.
        self::assertNotSame(
            $base,
            $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(), '', 'excerpt:55'),
        );
        self::assertNotSame(
            $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(), '', 'excerpt:55'),
            $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig(), '', 'excerpt:10'),
        );
    }

    #[Test]
    public function fingerprintChangesWithEpoch(): void
    {
        $before = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());
        $this->cache->bumpEpoch();
        $after = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        self::assertNotSame($before, $after);
    }

    #[Test]
    public function epochAlwaysChanges(): void
    {
        $first = $this->cache->epoch();
        $this->cache->bumpEpoch();
        $second = $this->cache->epoch();

        self::assertNotSame($first, $second);

        $this->cache->bumpEpoch();

        self::assertNotSame($second, $this->cache->epoch());
    }

    #[Test]
    public function storedHtmlIsReturnedOnlyForMatchingFingerprint(): void
    {
        $fingerprint = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());

        $this->cache->put(7, $fingerprint, '<p>hotovo</p>');

        self::assertSame('<p>hotovo</p>', $this->cache->get(7, $fingerprint));
        self::assertNull($this->cache->get(7, 'jiny-otisk'));
        self::assertNull($this->cache->get(8, $fingerprint));
    }

    #[Test]
    public function recordCapAppliesToSerializedRecord(): void
    {
        // NeASCII HTML: limit 1 MiB platí pro uložený JSON záznam,
        // ne jen pro součet délek HTML před serializací.
        $html = str_repeat('ěščřžýáíé', 30000); // 540000 B v UTF-8
        $first = $this->cache->fingerprint('a', $this->policy, 'cs', new RenderConfig());
        $second = $this->cache->fingerprint('b', $this->policy, 'cs', new RenderConfig());

        $this->cache->put(7, $first, $html);
        $this->cache->put(7, $second, $html);

        $record = \WpTexyStubs::$meta[7][Cache::HTML_META] ?? '';
        self::assertIsString($record);
        self::assertLessThanOrEqual(1048576, strlen($record));
        // Nejnovější slot zůstává, starší vypadl kvůli limitu.
        self::assertSame($html, $this->cache->get(7, $second));
        self::assertNull($this->cache->get(7, $first));
    }

    #[Test]
    public function forgetRemovesStoredHtml(): void
    {
        $fingerprint = $this->cache->fingerprint('text', $this->policy, 'cs', new RenderConfig());
        $this->cache->put(7, $fingerprint, '<p>hotovo</p>');

        $this->cache->forget(7);

        self::assertNull($this->cache->get(7, $fingerprint));
    }

    #[Test]
    public function storedHtmlKeepsBackslashes(): void
    {
        $html = '<pre><code>C:\Users\foo \d+</code></pre>';

        $this->cache->put(7, 'otisk', $html);

        self::assertSame($html, $this->cache->get(7, 'otisk'));
    }

    #[Test]
    public function htmlAndFingerprintLiveInOneMeta(): void
    {
        $this->cache->put(7, 'otisk', '<p>hotovo</p>');

        // Jeden záznam: HTML bez otisku (nebo naopak) se nemůže ocitnout v databázi.
        self::assertSame([Cache::HTML_META], array_keys(\WpTexyStubs::$meta[7]));
        self::assertSame('otisk', $this->cache->storedFingerprint(7));
    }

    #[Test]
    public function segmentsDoNotOverwriteEachOther(): void
    {
        // Celek, stránka a detail mají různé otisky a nesmí se přepisovat.
        $this->cache->put(7, 'celek', '<p>celek</p>');
        $this->cache->put(7, 'stranka-1', '<p>prvni</p>');
        $this->cache->put(7, 'stranka-2', '<p>druha</p>');

        self::assertSame('<p>celek</p>', $this->cache->get(7, 'celek'));
        self::assertSame('<p>prvni</p>', $this->cache->get(7, 'stranka-1'));
        self::assertSame('<p>druha</p>', $this->cache->get(7, 'stranka-2'));
        self::assertSame(['celek', 'stranka-1', 'stranka-2'], $this->cache->storedFingerprints(7));
    }

    #[Test]
    public function oldestSegmentIsEvictedBeyondSlotLimit(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->cache->put(7, 'otisk-' . $i, '<p>' . $i . '</p>');
        }

        self::assertNull($this->cache->get(7, 'otisk-1'));
        self::assertNull($this->cache->get(7, 'otisk-2'));
        self::assertSame('<p>8</p>', $this->cache->get(7, 'otisk-8'));
        // Celek, stránky, detail i excerpt mají vlastní slot.
        self::assertCount(6, $this->cache->storedFingerprints(7));
    }

    #[Test]
    public function oversizedHtmlIsNotCached(): void
    {
        $this->cache->put(7, 'otisk', str_repeat('x', 1048577));

        self::assertNull($this->cache->get(7, 'otisk'));
    }

    #[Test]
    public function legacyPlainHtmlIsTreatedAsMissingCache(): void
    {
        update_post_meta(7, Cache::HTML_META, '<p>stare</p>');
        update_post_meta(7, Cache::LEGACY_FINGERPRINT_META, 'otisk');

        self::assertNull($this->cache->get(7, 'otisk'));
        self::assertNull($this->cache->storedFingerprint(7));
    }

    #[Test]
    public function brokenRecordIsTreatedAsMissingCache(): void
    {
        update_post_meta(7, Cache::HTML_META, '{"f":"otisk"}');

        self::assertNull($this->cache->get(7, 'otisk'));
    }

    #[Test]
    public function forgetAlsoRemovesLegacyFingerprint(): void
    {
        update_post_meta(7, Cache::LEGACY_FINGERPRINT_META, 'otisk');

        $this->cache->forget(7);

        self::assertArrayNotHasKey(Cache::LEGACY_FINGERPRINT_META, \WpTexyStubs::$meta[7] ?? []);
    }

    #[Test]
    public function invalidUtf8IsNotCached(): void
    {
        $this->cache->put(7, 'otisk', "<p>\xFF</p>");

        self::assertNull($this->cache->get(7, 'otisk'));
    }
}
