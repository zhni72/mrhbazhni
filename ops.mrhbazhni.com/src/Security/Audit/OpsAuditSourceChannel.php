<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditSourceChannel: string
{
    case CLI = 'CLI';
    case HTTP = 'HTTP';
    case SYSTEM = 'SYSTEM';
}
