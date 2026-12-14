<?php

declare(strict_types=1);

namespace Semitexa\Cache\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cache\Application\Console\Command\CacheFlushCommand;
use Semitexa\Cache\Application\Console\Command\CacheForgetCommand;
use Semitexa\Cache\Application\Console\Command\CacheTagsFlushCommand;
use Semitexa\Cache\Application\Service\ArrayCacheStore;
use Semitexa\Cache\Application\Service\ArrayTagIndex;
use Semitexa\Cache\Application\Service\CacheManager;
use Semitexa\Cache\Application\Service\CacheValueSerializer;
use Semitexa\Cache\Application\Service\DefaultCacheNamespaceResolver;
use Semitexa\Cache\Configuration\CacheConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * idea-cache-cli-on-array-driver-reports-success: on the array driver the
 * CLI's store is its own, so cache:forget, cache:flush and cache:tags:flush
 * cleared an empty store and printed success while the workers kept the value.
 */
final class CacheCommandsOnArrayDriverTest extends TestCase
{
    /** @return iterable<string, array{class-string<Command>, array<string, mixed>}> */
    public static function commands(): iterable
    {
        yield 'cache:forget' => [CacheForgetCommand::class, ['key' => 'greeting']];
        yield 'cache:flush' => [CacheFlushCommand::class, []];
        yield 'cache:tags:flush' => [CacheTagsFlushCommand::class, ['tags' => ['news']]];
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('commands')]
    public function a_command_on_the_array_driver_refuses_and_names_the_fix(string $class, array $input): void
    {
        $cache = self::arrayManager();
        $cache->put('greeting', 'hello', 60, ['news']);
        self::assertTrue($cache->storeIsPerProcess());

        $command = new $class();
        (new \ReflectionProperty($command, 'cache'))->setValue($command, $cache);
        $tester = new CommandTester($command);
        $tester->execute($input, ['decorated' => false]);
        $display = $tester->getDisplay();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        self::assertStringContainsString('The cache driver is "array"', $display);
        self::assertStringContainsString('CACHE_DRIVER=redis', $display);
        self::assertStringContainsString('cache:clear', $display);
        self::assertStringNotContainsString('Forgot', $display);
        self::assertStringNotContainsString('Flushed', $display);
        self::assertSame('hello', $cache->get('greeting'), 'nothing was cleared');
    }

    #[Test]
    public function a_bad_argument_is_still_named_first(): void
    {
        $command = new CacheFlushCommand();
        (new \ReflectionProperty($command, 'cache'))->setValue($command, self::arrayManager());
        $tester = new CommandTester($command);
        $tester->execute(['--scope' => 'planet'], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Invalid scope 'planet'", $tester->getDisplay());
    }

    private static function arrayManager(): CacheManager
    {
        $config = new CacheConfig(
            driver: 'array',
            prefix: 'semitexa',
            app: 'test-app',
            env: 'test',
            defaultTtl: 300,
            allowForever: false,
            tagsEnabled: true,
            redisHost: '127.0.0.1',
            redisPort: 6379,
            redisScheme: 'tcp',
            redisPassword: null,
        );
        $store = new ArrayCacheStore(new CacheValueSerializer());

        return CacheManager::withDependencies(
            config: $config,
            store: $store,
            tagIndex: new ArrayTagIndex(
                deleteByString: static fn (string $k) => $store->deleteByString($k),
                tagsOfKey: static fn (string $k) => $store->getByString($k)?->tags,
            ),
            namespaceResolver: new DefaultCacheNamespaceResolver($config),
        );
    }
}
