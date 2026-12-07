<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Policy;
use WpTexy\PolicyStore;

final class PolicyStoreTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
    }

    #[Test]
    public function storedPolicyIsLoadedWithSameFingerprint(): void
    {
        $policy = new Policy(
            'author',
            ['phrase/strong' => true, 'table' => true],
            ['p' => true, 'strong' => ['class']],
            false,
            false,
        );

        PolicyStore::store(5, $policy);
        $loaded = PolicyStore::forPost(5);

        self::assertInstanceOf(Policy::class, $loaded);
        self::assertSame($policy->fingerprint(), $loaded->fingerprint());
        self::assertSame('author', $loaded->id);
        self::assertTrue($loaded->syntaxEnabled('table'));
    }

    #[Test]
    public function missingPolicyIsNull(): void
    {
        self::assertNull(PolicyStore::forPost(5));
        self::assertNull(PolicyStore::forPost(0));
    }

    #[Test]
    public function brokenJsonIsNull(): void
    {
        update_post_meta(5, PolicyStore::META, '{rozbity json');

        self::assertNull(PolicyStore::forPost(5));
    }

    #[Test]
    public function invalidPolicySnapshotIsNull(): void
    {
        update_post_meta(5, PolicyStore::META, json_encode([
            'allowedSyntax' => ['phrase/strong' => true],
            'allowedTags' => false,
        ]));

        self::assertNull(PolicyStore::forPost(5));
    }

    #[Test]
    public function deleteRemovesStoredPolicy(): void
    {
        PolicyStore::store(5, new Policy('guest', ['phrase/strong' => true], false));
        PolicyStore::delete(5);

        self::assertNull(PolicyStore::forPost(5));
    }
}
