<?php
declare(strict_types=1);
namespace Semitexa\Cache\Application\Service;

use Semitexa\Cache\Domain\Contract\CacheStoreInterface;
use Semitexa\Cache\Domain\Model\CacheEntry;
use Semitexa\Cache\Domain\Model\CacheNamespace;
use Semitexa\Cache\Domain\Model\ResolvedCacheKey;
use Semitexa\Cache\Application\Service\CacheValueSerializer;

final class ArrayCacheStore implements CacheStoreInterface
{
    /** Writes between two sweeps at the least, so a small store is not swept on every write. */
    private const MIN_WRITES_BETWEEN_SWEEPS = 64;

    /** @var array<string, string> key => serialized envelope */
    private array $store = [];

    /**
     * key => the epoch it expires at, for entries that expire. Kept beside the
     * envelope so a sweep reads no envelope: decoding every entry would make
     * the sweep cost a serializer call per key.
     *
     * @var array<string, int>
     */
    private array $expiresAt = [];

    private int $writesSinceSweep = 0;

    private int $writesBeforeSweep = self::MIN_WRITES_BETWEEN_SWEEPS;

    /** Puts under way: a value's own serialization may write the cache again. */
    private int $putDepth = 0;

    /** @var list<\Closure(): int> */
    private array $sweepListeners = [];

    public function __construct(
        private readonly CacheValueSerializer $serializer,
    ) {}

    public function get(ResolvedCacheKey $key): ?CacheEntry
    {
        return $this->getByString($key->asString());
    }

    /**
     * An entry that is never read again is otherwise never removed: get()
     * drops an expired entry only when somebody asks for it, and this store
     * lives as long as the worker. So the writes sweep, once the writes since
     * the last sweep reach the number of entries it left, plus the members a
     * listener will walk (64 at the least): a sweep that walks n is paid for
     * by n writes, O(1) per write.
     *
     * No cap on live entries: this store also holds add()'s locks, and
     * evicting a live lock would let a second caller in.
     */
    public function put(ResolvedCacheKey $key, CacheEntry $entry): void
    {
        $keyString = $key->asString();
        $this->putDepth++;
        $failure = null;
        try {
            // A value whose __serialize() writes the cache puts again from in
            // here, while this key's tags are attached and its entry is not yet
            // stored: a sweep then would drop those members as gone. Nested
            // puts only count; the outermost sweeps, once its entry is in.
            $this->store[$keyString] = $this->serializer->encode($entry);
            $expiresAt = $entry->expiresAtEpoch();
            if ($expiresAt === null) {
                unset($this->expiresAt[$keyString]);
            } else {
                $this->expiresAt[$keyString] = $expiresAt;
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }

        // On success and on failure alike: a value that throws after its
        // nested writes still leaves them stored, and they are swept as any
        // others. The encode's error is the one the caller gets, whatever a
        // sweep listener throws then.
        $this->putDepth--;
        if (++$this->writesSinceSweep >= $this->writesBeforeSweep && $this->putDepth === 0) {
            try {
                $this->sweepExpired();
            } catch (\Throwable $sweepFailure) {
                if ($failure === null) {
                    throw $sweepFailure;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Called after every sweep. The array tag index listens, to drop the
     * members whose entry is gone in the same pass. A listener answers what
     * its next pass will walk, and the next sweep waits that many writes more:
     * a key rewritten with new tags keeps one entry but grows the index, and
     * an interval counted from entries alone would walk that index every 64
     * writes, quadratic in the writes.
     *
     * @param \Closure(): int $listener
     */
    public function onSweep(\Closure $listener): void
    {
        $this->sweepListeners[] = $listener;
    }

    /** Is an entry stored under this key string, expired or not? No envelope is read. */
    public function holdsKeyString(string $keyString): bool
    {
        return isset($this->store[$keyString]);
    }

    private function sweepExpired(): void
    {
        $now = time();
        foreach ($this->expiresAt as $keyString => $expiresAt) {
            if ($now >= $expiresAt) {
                $this->drop($keyString);
            }
        }

        $this->writesSinceSweep = 0;
        $this->writesBeforeSweep = max(count($this->store), self::MIN_WRITES_BETWEEN_SWEEPS);

        $nextWalk = 0;
        foreach ($this->sweepListeners as $listener) {
            $nextWalk += $listener();
        }
        $this->writesBeforeSweep = max(count($this->store) + $nextWalk, self::MIN_WRITES_BETWEEN_SWEEPS);
    }

    private function drop(string $keyString): void
    {
        unset($this->store[$keyString], $this->expiresAt[$keyString]);
    }

    public function take(ResolvedCacheKey $key): ?CacheEntry
    {
        $entry = $this->get($key);
        $this->drop($key->asString());

        return $entry;
    }

    /** One worker's memory, and nothing here yields: the check and the write cannot be split. */
    public function add(ResolvedCacheKey $key, CacheEntry $entry): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }
        $this->put($key, $entry);

        return true;
    }

    public function forgetIfValue(ResolvedCacheKey $key, mixed $expected): bool
    {
        $entry = $this->get($key);
        if ($entry === null || $entry->value !== $expected) {
            return false;
        }
        $this->drop($key->asString());

        return true;
    }

    public function forget(ResolvedCacheKey $key): bool
    {
        if (!isset($this->store[$key->asString()])) {
            return false;
        }
        $this->drop($key->asString());
        return true;
    }

    public function clearNamespace(CacheNamespace $namespace): int
    {
        // Every spelling this namespace covers — see sweepPrefixes(): the
        // current one, and the pre-move one whose entries would otherwise sit
        // unreachable if they were written to live forever.
        $count = 0;
        foreach ($namespace->sweepPrefixes() as $prefix) {
            if ($prefix === '') {
                continue;
            }
            foreach (array_keys($this->store) as $k) {
                if (str_starts_with($k, $prefix)) {
                    $this->drop($k);
                    $count++;
                }
            }
        }

        return $count;
    }

    public function supportsTags(): bool
    {
        return true;
    }

    public function deleteByString(string $keyString): void
    {
        $this->drop($keyString);
    }

    /**
     * Read an entry by its already-resolved key string. The tag index holds raw
     * key strings rather than {@see ResolvedCacheKey} objects, and it must be
     * able to ask what an entry carries RIGHT NOW before deleting it — the same
     * seam as {@see deleteByString}, in the reading direction.
     */
    public function getByString(string $keyString): ?CacheEntry
    {
        $raw = $this->store[$keyString] ?? null;
        if ($raw === null) {
            return null;
        }

        try {
            $entry = $this->serializer->decode($raw);
        } catch (\Throwable) {
            $this->drop($keyString);
            return null;
        }

        if ($entry->isExpiredAt(time())) {
            $this->drop($keyString);
            return null;
        }

        return $entry;
    }
}
