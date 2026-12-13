<?php
declare(strict_types=1);
namespace Semitexa\Cache\Application\Service;

use Semitexa\Cache\Exception\CacheSerializationException;
use Semitexa\Cache\Domain\Model\CacheEntry;
use Semitexa\Cache\Domain\Model\TagSet;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Serializes and deserializes cache entries.
 *
 * Security: PHP serialization (unserialize) is disabled by default
 * to prevent object injection attacks (VULN-002). Non-scalar values
 * require signed PHP serialization and are rejected otherwise.
 *
 * To enable signed PHP serialization, configure a CACHE_SIGNING_KEY
 * environment variable. When set, values are HMAC-signed before
 * serialization and verified before deserialization.
 */
final class CacheValueSerializer
{
    private ?string $signingKey;

    /** @var array<string, true> classes already reported missing in this worker */
    private static array $warnedMissing = [];

    public function __construct(?string $signingKey = null)
    {
        if ($signingKey !== null) {
            $envKey = $signingKey;
        } else {
            $envKey = $_ENV['CACHE_SIGNING_KEY'] ?? null;
            if ($envKey === null) {
                $envKey = getenv('CACHE_SIGNING_KEY') ?: null;
            }
        }
        $this->signingKey = is_string($envKey) && $envKey !== '' ? $envKey : null;
    }

    public function encode(CacheEntry $entry): string
    {
        if (self::isJsonSafe($entry->value)) {
            $format = 'json';
            $encoded = json_encode($entry->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new CacheSerializationException('Failed to JSON-encode cache value: ' . json_last_error_msg());
            }
        } else {
            // Non-scalar values: use signed PHP serialization if key is available
            if ($this->signingKey !== null && $this->signingKey !== '') {
                $format = 'php';
                $raw = base64_encode(serialize($entry->value));
                $signature = hash_hmac('sha256', $raw, $this->signingKey);
                $encoded = json_encode(['sig' => $signature, 'data' => $raw]);
                if ($encoded === false) {
                    throw new CacheSerializationException('Failed to encode signed cache value.');
                }
            } else {
                throw new CacheSerializationException(
                    'Cannot cache non-scalar value without CACHE_SIGNING_KEY. '
                    . 'Objects require a signing key for secure serialization.'
                );
            }
        }

        $envelope = json_encode([
            'format' => $format,
            'value' => $encoded,
            'created_at' => $entry->createdAtEpoch,
            'ttl' => $entry->ttlSeconds,
            'tags' => $entry->tags->values(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($envelope === false) {
            throw new CacheSerializationException('Failed to encode cache envelope.');
        }

        return $envelope;
    }

    /**
     * Whether JSON round-trips the value unchanged: scalars, null, and arrays of
     * those at any depth. An object anywhere inside an array used to take the
     * JSON path too, where json_encode() flattened it to its public properties
     * and the read returned a plain array — the class, a DateTimeImmutable or
     * an enum silently gone. Such values now take the same signed-serialization
     * (or reject) path as a bare object.
     *
     * Nesting deeper than json_encode()'s own default depth (512) cannot round-trip
     * through JSON either, so it is not JSON-safe. That bound also stops the walk
     * on an array that holds a reference to itself, which would otherwise recurse
     * until the stack gives out.
     */
    private static function isJsonSafe(mixed $value, int $depth = 0): bool
    {
        if (is_array($value)) {
            if ($depth >= 512) {
                return false;
            }

            foreach ($value as $item) {
                if (!self::isJsonSafe($item, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return is_scalar($value) || $value === null;
    }

    public function decode(string $raw): CacheEntry
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new CacheSerializationException('Cache envelope is not valid JSON.');
        }

        foreach (['format', 'value', 'created_at'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new CacheSerializationException("Cache envelope missing required field '{$field}'.");
            }
        }

        /** @var string $format */
        $format = $data['format'];
        /** @var string $value */
        $value = $data['value'];

        if (!is_string($format) || !is_string($value)) {
            throw new CacheSerializationException('Cache envelope has invalid field types.');
        }

        $decoded = match ($format) {
            'json' => json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR),
            'php' => $this->decodeSignedPhp($value),
            default => throw new CacheSerializationException("Unknown cache format '{$format}'."),
        };

        /** @var list<string> $tags */
        $tags = is_array($data['tags'] ?? null) ? array_values(array_filter($data['tags'], 'is_string')) : [];

        $createdAt = $data['created_at'];
        $ttlRaw = $data['ttl'] ?? null;

        if (!is_numeric($createdAt)) {
            throw new CacheSerializationException('Cache envelope has invalid created_at value.');
        }

        if ($ttlRaw !== null && !is_numeric($ttlRaw)) {
            throw new CacheSerializationException('Cache envelope has invalid ttl value.');
        }

        return new CacheEntry(
            value: $decoded,
            createdAtEpoch: (int) $createdAt,
            ttlSeconds: $ttlRaw !== null ? (int) $ttlRaw : null,
            format: $format,
            tags: new TagSet($tags),
        );
    }

    /**
     * Decode a signed PHP-serialized value.
     * Verifies HMAC signature before calling unserialize().
     */
    private function decodeSignedPhp(string $encoded): mixed
    {
        $wrapper = json_decode($encoded, true);
        if (!is_array($wrapper) || !isset($wrapper['sig'], $wrapper['data'])) {
            // Legacy unsigned format — reject for security
            throw new CacheSerializationException(
                'Unsigned PHP-serialized cache value rejected. '
                . 'Set CACHE_SIGNING_KEY to enable signed serialization.'
            );
        }

        $sig = $wrapper['sig'];
        $data = $wrapper['data'];

        if (!is_string($sig) || !is_string($data)) {
            throw new CacheSerializationException('Signed cache envelope has invalid field types.');
        }

        if ($this->signingKey === null || $this->signingKey === '') {
            throw new CacheSerializationException(
                'Cannot decode signed PHP-serialized cache value: CACHE_SIGNING_KEY is not configured.'
            );
        }

        $expectedSig = hash_hmac('sha256', $data, $this->signingKey);
        if (!hash_equals($expectedSig, $sig)) {
            throw new CacheSerializationException('Cache value signature mismatch — possible tampering detected.');
        }

        $raw = base64_decode($data, true);
        if ($raw === false) {
            throw new CacheSerializationException('Failed to decode signed cache value.');
        }

        $value = unserialize($raw);
        $missing = self::missingClass($value);
        if ($missing !== null) {
            // A class renamed or removed since the entry was written comes back as
            // __PHP_Incomplete_Class: a value nobody can use, handed out as a hit.
            // Undecodable instead, so the store's catch makes it a miss and the
            // caller recomputes. Said once per class per worker, not per read.
            if (!isset(self::$warnedMissing[$missing])) {
                self::$warnedMissing[$missing] = true;
                StaticLoggerBridge::warning('cache', 'A cached value holds an object of a class that no longer loads; such entries are a miss', ['class' => $missing]);
            }

            throw new CacheSerializationException(sprintf('Cached value holds an object of class %s, which no longer loads.', $missing));
        }

        return $value;
    }

    /** How deep and how much of a value graph decode() inspects before it gives up on the entry. */
    private const INSPECT_DEPTH = 512;

    /** Arrays and objects visited; scalars are leaves and cost nothing here. */
    private const INSPECT_NODES = 1_000_000;

    /**
     * The first class in the value graph that did not load, or null.
     *
     * A graph it cannot finish inspecting (deeper than INSPECT_DEPTH, or more
     * than INSPECT_NODES visits: arrays referencing themselves twice double the
     * walk at every level) is no clean value: it throws, and the store answers a
     * miss.
     */
    private static function missingClass(mixed $value): ?string
    {
        /** @var \SplObjectStorage<object, null> $seen */
        $seen = new \SplObjectStorage();
        $budget = self::INSPECT_NODES;

        return self::walk($value, $seen, 0, $budget);
    }

    /** @param \SplObjectStorage<object, null> $seen */
    private static function walk(mixed $value, \SplObjectStorage $seen, int $depth, int &$budget): ?string
    {
        if (!is_array($value) && !is_object($value)) {
            return null;
        }
        if (--$budget < 0 || $depth > self::INSPECT_DEPTH) {
            throw new CacheSerializationException('Cached value is too deep or too large to inspect for classes that no longer load.');
        }
        if ($value instanceof \__PHP_Incomplete_Class) {
            $name = ((array) $value)['__PHP_Incomplete_Class_Name'] ?? null;

            return is_string($name) ? $name : '(unknown)';
        }
        if (is_object($value)) {
            if ($seen->contains($value)) {
                return null;
            }
            $seen->attach($value);
            // The array cast reaches private and protected properties; the SPL
            // containers keep their contents out of it, so read those as well.
            $items = [(array) $value, self::containerContents($value)];
        } else {
            $items = [$value];
        }
        foreach ($items as $list) {
            foreach ($list as $item) {
                $missing = self::walk($item, $seen, $depth + 1, $budget);
                if ($missing !== null) {
                    return $missing;
                }
            }
        }

        return null;
    }

    /**
     * What a built-in container holds outside its properties. Read from a
     * clone where iterating would consume it (heaps, a queue in delete mode).
     *
     * @return list<mixed>
     */
    private static function containerContents(object $value): array
    {
        $out = [];
        if ($value instanceof \SplObjectStorage) {
            foreach ($value as $index => $object) {
                $out[] = $object;
                $out[] = $value->getInfo();
            }

            return $out;
        }
        if ($value instanceof \ArrayObject || $value instanceof \ArrayIterator) {
            return array_values($value->getArrayCopy());
        }
        if ($value instanceof \SplFixedArray) {
            return array_values($value->toArray());
        }
        if ($value instanceof \SplDoublyLinkedList || $value instanceof \SplHeap || $value instanceof \SplPriorityQueue) {
            $copy = clone $value;
            if ($copy instanceof \SplPriorityQueue) {
                $copy->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
            }
            foreach ($copy as $item) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
