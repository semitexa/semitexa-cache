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

    #[Test]
    public function objects_whose_classes_load_still_round_trip(): void
    {
        $serializer = new CacheValueSerializer(signingKey: self::KEY);
        $entry = new CacheEntry(value: ['at' => new \DateTimeImmutable('2026-01-01'), 'box' => new \ArrayObject([1, 2])], createdAtEpoch: time(), ttlSeconds: 60, format: 'php', tags: new TagSet([]));

        $value = $serializer->decode($serializer->encode($entry))->value;

        self::assertIsArray($value);
        self::assertInstanceOf(\DateTimeImmutable::class, $value['at']);
        self::assertInstanceOf(\ArrayObject::class, $value['box']);
        self::assertSame([1, 2], $value['box']->getArrayCopy());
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
