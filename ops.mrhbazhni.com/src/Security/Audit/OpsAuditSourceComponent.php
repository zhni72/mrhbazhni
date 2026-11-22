<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditSourceComponent: string
{
    case IDENTITY_BOOTSTRAP = 'IDENTITY_BOOTSTRAP';
    case RBAC_BOOTSTRAP = 'RBAC_BOOTSTRAP';
    case RBAC_MUTATION = 'RBAC_MUTATION';
    case AUTHENTICATION = 'AUTHENTICATION';
    case MFA = 'MFA';
    case RECOVERY = 'RECOVERY';
    case TOTP_REPLACEMENT = 'TOTP_REPLACEMENT';
}
