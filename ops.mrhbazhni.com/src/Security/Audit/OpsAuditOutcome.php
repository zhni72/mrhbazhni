<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditOutcome: string
{
    case SUCCESS = 'SUCCESS';
    case DENIED = 'DENIED';
    case FAILED = 'FAILED';
}
