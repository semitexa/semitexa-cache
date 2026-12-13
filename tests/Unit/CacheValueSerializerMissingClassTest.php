<?php

declare(strict_types=1);

namespace Semitexa\Cache\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cache\Application\Service\ArrayCacheStore;
use Semitexa\Cache\Application\Service\CacheValueSerializer;
use Semitexa\Cache\Domain\Model\CacheEntry;
use Semitexa\Cache\Domain\Model\TagSet;
use Semitexa\Cache\Exception\CacheSerializationException;

/**
 * An entry written while a class existed, read after it was renamed or removed:
 * unserialize() hands back __PHP_Incomplete_Class, which used to be returned as a hit.
 */
final class CacheValueSerializerMissingClassTest extends TestCase
{
    private const KEY = 'test-signing-key';

    /** @var array<string, true> */
    private array $warnedBefore = [];

    protected function setUp(): void
    {
        $this->warnedBefore = self::warnedNow();
    }

    protected function tearDown(): void
    {
        self::warned()->setValue(null, $this->warnedBefore);
    }

    /** @return array<string, true> */
    private static function warnedNow(): array
    {
        $value = self::warned()->getValue();
        $out = [];
        foreach (is_array($value) ? $value : [] as $class => $_) {
            $out[(string) $class] = true;
        }

        return $out;
    }

    private static function warned(): \ReflectionProperty
    {
        return new \ReflectionProperty(CacheValueSerializer::class, 'warnedMissing');
    }

    #[Test]
    public function an_object_of_a_class_that_no_longer_loads_is_undecodable(): void
    {
        $serializer = new CacheValueSerializer(signingKey: self::KEY);

        $this->expectException(CacheSerializationException::class);
        $this->expectExceptionMessage('Gone\\RemovedValue');

        $serializer->decode($this->entryHolding('O:17:"Gone\\RemovedValue":1:{s:1:"a";i:1;}'));
    }

    /** Deep in the graph too: a private property of an object inside an array. */
    #[Test]
    public function a_missing_class_nested_inside_a_loaded_object_is_found(): void
    {
        $outer = serialize(['list' => [new MissingClassHolder('PLACEHOLDER')]]);
        // The holder's private property becomes the object of the missing class.
        $outer = str_replace('s:11:"PLACEHOLDER";', 'O:17:"Gone\\RemovedValue":0:{}', $outer);
        $fixture = unserialize($outer);
        self::assertIsArray($fixture);
        $list = $fixture['list'] ?? null;
        self::assertIsArray($list);
        $holder = $list[0] ?? null;
        self::assertInstanceOf(MissingClassHolder::class, $holder);
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $holder->inner(), 'the fixture hides the missing class one object deep');

        $this->expectException(CacheSerializationException::class);
        (new CacheValueSerializer(signingKey: self::KEY))->decode($this->entryHolding($outer));
    }

    #[Test]
    public function the_store_answers_a_miss_and_drops_the_entry(): void
    {
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $store = new ArrayCacheStore($serializer);
        $property = new \ReflectionProperty(ArrayCacheStore::class, 'store');
        $property->setValue($store, ['k' => $this->entryHolding('O:17:"Gone\\RemovedValue":0:{}')]);

        $method = new \ReflectionMethod(ArrayCacheStore::class, 'getByString');
        self::assertNull($method->invoke($store, 'k'));
        self::assertSame([], $property->getValue($store));
    }

    /** @return iterable<string, array{object}> */
    public static function containers(): iterable
    {
        $storage = new \SplObjectStorage();
        $storage->attach(new MissingClassHolder('PLACEHOLDER'));
        yield 'SplObjectStorage' => [$storage];
        $list = new \SplDoublyLinkedList();
        $list->push(new MissingClassHolder('PLACEHOLDER'));
        yield 'SplDoublyLinkedList' => [$list];
        $queue = new \SplQueue();
        $queue->setIteratorMode(\SplDoublyLinkedList::IT_MODE_DELETE);
        $queue->enqueue(new MissingClassHolder('PLACEHOLDER'));
        yield 'SplQueue in delete mode' => [$queue];
        yield 'ArrayObject' => [new \ArrayObject([new MissingClassHolder('PLACEHOLDER')])];
        $fixed = new \SplFixedArray(1);
        $fixed[0] = new MissingClassHolder('PLACEHOLDER');
        yield 'SplFixedArray' => [$fixed];
    }

    /** SPL containers keep their contents out of the array cast; they are read too. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('containers')]
    public function a_missing_class_inside_a_built_in_container_is_found(object $container): void
    {
        $serialized = str_replace('s:11:"PLACEHOLDER";', 'O:17:"Gone\\RemovedValue":0:{}', serialize($container));

        $this->expectException(CacheSerializationException::class);
        $this->expectExceptionMessage('Gone\\RemovedValue');
        (new CacheValueSerializer(signingKey: self::KEY))->decode($this->entryHolding($serialized));
    }

    /** A graph it cannot finish inspecting is no clean value: a miss, never a hit with a hidden missing class. */
    #[Test]
    public function a_value_too_deep_to_inspect_is_undecodable(): void
    {
        $serialized = str_repeat('a:1:{i:0;', 600) . 'O:17:"Gone\\RemovedValue":0:{}' . str_repeat('}', 600);
        self::assertNotFalse(@unserialize($serialized), 'within unserialize()\'s own depth limit');

        $this->expectException(CacheSerializationException::class);
        (new CacheValueSerializer(signingKey: self::KEY))->decode($this->entryHolding($serialized));
    }

    /** Nothing walks the value afterwards: a graph of shared references decodes as fast as unserialize() reads it. */
    #[Test]
    public function an_array_referencing_itself_twice_decodes_without_a_walk(): void
    {
        $value = [];
        $value[0] = &$value;
        $value[1] = &$value;
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $raw = $serializer->encode(new CacheEntry(value: [new \stdClass(), $value], createdAtEpoch: time(), ttlSeconds: 60, format: 'php', tags: new TagSet([])));

        $started = microtime(true);
        $decoded = $serializer->decode($raw)->value;
        self::assertLessThan(1.0, microtime(true) - $started);
        self::assertIsArray($decoded);
        self::assertInstanceOf(\stdClass::class, $decoded[0]);
    }

    /** A private property of an ArrayObject subclass is out of both the array cast and getArrayCopy(). */
    #[Test]
    public function a_missing_class_in_a_private_property_of_an_array_object_subclass_is_found(): void
    {
        $serialized = str_replace('s:11:"PLACEHOLDER";', 'O:17:"Gone\\RemovedValue":0:{}', serialize(new MissingClassArrayObject('PLACEHOLDER')));

        $this->expectException(CacheSerializationException::class);
        (new CacheValueSerializer(signingKey: self::KEY))->decode($this->entryHolding($serialized));
    }

    /** The setting is the process's: decode() puts it back whether the read succeeds or not. */
    #[Test]
    public function the_unserialize_callback_setting_is_restored_after_each_decode(): void
    {
        $before = ini_get('unserialize_callback_func');
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $serializer->decode($this->entryHolding(serialize(new \stdClass())));
        self::assertSame($before, ini_get('unserialize_callback_func'));
        try {
            $serializer->decode($this->entryHolding('O:17:"Gone\\RemovedValue":0:{}'));
        } catch (CacheSerializationException) {
        }
        self::assertSame($before, ini_get('unserialize_callback_func'));
    }

    /**
     * unserialize() yields when a cached class's __wakeup does hooked IO. Two overlapping
     * reads used to restore the setting in the wrong order and leave it set for good, and
     * someone else's unserialize() during the yield got the cache's exception.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function overlapping_reads_in_coroutines_give_the_setting_back_and_leave_others_alone(): void
    {
        // ext-swoole is a hard requirement of semitexa/core, which this package requires.
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $raw = $this->entryHolding(serialize(new SleepyWakeup()));
        $missing = $this->entryHolding('O:17:"Gone\\RemovedValue":0:{}');
        $seen = [];
        $settingBefore = ini_get('unserialize_callback_func');

        \Swoole\Coroutine\run(function () use ($serializer, $raw, $missing, &$seen): void {
            \Swoole\Coroutine::create(function () use ($serializer, $raw, &$seen): void {
                $seen['a'] = get_debug_type($serializer->decode($raw)->value);
            });
            \Swoole\Coroutine::create(function () use ($serializer, $raw, &$seen): void {
                usleep(10000);
                $seen['b'] = get_debug_type($serializer->decode($raw)->value);
            });
            \Swoole\Coroutine::create(function () use ($serializer, $missing, &$seen): void {
                usleep(20000);
                // Another coroutine's own unserialize() while both reads are in flight.
                $seen['foreign'] = get_debug_type(@unserialize('O:17:"Gone\\RemovedValue":0:{}'));
                try {
                    $serializer->decode($missing);
                    $seen['cache_miss'] = 'hit';
                } catch (CacheSerializationException) {
                    $seen['cache_miss'] = 'miss';
                }
            });
        });
        \Swoole\Runtime::enableCoroutine(0);

        self::assertSame(SleepyWakeup::class, $seen['a'] ?? null);
        self::assertSame(SleepyWakeup::class, $seen['b'] ?? null);
        self::assertSame('__PHP_Incomplete_Class', $seen['foreign'] ?? null, 'not the cache\'s exception');
        self::assertSame('miss', $seen['cache_miss'] ?? null);
        self::assertSame($settingBefore, ini_get('unserialize_callback_func'), 'the setting is given back once the last read ends');
    }

    /** An application's own unserialize_callback_func may load the class: it runs before anything is refused. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function a_class_loader_set_as_the_previous_callback_gets_its_chance(): void
    {
        ini_set('unserialize_callback_func', LateClassLoader::class . '::load');
        $value = (new CacheValueSerializer(signingKey: self::KEY))->decode($this->entryHolding('O:15:"Late\\LoadedLate":0:{}'))->value;

        self::assertIsObject($value);
        self::assertSame('Late\\LoadedLate', $value::class);
        self::assertSame(LateClassLoader::class . '::load', ini_get('unserialize_callback_func'));
    }

    #[Test]
    public function each_missing_class_is_reported_once_per_worker(): void
    {
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        for ($i = 0; $i < 2; $i++) {
            try {
                $serializer->decode($this->entryHolding('O:17:"Gone\\RemovedValue":0:{}'));
            } catch (CacheSerializationException) {
            }
        }
        self::assertSame(['Gone\\RemovedValue' => true], array_diff_key(self::warnedNow(), $this->warnedBefore));
    }

    #[Test]
    public function objects_whose_classes_load_still_round_trip(): void
    {
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $storage = new \SplObjectStorage();
        $storage->attach(new \stdClass(), 'info');
        $entry = new CacheEntry(value: ['at' => new \DateTimeImmutable('2026-01-01'), 'box' => new \ArrayObject([1, 2]), 'storage' => $storage], createdAtEpoch: time(), ttlSeconds: 60, format: 'php', tags: new TagSet([]));

        $value = $serializer->decode($serializer->encode($entry))->value;

        self::assertIsArray($value);
        self::assertInstanceOf(\DateTimeImmutable::class, $value['at']);
        self::assertInstanceOf(\ArrayObject::class, $value['box']);
        self::assertSame([1, 2], $value['box']->getArrayCopy());
        self::assertInstanceOf(\SplObjectStorage::class, $value['storage']);
        self::assertCount(1, $value['storage']);
    }

    /** The envelope the serializer writes, signed, around raw serialized PHP. */
    private function entryHolding(string $serialized): string
    {
        $data = base64_encode($serialized);

        return (string) json_encode([
            'format' => 'php',
            'value' => (string) json_encode(['sig' => hash_hmac('sha256', $data, self::KEY), 'data' => $data]),
            'created_at' => time(),
            'ttl' => 60,
            'tags' => [],
        ]);
    }
}

/** A loaded class whose private property holds the object of the missing one. */
final class MissingClassHolder
{
    public function __construct(private mixed $inner) {}

    public function inner(): mixed
    {
        return $this->inner;
    }
}

/**
 * An ArrayObject subclass whose own private property holds the object of the missing class.
 *
 * @extends \ArrayObject<int, int>
 */
final class MissingClassArrayObject extends \ArrayObject
{
    public function __construct(private mixed $extra)
    {
        parent::__construct([1]);
    }

    public function extra(): mixed
    {
        return $this->extra;
    }
}

/** A cached class whose __wakeup does hooked IO: under Swoole hooks the read yields inside unserialize(). */
final class SleepyWakeup
{
    public int $woken = 0;

    public function __wakeup(): void
    {
        usleep(50000);
        $this->woken++;
    }
}

/** An application's unserialize_callback_func that defines the class it is asked for. */
final class LateClassLoader
{
    public static function load(string $class): void
    {
        if ($class === 'Late\\LoadedLate' && !class_exists($class, false)) {
            eval('namespace Late; final class LoadedLate {}');
        }
    }
}
