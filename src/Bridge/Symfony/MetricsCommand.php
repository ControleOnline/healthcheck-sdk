<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Metrics\MetricsStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/console healthcheck:metrics [--force] — collects the server metrics into the snapshot read by /health.
 * Run it every minute (cron or Symfony Scheduler); it does nothing when the snapshot is still fresh.
 */
final class MetricsCommand extends Command
{
    public function __construct(private readonly MetricsStore $store)
    {
        parent::__construct('healthcheck:metrics');
    }

    protected function configure(): void
    {
        $this->setDescription('Collect the server metrics (disk, I/O, memory, CPU, logs) shown by /health.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Collect even if the snapshot is fresh.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $collected = $this->store->refresh((bool) $input->getOption('force'));
        $output->writeln($collected ? 'Metrics collected.' : 'Nothing due (fresh snapshot or another collection running).');

        // Exit 0 always: a metrics failure must not break cron or deploys.
        return Command::SUCCESS;
    }
}
