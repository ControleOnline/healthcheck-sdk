<?php

namespace ControleOnline\Healthcheck\Bridge\Symfony;

use ControleOnline\Healthcheck\Config;
use ControleOnline\Healthcheck\Registration\RegistrationScheduler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** bin/console healthcheck:register [--force] — e.g. at the end of a deploy. */
final class RegisterCommand extends Command
{
    public function __construct(private readonly RegistrationScheduler $scheduler)
    {
        parent::__construct('healthcheck:register');
    }

    protected function configure(): void
    {
        $this->setDescription('Register this application in the monitors listed in HEALTHCHECK_MONITORS.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Register even if not due.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = Config::fromEnv();
        if (!$config->canRegister()) {
            $output->writeln('<comment>HEALTHCHECK_MONITORS, HEALTHCHECK_TOKEN, HEALTHCHECK_URL and HEALTHCHECK_CLIENT are required.</comment>');

            return Command::SUCCESS;
        }
        $results = $this->scheduler->registerIfDue($config, (bool) $input->getOption('force'));
        if (!$results) {
            $output->writeln('Nothing due.');
        }
        foreach ($results as $monitor => $result) {
            $output->writeln(sprintf('%s: %s', $monitor, $result->ok ? 'registered' : 'failed (' . $result->error . ')'));
        }

        // Exit 0 even on failure: a monitor that is down must not break deploys.
        return Command::SUCCESS;
    }
}
