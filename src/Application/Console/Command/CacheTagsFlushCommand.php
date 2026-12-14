<?php
declare(strict_types=1);
namespace Semitexa\Cache\Application\Console\Command;

use Semitexa\Cache\Domain\Contract\CacheManagerInterface;
use Semitexa\Cache\Application\Service\RefusesPerProcessStore;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'cache:tags:flush')]
final class CacheTagsFlushCommand extends Command
{
    use RefusesPerProcessStore;

    /**
     * The container's manager: one built here with `new` had no tenant store
     * and no bound resolver, so under tenant:run it acted on the default
     * tenant's keys and reported success.
     */
    #[InjectAsReadonly]
    protected CacheManagerInterface $cache;

    protected function configure(): void
    {
        $this
            ->setName('cache:tags:flush')
            ->setDescription('Flush all cache entries associated with the given tags.')
            ->addArgument(
                name: 'tags',
                mode: InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                description: 'One or more tag names to flush.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $tags */
        $tags = $input->getArgument('tags');

        if (empty($tags)) {
            $output->writeln('<error>At least one tag name is required.</error>');
            return Command::FAILURE;
        }

        if ($this->refusedPerProcessStore($this->cache, $output)) {
            return Command::FAILURE;
        }
        $manager = $this->cache;
        $count = $manager->flushTags(...$tags);

        $tagList = implode(', ', array_map(static fn(string $t) => "'{$t}'", $tags));
        $output->writeln("<info>Flushed {$count} cache entries tagged with {$tagList}.</info>");

        return Command::SUCCESS;
    }
}
