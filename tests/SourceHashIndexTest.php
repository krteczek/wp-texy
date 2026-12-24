<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\PostMeta;
use WpTexy\SourceHashIndex;

/**
 * Index hashů zdrojů: cizí the_content se porovnává jen hashem, ne
 * porovnáním post_content všech označených příspěvků.
 */
final class SourceHashIndexTest extends TestCase
{
    private SourceHashIndex $index;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        $this->index = new SourceHashIndex();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        \wpdb::$rows = [];
        \WpTexyStubs::reset();
    }

    private function post(int $id, string $content, bool $flagged): void
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_content = $content;
        \WpTexyStubs::$post = $post;
        \WpTexyStubs::$meta[$id][PostMeta::FLAG] = $flagged ? 1 : 0;
    }

    #[Test]
    public function syncStoresHashAndContainsMatchesExactAndTrimmed(): void
    {
        $source = "  **Uvod** <script>alert(1)</script>\n";
        $this->post(10, $source, true);

        $this->index->sync(10);

        self::assertTrue($this->index->contains($source));
        self::assertTrue($this->index->contains(trim($source)));
        self::assertFalse($this->index->contains('**Uvod** <script>alert(2)</script>'));
        self::assertArrayHasKey(10, \WpTexyStubs::$options[SourceHashIndex::OPTION]);
    }

    #[Test]
    public function syncRemovesUnflaggedAndForgetRemovesDeleted(): void
    {
        $this->post(10, 'Zdroj <b>x</b>', true);
        $this->index->sync(10);
        self::assertTrue($this->index->contains('Zdroj <b>x</b>'));

        // Odflagování projde save_post, sync příspěvek z indexu vyřadí.
        $this->post(10, 'Zdroj <b>x</b>', false);
        $this->index->sync(10);
        self::assertFalse($this->index->contains('Zdroj <b>x</b>'));

        $this->post(10, 'Zdroj <b>x</b>', true);
        $this->index->sync(10);
        $this->index->forget(10);
        self::assertFalse($this->index->contains('Zdroj <b>x</b>'));
    }

    #[Test]
    public function missingOptionIsRebuiltFromFlaggedPosts(): void
    {
        $row = new \stdClass();
        $row->ID = '10';
        $row->post_content = 'Zdroj <script>alert(1)</script>';
        \wpdb::$rows = [$row];
        $GLOBALS['wpdb'] = new \wpdb();

        self::assertTrue($this->index->contains('Zdroj <script>alert(1)</script>'));
        self::assertArrayHasKey(10, \WpTexyStubs::$options[SourceHashIndex::OPTION]);
        self::assertStringContainsString('_wp_texy', \wpdb::$queries[0]);
    }

    #[Test]
    public function invalidStoredEntriesAreIgnored(): void
    {
        \WpTexyStubs::$options[SourceHashIndex::OPTION] = [
            10 => ['not-a-hash', 5],
            'x' => [hash('sha256', 'Zdroj <b>x</b>')],
            11 => [hash('sha256', 'Zdroj <b>y</b>')],
        ];

        self::assertFalse($this->index->contains('Zdroj <b>x</b>'));
        self::assertTrue($this->index->contains('Zdroj <b>y</b>'));
    }
}
