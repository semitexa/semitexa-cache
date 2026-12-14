<?php
declare(strict_types=1);
namespace Semitexa\Cache\Application\Service;

use Predis\Connection\ConnectionException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\TimeoutException;
use Semitexa\Cache\Configuration\CacheConfig;
use Semitexa\Cache\Domain\Contract\CacheManagerInterface;
use Semitexa\Cache\Domain\Contract\CacheNamespaceResolverInterface;
use Semitexa\Cache\Domain\Contract\CacheStoreInterface;
use Semitexa\Cache\Domain\Contract\ExternalTagIndexInterface;
use Semitexa\Cache\Domain\Contract\TagIndexInterface;
use Semitexa\Cache\Domain\Enum\CacheScope;
use Semitexa\Cache\Domain\Model\CacheEntry;
use Semitexa\Cache\Domain\Model\ResolvedCacheKey;
use Semitexa\Cache\Domain\Model\TagSet;
use Semitexa\Cache\Application\Service\DefaultCacheNamespaceResolver;
use Semitexa\Cache\Application\Service\CacheValueSerializer;
use Semitexa\Cache\Application\Service\ArrayCacheStore;
use Semitexa\Cache\Application\Service\RedisCacheStore;
use Semitexa\Cache\Application\Service\ArrayTagIndex;
use Semitexa\Cache\Application\Service\NullTagIndex;
use Semitexa\Cache\Application\Service\RedisTagIndex;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Core\Redis\RedisSharedPool;
use Semitexa\Core\Redis\RedisUnavailableException;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

#[SatisfiesServiceContract(of: CacheManagerInterface::class)]
final class CacheManager implements CacheManagerInterface
{
    use SingleFlightRemember;

    #[Config(env: 'CACHE_DRIVER', default: 'array')]
    protected string $driver;

    #[Config(env: 'CACHE_PREFIX', default: 'semitexa')]
    protected string $prefix;

    #[Config(env: 'CACHE_APP', default: 'app')]
    protected string $app;

    #[Config(env: 'CACHE_ENV', default: 'prod')]
    protected string $env;

    #[Config(env: 'CACHE_DEFAULT_TTL', default: 300)]
    protected int $defaultTtl;

    #[Config(env: 'CACHE_ALLOW_FOREVER', default: false)]
    protected bool $allowForever;

    #[Config(env: 'CACHE_TAGS_ENABLED', default: true)]
    protected bool $tagsEnabled;

    #[Config(env: 'REDIS_HOST', default: '127.0.0.1')]
    protected string $redisHost;

    #[Config(env: 'REDIS_PORT', default: 6379)]
    protected int $redisPort;

    #[Config(env: 'REDIS_SCHEME', default: 'tcp')]
    protected string $redisScheme;

    #[Config(env: 'REDIS_PASSWORD', default: '')]
    protected string $redisPassword;

    #[Config(env: 'CACHE_REDIS_POOL_SIZE', default: 8)]
    protected int $redisPoolSize;

    /**
     * The worker's one pool owner. Non-nullable because it is registered
     * unconditionally — it answers whether Redis is configured, rather than
     * being absent when it is not. That is what lets the cache stop opening a
     * pool of its own without tripping the nullable-injection rule.
     */
    #[InjectAsReadonly]
    protected RedisSharedPool $sharedRedis;

    /**
     * A project's own namespace resolver, when one is bound. The README always
     * promised this; boot() built the default regardless.
     */
    #[InjectAsReadonly(optional: true)]
    protected CacheNamespaceResolverInterface $boundNamespaceResolver;

    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenantContexts;

    private ?CacheConfig $config = null;
    private ?CacheStoreInterface $store = null;
    private ?TagIndexInterface $tagIndex = null;
    private ?CacheNamespaceResolverInterface $namespaceResolver = null;
    private ?RedisConnectionPool $redisPool = null;

    public static function withDependencies(
        CacheConfig $config,
        CacheStoreInterface $store,
        TagIndexInterface $tagIndex,
        CacheNamespaceResolverInterface $namespaceResolver,
    ): self {
        $manager = new self();
        $manager->config = $config;
        $manager->store = $store;
        $manager->tagIndex = $tagIndex;
        $manager->namespaceResolver = $namespaceResolver;
        return $manager;
    }

    /**
     * The store lives in this process only (the array driver): a CLI command
     * clearing it changes nothing in the server's workers.
     */
    public function storeIsPerProcess(): bool
    {
        $this->boot();

        return $this->store instanceof ArrayCacheStore;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->boot();
        $resolved = $this->resolveKey($key, '');
        $entry = $this->store->get($resolved);
        return $entry !== null ? $entry->value : $default;
    }

    public function put(string $key, mixed $value, ?int $ttlSeconds = null, array $tags = []): void
    {
        $this->boot();
        $this->doPut(namespace: '', scope: CacheScope::Tenant, extraTags: [], key: $key, value: $value, ttlSeconds: $ttlSeconds, tags: $tags);
    }


    public function forget(string $key): void
    {
        $this->boot();
        $this->doForget(namespace: '', scope: CacheScope::Tenant, key: $key);
    }

    public function take(string $key): mixed
    {
        return $this->doTake(namespace: '', scope: CacheScope::Tenant, key: $key);
    }

    public function add(string $key, mixed $value, ?int $ttlSeconds = null): bool
    {
        return $this->doAdd(namespace: '', scope: CacheScope::Tenant, key: $key, value: $value, ttlSeconds: $ttlSeconds);
    }

    public function forgetIf(string $key, mixed $expected): bool
    {
        return $this->doForgetIf(namespace: '', scope: CacheScope::Tenant, key: $key, expected: $expected);
    }

    public function flushTags(string ...$tags): int
    {
        $this->boot();
        return $this->doFlushTags(namespace: '', scope: CacheScope::Tenant, tags: $tags);
    }

    public function flushNamespace(?string $namespace = null): int
    {
        return $this->doFlushNamespace($namespace ?? '', CacheScope::Tenant);
    }

    public function withNamespace(string $namespace): ScopedCacheManager
    {
        return new ScopedCacheManager(
            root: $this,
            namespace: $namespace,
            scope: CacheScope::Tenant,
            tags: [],
        );
    }

    public function withTags(string ...$tags): ScopedCacheManager
    {
        return new ScopedCacheManager(
            root: $this,
            namespace: '',
            scope: CacheScope::Tenant,
            tags: array_values($tags),
        );
    }

    public function scope(CacheScope $scope): ScopedCacheManager
    {
        return new ScopedCacheManager(
            root: $this,
            namespace: '',
            scope: $scope,
            tags: [],
        );
    }

    /**
     * Internal: perform a put with explicit context (used by ScopedCacheManager).
     * @param list<string> $extraTags
     * @param list<string> $tags
     */
    public function doPut(
        string $namespace,
        CacheScope $scope,
        array $extraTags,
        string $key,
        mixed $value,
        ?int $ttlSeconds,
        array $tags,
    ): void {
        $this->boot();
        if ($ttlSeconds !== null && $ttlSeconds < 0) {
            throw new \InvalidArgumentException('TTL must not be negative.');
        }
        if ($ttlSeconds === 0 && !$this->config->allowForever) {
            throw new \InvalidArgumentException('TTL=0 (forever) is not allowed. Set CACHE_ALLOW_FOREVER=1 to enable.');
        }

        $resolved = $this->resolveKey($key, $namespace, $scope);
        $allTags = array_values(array_unique(array_merge($extraTags, $tags)));
        $tagSet = new TagSet($allTags);

        $entry = new CacheEntry(
            value: $value,
            createdAtEpoch: time(),
            ttlSeconds: $ttlSeconds ?? $this->config->defaultTtl,
            format: 'json',
            tags: $tagSet,
        );

        // The tag index first, then the entry. Stored first, an entry whose
        // tags could not be written had to be removed again, and with Redis
        // down that removal failed too: an entry no tag knows, which no flush
        // of its tags could ever clear (with a TTL of 0, for good). The other
        // way round, a failure leaves at most a tag naming a key that is not
        // there, which a flush deletes as nothing.
        if (!$tagSet->isEmpty() && $this->config->tagsEnabled) {
            // An index that keeps its own keys is told how long the entry
            // lives; one that only implements the published contract is called
            // the way it always was. See ExternalTagIndexInterface.
            try {
                if ($this->tagIndex instanceof ExternalTagIndexInterface) {
                    $this->tagIndex->attachWithLifetime($resolved, $tagSet, $entry->ttlSeconds);
                } else {
                    $this->tagIndex->attach($resolved, $tagSet);
                }
            } catch (ConnectionException | TimeoutException | StreamInitException | RedisUnavailableException $e) {
                // The tag index is away (Redis down): the entry is not
                // written, and the value the key held before goes, so a
                // reader does not get it in place of the one written now. An
                // outage does not fail the caller's request over a cache write.
                try {
                    $this->store->forget($resolved);
                } catch (ConnectionException | TimeoutException | StreamInitException | RedisUnavailableException) {
                    // Left in place, the older value is still known to the
                    // tags it was written with: a flush of them clears it.
                }
                // The breaker already said Redis is unavailable, once; saying
                // it again for every tagged write would flood the log.
                if (!$e instanceof RedisUnavailableException) {
                    StaticLoggerBridge::warning('cache', 'A tagged cache entry was not kept: its tag index could not be written', [
                        'error' => $e->getMessage(),
                    ]);
                }

                return;
            }
        }

        $this->store->put($resolved, $entry);
    }

    /**
     * Internal: perform a get with explicit context (used by ScopedCacheManager).
     */
    public function doGet(string $namespace, CacheScope $scope, string $key, mixed $default): mixed
    {
        $this->boot();
        $resolved = $this->resolveKey($key, $namespace, $scope);
        $entry = $this->store->get($resolved);
        return $entry !== null ? $entry->value : $default;
    }

    /**
     * Internal: perform a forget with explicit context (used by ScopedCacheManager).
     */
    public function doForget(string $namespace, CacheScope $scope, string $key): void
    {
        $this->boot();
        $resolved = $this->resolveKey($key, $namespace, $scope);
        $entry = $this->store->get($resolved);
        if ($entry !== null && !$entry->tags->isEmpty() && $this->config->tagsEnabled) {
            $this->tagIndex->detach($resolved, $entry->tags);
        }
        $this->store->forget($resolved);
    }

    /**
     * Internal: add() with explicit context (used by ScopedCacheManager). The
     * TTL rules are put()'s; no tags are stored.
     */
    public function doAdd(string $namespace, CacheScope $scope, string $key, mixed $value, ?int $ttlSeconds): bool
    {
        $this->boot();
        if ($ttlSeconds !== null && $ttlSeconds < 0) {
            throw new \InvalidArgumentException('TTL must not be negative.');
        }
        if ($ttlSeconds === 0 && !$this->config->allowForever) {
            throw new \InvalidArgumentException('TTL=0 (forever) is not allowed. Set CACHE_ALLOW_FOREVER=1 to enable.');
        }

        return $this->store->add($this->resolveKey($key, $namespace, $scope), new CacheEntry(
            value: $value,
            createdAtEpoch: time(),
            ttlSeconds: $ttlSeconds ?? $this->config->defaultTtl,
            format: 'json',
            tags: new TagSet([]),
        ));
    }

    /** Internal: forgetIf() with explicit context (used by ScopedCacheManager). */
    public function doForgetIf(string $namespace, CacheScope $scope, string $key, mixed $expected): bool
    {
        $this->boot();

        return $this->store->forgetIfValue($this->resolveKey($key, $namespace, $scope), $expected);
    }

    /**
     * Internal: take with explicit context (used by ScopedCacheManager). The store reads
     * and removes in one step, so of callers taking one key at once one gets the value.
     */
    public function doTake(string $namespace, CacheScope $scope, string $key): mixed
    {
        $this->boot();
        $resolved = $this->resolveKey($key, $namespace, $scope);
        $entry = $this->store->take($resolved);
        if ($entry === null) {
            return null;
        }
        if (!$entry->tags->isEmpty() && $this->config->tagsEnabled) {
            // The entry is gone and the value is this caller's: a stale tag link costs a
            // no-op flush later, while throwing here would lose a value no retry can take.
            try {
                $this->tagIndex->detach($resolved, $entry->tags);
            } catch (\Throwable $e) {
                \Semitexa\Core\Log\StaticLoggerBridge::warning('cache', 'take(): the entry is gone, its tag links stay', ['error' => $e->getMessage()]);
            }
        }

        return $entry->value;
    }

    /**
     * Internal: flush tags with explicit context (used by ScopedCacheManager).
     * @param list<string> $tags
     */
    public function doFlushTags(string $namespace, CacheScope $scope, array $tags): int
    {
        $this->boot();
        if (!$this->config->tagsEnabled) {
            return 0;
        }
        $ns = $this->namespaceResolver->resolve($namespace, $scope);
        return $this->tagIndex->flush($ns, new TagSet($tags));
    }

    /**
     * Internal: flush namespace with explicit context (used by ScopedCacheManager).
     */
    /**
     * Internal: the one place a namespace is cleared.
     *
     * ScopedCacheManager comes straight here, so anything flushNamespace()
     * does on its own a scoped flush does not — which is how the tag-index
     * cleanup covered `flushNamespace('views')` and not
     * `withNamespace('views')->flushNamespace()`. Raised in review of cache#19.
     */
    public function doFlushNamespace(string $namespace, CacheScope $scope): int
    {
        $this->boot();
        $ns = $this->namespaceResolver->resolve($namespace, $scope);
        $cleared = $this->store->clearNamespace($ns);

        // The entries are gone; the sets that named them are not, because they
        // live outside the keyspace the store just swept. A set whose longest
        // member never expires has no expiry of its own either, so without
        // this it outlives everything it names and grows again from there.
        // The return value stays a count of ENTRIES — index keys are
        // bookkeeping, and counting them would inflate what the caller reads
        // as "how much cache did I just drop".
        if ($this->tagIndex instanceof ExternalTagIndexInterface) {
            $this->tagIndex->clearNamespace($ns);
        }

        return $cleared;
    }

    private function boot(): void
    {
        if ($this->config === null) {
            $this->config = $this->buildConfig();
        }

        if ($this->namespaceResolver === null) {
            $this->namespaceResolver = isset($this->boundNamespaceResolver)
                ? $this->boundNamespaceResolver
                : new DefaultCacheNamespaceResolver($this->config, isset($this->tenantContexts) ? $this->tenantContexts : null);
        }

        if ($this->store === null) {
            $serializer = new CacheValueSerializer();
            $this->store = $this->createStore($serializer);
        }

        if ($this->tagIndex === null) {
            $this->tagIndex = $this->createTagIndex();
        }
    }

    private function buildConfig(): CacheConfig
    {
        if (!isset(
            $this->redisPoolSize,
            $this->driver,
            $this->prefix,
            $this->app,
            $this->env,
            $this->defaultTtl,
            $this->allowForever,
            $this->tagsEnabled,
            $this->redisHost,
            $this->redisPort,
            $this->redisScheme,
            $this->redisPassword,
        )) {
            return CacheConfig::fromEnvironment();
        }

        $resolvedApp = Environment::getEnvValue('CACHE_APP', Environment::getEnvValue('APP_NAME', $this->app));
        $resolvedEnv = Environment::getEnvValue('CACHE_ENV', Environment::getEnvValue('APP_ENV', $this->env));

        return CacheConfig::validate(new CacheConfig(
            driver: $this->driver,
            prefix: $this->prefix,
            app: $resolvedApp,
            env: $resolvedEnv,
            defaultTtl: $this->defaultTtl,
            allowForever: $this->allowForever,
            tagsEnabled: $this->tagsEnabled,
            redisHost: $this->redisHost,
            redisPort: $this->redisPort,
            redisScheme: $this->redisScheme,
            redisPassword: $this->redisPassword !== '' ? $this->redisPassword : null,
            // Carried through explicitly. Without it the config fell back to
            // the constructor default, so an operator who set
            // CACHE_REDIS_POOL_SIZE had it detected — and then discarded.
            redisPoolSize: $this->redisPoolSize,
        ));
    }

    private function resolveKey(string $key, string $namespace, CacheScope $scope = CacheScope::Tenant): ResolvedCacheKey
    {
        return new ResolvedCacheKey(
            namespace: $this->namespaceResolver->resolve($namespace, $scope),
            key: $key,
        );
    }

    private function createStore(CacheValueSerializer $serializer): CacheStoreInterface
    {
        return match ($this->config->driver) {
            'redis' => new RedisCacheStore($serializer, config: $this->config, pool: $this->redisPool()),
            default => new ArrayCacheStore($serializer),
        };
    }

    /**
     * One pool for the store and the tag index — never one each, and never a
     * bare client, which is coroutine-fatal under Swoole.
     *
     * The worker's shared pool is used by default, so the cache adds no
     * connections of its own. MEASURED before that on the dev stack
     * 2026-09-12: 64 connections across 4 workers, 64 of 66 idle over an hour
     * with no load — a second pool here would have been 8 more per worker for
     * traffic the first one was plainly not carrying.
     *
     * UNLESS the operator asked otherwise. An explicitly set
     * CACHE_REDIS_POOL_SIZE is a deliberate instruction about the cache's own
     * connections, and quietly ignoring it in favour of the shared pool would
     * undo somebody's tuning at the next deploy with no warning. Set it and
     * the cache gets its own pool at that size; leave it unset and the cache
     * shares.
     *
     * The fallback also covers two cases that are not a choice: a manager built
     * outside the container — `new CacheManager()` in the console commands — so
     * the typed property was never injected, and a project running
     * CACHE_DRIVER=redis with no REDIS_HOST, which the container does not call
     * configured at all.
     */
    private function redisPool(): RedisConnectionPool
    {
        if (isset($this->sharedRedis) && $this->sharedRedis->isConfigured() && !self::cachePoolSizeWasChosen()) {
            return $this->sharedRedis->pool();
        }

        return $this->redisPool ??= new RedisConnectionPool($this->config->redisPoolSize, [
            'scheme' => $this->config->redisScheme,
            'host' => $this->config->redisHost,
            'port' => $this->config->redisPort,
            'password' => $this->config->redisPassword ?? '',
        ]);
    }

    /** Did somebody set CACHE_REDIS_POOL_SIZE, as opposed to inheriting its default? */
    private static function cachePoolSizeWasChosen(): bool
    {
        $chosen = Environment::getEnvValue('CACHE_REDIS_POOL_SIZE');

        return is_string($chosen) && trim($chosen) !== '';
    }

    private function createTagIndex(): TagIndexInterface
    {
        if (!$this->config->tagsEnabled) {
            return new NullTagIndex();
        }

        return match ($this->config->driver) {
            'redis' => new RedisTagIndex(serializer: new CacheValueSerializer(), config: $this->config, pool: $this->redisPool()),
            default => $this->createArrayTagIndex(),
        };
    }

    private function createArrayTagIndex(): ArrayTagIndex
    {
        $arrayStore = $this->store;
        if (!$arrayStore instanceof ArrayCacheStore) {
            // The index needs two methods that are not on CacheStoreInterface,
            // so a store added under a non-redis driver name would otherwise
            // fail with "undefined method" at the first TAGGED put — at
            // runtime, on one code path, long after boot.
            throw new \LogicException(sprintf(
                'The array tag index needs an %s; got %s. A new store needs its own tag index, or those two seams on the contract.',
                ArrayCacheStore::class,
                get_debug_type($arrayStore),
            ));
        }
        $index = new ArrayTagIndex(
            deleteByString: static fn(string $k) => $arrayStore->deleteByString($k),
            tagsOfKey: static fn(string $k) => $arrayStore->getByString($k)?->tags,
        );
        // The store's sweep removes expired entries; the index drops their
        // members in the same pass, or it grows with every tagged key ever written.
        $arrayStore->onSweep(static fn(): int => $index->pruneMembers(
            static fn(string $k): bool => $arrayStore->holdsKeyString($k),
        ));

        return $index;
    }

}
