<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Unknown is a client observation, never a provider FAILED state. */
#[Exclude]
final readonly class SubmissionOutcome
{
    private function __construct(
        public ProvisioningCommand $command,
        public ?ProvisioningOperation $operation,
        public ?ApiErrorCode $error,
        public bool $outcomeUnknown,
    ) {}

    public static function known(ProvisioningCommand $command, ProvisioningOperation $operation): self
    {
        if (!$operation->matches($command)) WireFormat::reject();
        return new self($command, $operation, null, false);
    }

    public static function rejected(ProvisioningCommand $command, ApiErrorCode $error): self
    {
        return new self($command, null, $error, false);
    }

    public static function uncertain(ProvisioningCommand $command, ApiErrorCode $error): self
    {
        return new self($command, null, $error, true);
    }
}
