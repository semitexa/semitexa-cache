<?php
declare(strict_types=1);
namespace Semitexa\Cache\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cache\Application\Service\ArrayCacheStore;
use Semitexa\Cache\Application\Service\ArrayTagIndex;
use Semitexa\Cache\Application\Service\CacheManager;
use Semitexa\Cache\Application\Service\CacheValueSerializer;
use Semitexa\Cache\Configuration\CacheConfig;
use Semitexa\Cache\Domain\Enum\CacheScope;
use Semitexa\Cache\Domain\Model\CacheEntry;
use Semitexa\Cache\Domain\Model\CacheNamespace;
use Semitexa\Cache\Domain\Model\ResolvedCacheKey;
use Semitexa\Cache\Domain\Model\TagSet;

/**
 * The array store lives as long as the worker, and get() drops an expired
 * entry only when somebody reads it. Entries written once and never read
 * again stayed for good: 20000 expired keys plus 20000 live ones held 40000.
 */
final class ArrayCacheStoreSweepTest extends TestCase
{
    #[Test]
    public function expired_entries_nobody_reads_are_swept_by_later_writes(): void
    {
        $store = new ArrayCacheStore(new CacheValueSerializer());

        for ($i = 0; $i < 20000; $i++) {
            $store->put(self::key("old-$i"), self::entry("old-$i", ttl: 1, age: 10));
        }
        for ($i = 0; $i < 20000; $i++) {
            $store->put(self::key("new-$i"), self::entry("new-$i", ttl: 60));
        }

        // The live 20000, and at most the expired writes since the last sweep.
        self::assertGreaterThanOrEqual(20000, self::held($store));
        self::assertLessThan(20064, self::held($store));
        self::assertSame('new-19999', $store->get(self::key('new-19999'))?->value);
        self::assertSame('new-0', $store->get(self::key('new-0'))?->value);
    }

    #[Test]
    public function a_sweep_keeps_live_and_forever_entries(): void
    {
        $store = new ArrayCacheStore(new CacheValueSerializer());
        $store->put(self::key('forever'), self::entry('forever', ttl: null));
        $store->put(self::key('live'), self::entry('live', ttl: 60));
        $store->put(self::key('gone'), self::entry('gone', ttl: 1, age: 10));
        // Rewritten with no TTL: its old expiry is not obeyed.
        $store->put(self::key('rewritten'), self::entry('rewritten', ttl: 1, age: 10));
        $store->put(self::key('rewritten'), self::entry('rewritten', ttl: null));

        // 64 writes at the least before the first sweep; these replace one key.
        for ($i = 0; $i < 64; $i++) {
            $store->put(self::key('filler'), self::entry($i, ttl: 60));
        }

        self::assertSame(4, self::held($store));
        self::assertFalse($store->holdsKeyString(self::key('gone')->asString()));
        self::assertSame('forever', $store->get(self::key('forever'))?->value);
        self::assertSame('live', $store->get(self::key('live'))?->value);
        self::assertSame('rewritten', $store->get(self::key('rewritten'))?->value);
    }

    #[Test]
    public function the_tag_index_of_a_manager_drops_members_of_swept_entries(): void
    {
        $manager = self::arrayManager();
        $manager->get('boot');
        $store = (new \ReflectionProperty(CacheManager::class, 'store'))->getValue($manager);
        $index = (new \ReflectionProperty(CacheManager::class, 'tagIndex'))->getValue($manager);
        self::assertInstanceOf(ArrayCacheStore::class, $store);
        self::assertInstanceOf(ArrayTagIndex::class, $index);

        // Tagged entries that expired: written straight to the pair the manager
        // built, since an entry written through it now would not expire in a test.
        for ($i = 0; $i < 100; $i++) {
            $key = self::key("tagged-$i");
            $store->put($key, self::entry("tagged-$i", ttl: 1, age: 10, tags: ['menu']));
            $index->attach($key, new TagSet(['menu']));
        }
        $manager->put('live', 'v', 60, ['menu']);

        for ($i = 0; $i < 200; $i++) {
            $manager->put("filler-$i", $i, 60);
        }

        $members = (new \ReflectionProperty(ArrayTagIndex::class, 'index'))->getValue($index);
        self::assertIsArray($members);
        self::assertCount(1, $members, 'one tag left');
        $left = array_values($members)[0];
        self::assertIsArray($left);
        self::assertCount(1, $left, 'only the live tagged entry is left');
        self::assertSame(1, $manager->flushTags('menu'));
        self::assertNull($manager->get('live'));
    }

    #[Test]
    public function a_key_rewritten_with_new_tags_is_not_swept_every_64_writes(): void
    {
        // One entry, an index that grows by one member a write: the members
        // stay, their entry exists. Counted from entries alone the interval
        // stayed 64 and every sweep walked the whole index, 50 sweeps here.
        $manager = self::arrayManager();
        $manager->get('boot');
        $store = (new \ReflectionProperty(CacheManager::class, 'store'))->getValue($manager);
        self::assertInstanceOf(ArrayCacheStore::class, $store);
        $sweeps = 0;
        $store->onSweep(static function () use (&$sweeps): int {
            $sweeps++;

            return 0;
        });

        for ($i = 0; $i < 3200; $i++) {
            $manager->put('dashboard', $i, 60, ["view-$i"]);
        }

        // The interval grows with what a sweep walks: about doubling, so
        // log2(3200 / 64) sweeps and some, every one of them paid for.
        self::assertGreaterThan(0, $sweeps);
        self::assertLessThanOrEqual(8, $sweeps);
        self::assertSame(1, $manager->flushTags('view-3199'));
    }

    #[Test]
    public function a_value_that_writes_the_cache_while_it_is_serialized_keeps_its_tag(): void
    {
        // Its tags are attached before its entry is stored, and its
        // __serialize() writes the cache in between: a sweep run by one of
        // those writes saw the key as gone and dropped its member.
        $previous = $_ENV['CACHE_SIGNING_KEY'] ?? null;
        $_ENV['CACHE_SIGNING_KEY'] = 'sweep-test-key';
        try {
            $manager = self::arrayManager();
            $value = new WritesCacheWhenSerialized($manager);
            $manager->put('outer', $value, 60, ['menu']);

            self::assertSame(1, $manager->flushTags('menu'), 'the tag still names the entry');
            self::assertNull($manager->get('outer'));
        } finally {
            if ($previous === null) {
                unset($_ENV['CACHE_SIGNING_KEY']);
            } else {
                $_ENV['CACHE_SIGNING_KEY'] = $previous;
            }
        }
    }

    #[Test]
    public function writes_made_by_a_value_that_then_fails_to_serialize_are_swept(): void
    {
        $previous = $_ENV['CACHE_SIGNING_KEY'] ?? null;
        $_ENV['CACHE_SIGNING_KEY'] = 'sweep-test-key';
        try {
            $store = new ArrayCacheStore(new CacheValueSerializer());
            $failing = new FailsAfterWritingExpiredEntries($store, self::key(...), self::entry(...));
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $store->put(self::key("outer-$attempt"), self::entry($failing, ttl: 60));
                    self::fail('the value was serialized');
                } catch (\RuntimeException $e) {
                    self::assertSame('serialization failed after its writes', $e->getMessage(), 'the encode error propagates, not the sweep\'s');
                }
            }

            // 300 expired entries written, none read: without a sweep on the
            // outermost unwind every one of them stayed.
            self::assertLessThan(64, self::held($store));
        } finally {
            if ($previous === null) {
                unset($_ENV['CACHE_SIGNING_KEY']);
            } else {
                $_ENV['CACHE_SIGNING_KEY'] = $previous;
            }
        }
    }

    #[Test]
    public function a_throwing_sweep_listener_does_not_hide_the_serialization_error(): void
    {
        $previous = $_ENV['CACHE_SIGNING_KEY'] ?? null;
        $_ENV['CACHE_SIGNING_KEY'] = 'sweep-test-key';
        try {
            $store = new ArrayCacheStore(new CacheValueSerializer());
            $store->onSweep(static function (): int {
                throw new \LogicException('listener failed');
            });
            $failing = new FailsAfterWritingExpiredEntries($store, self::key(...), self::entry(...));
            try {
                $store->put(self::key('outer'), self::entry($failing, ttl: 60));
                self::fail('the value was serialized');
            } catch (\RuntimeException $e) {
                self::assertSame('serialization failed after its writes', $e->getMessage());
            }

            // With nothing else failing, the listener's error is not swallowed.
            $this->expectExceptionMessage('listener failed');
            for ($i = 0; $i < 200; $i++) {
                $store->put(self::key("plain-$i"), self::entry($i, ttl: 60));
            }
        } finally {
            if ($previous === null) {
                unset($_ENV['CACHE_SIGNING_KEY']);
            } else {
                $_ENV['CACHE_SIGNING_KEY'] = $previous;
            }
        }
    }

    private static function arrayManager(): CacheManager
    {
        $manager = new CacheManager();
        (new \ReflectionProperty(CacheManager::class, 'config'))->setValue($manager, new CacheConfig(
            driver: 'array', prefix: 'semitexa', app: 'test-app', env: 'test', defaultTtl: 300, allowForever: false,
            tagsEnabled: true, redisHost: '127.0.0.1', redisPort: 6379, redisScheme: 'tcp', redisPassword: null,
        ));

        return $manager;
    }

    /** Entries the store holds, expired ones not yet swept included. */
    private static function held(ArrayCacheStore $store): int
    {
        $held = (new \ReflectionProperty(ArrayCacheStore::class, 'store'))->getValue($store);
        self::assertIsArray($held);

        return count($held);
    }

    private static function key(string $key): ResolvedCacheKey
    {
        return new ResolvedCacheKey(
            namespace: new CacheNamespace(
                prefix: 'semitexa',
                app: 'test-app',
                environment: 'test',
                scope: CacheScope::Tenant,
                tenantKey: 'tenant:default',
                namespace: '',
            ),
            key: $key,
        );
    }

    /** @param list<string> $tags */
    private static function entry(mixed $value, ?int $ttl, int $age = 0, array $tags = []): CacheEntry
    {
        return new CacheEntry(
            value: $value,
            createdAtEpoch: time() - $age,
            ttlSeconds: $ttl,
            format: 'json',
            tags: new TagSet($tags),
        );
    }
}

/** Writes 100 keys through the manager while it is serialized: enough to run a sweep. */
final class WritesCacheWhenSerialized
{
    public function __construct(private readonly CacheManager $manager)
    {
    }

    /** @return array<string, int> */
    public function __serialize(): array
    {
        for ($i = 0; $i < 100; $i++) {
            $this->manager->put("nested-$i", $i, 60);
        }

        return ['n' => 1];
    }

    /** @param array<string, int> $data */
    public function __unserialize(array $data): void
    {
    }
}

/** Writes 100 expired entries straight to the store while serialized, then fails. */
final class FailsAfterWritingExpiredEntries
{
    private static int $written = 0;

    /**
     * @param \Closure(string): ResolvedCacheKey $key
     * @param \Closure(mixed, ?int, int=): CacheEntry $entry
     */
    public function __construct(
        private readonly ArrayCacheStore $store,
        private readonly \Closure $key,
        private readonly \Closure $entry,
    ) {
    }

    /** @return array<string, int> */
    public function __serialize(): array
    {
        for ($i = 0; $i < 100; $i++) {
            $n = self::$written++;
            $this->store->put(($this->key)("nested-$n"), ($this->entry)($n, 1, 10));
        }

        throw new \RuntimeException('serialization failed after its writes');
    }

    /** @param array<string, int> $data */
    public function __unserialize(array $data): void
    {
    }
}
