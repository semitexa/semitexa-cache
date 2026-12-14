<?php

declare(strict_types=1);

namespace Semitexa\Cache\Application\Service;

use Semitexa\Cache\Domain\Contract\CacheManagerInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command that clears entries runs in its own CLI process. With the array
 * driver that process has its own empty store: clearing it printed success
 * while every worker kept serving the old value.
 */
trait RefusesPerProcessStore
{
    /** True when the store is this process's own and the command said so. */
    private function refusedPerProcessStore(CacheManagerInterface $cache, OutputInterface $output): bool
    {
        if (!$cache instanceof CacheManager || !$cache->storeIsPerProcess()) {
            return false;
        }
        $output->writeln('<error>The cache driver is "array": each process has its own store, so this command would clear only its own, empty one, while the server\'s workers keep their values.</error>');
        $output->writeln('<comment>Set CACHE_DRIVER=redis to share one store, or run bin/semitexa cache:clear, which cycles the workers and so empties their array caches.</comment>');

        return true;
    }
}
