<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ops:rbac:bootstrap', description: 'Grant SECURITY_ADMIN once to the initial OPS identity.')]
final class OpsRbacBootstrapCommand extends Command
{
    public function __construct(private readonly OpsRbacMutationService $mutations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->mutations->bootstrap();
        } catch (\Throwable) {
            $output->writeln('RBAC bootstrap refused or unconfirmed.');
            return self::FAILURE;
        }

        $output->writeln('Initial OPS SECURITY_ADMIN granted.');
        return self::SUCCESS;
    }
}
