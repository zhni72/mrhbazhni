<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Console;

use Mrhbazhni\ToursApi\Domain\ProvisioningWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\{Command\Command, Input\InputInterface, Input\InputOption, Output\OutputInterface};

#[AsCommand(name: 'api:provisioning:drain', description: 'Settle admitted intents with disabled, no-effect executors.')]
final class DrainOperationsCommand extends Command
{
    public function __construct(private ProvisioningWorker $worker) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum intents, 1..100.', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) return self::INVALID;
        try {
            $count = 0;
            while ($count < $limit && $this->worker->runOne()) ++$count;
            $output->writeln('SETTLED='.$count);
            return self::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('BACKEND_UNAVAILABLE');
            return self::FAILURE;
        }
    }
}
