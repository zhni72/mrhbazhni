<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditReason: string
{
    case ACTOR_NOT_AUTHORIZED = 'ACTOR_NOT_AUTHORIZED';
    case TARGET_NOT_FOUND = 'TARGET_NOT_FOUND';
    case TARGET_INACTIVE = 'TARGET_INACTIVE';
    case UNKNOWN_ROLE = 'UNKNOWN_ROLE';
    case SELF_ASSIGNMENT = 'SELF_ASSIGNMENT';
    case LAST_SECURITY_ADMIN = 'LAST_SECURITY_ADMIN';
    case STORAGE_FAILURE = 'STORAGE_FAILURE';
    case BOOTSTRAP_PRECONDITION = 'BOOTSTRAP_PRECONDITION';
    case INVALID_CREDENTIALS = 'INVALID_CREDENTIALS';
    case RATE_LIMITED = 'RATE_LIMITED';
    case MFA_INVALID = 'MFA_INVALID';
    case TOTP_REPLAY = 'TOTP_REPLAY';
    case RECOVERY_INVALID = 'RECOVERY_INVALID';
}
