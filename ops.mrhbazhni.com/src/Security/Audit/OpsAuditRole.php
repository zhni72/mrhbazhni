<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditRole: string
{
    case SECURITY_ADMIN = 'SECURITY_ADMIN';
    case OPERATIONS_MANAGER = 'OPERATIONS_MANAGER';
    case RESERVATIONS_MANAGER = 'RESERVATIONS_MANAGER';
    case TEAM_MANAGER = 'TEAM_MANAGER';
    case AUDITOR = 'AUDITOR';
}
