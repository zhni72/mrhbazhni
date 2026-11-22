<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class OpsRecoveryBatchConflict extends \RuntimeException {}
