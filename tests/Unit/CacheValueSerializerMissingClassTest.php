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

    /** Two references to itself double the walk at every level: the inspection budget ends it. */
    #[Test]
    public function an_array_referencing_itself_twice_ends_within_the_budget(): void
    {
        $value = [];
        $value[0] = &$value;
        $value[1] = &$value;
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $raw = $serializer->encode(new CacheEntry(value: [new \stdClass(), $value], createdAtEpoch: time(), ttlSeconds: 60, format: 'php', tags: new TagSet([])));

        $started = microtime(true);
        try {
            $serializer->decode($raw);
            self::fail('a graph it cannot finish inspecting is undecodable');
        } catch (CacheSerializationException $e) {
            self::assertStringContainsString('too deep or too large', $e->getMessage());
        }
        self::assertLessThan(10.0, microtime(true) - $started);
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
