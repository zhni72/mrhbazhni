<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
enum OpsAuditEventCode: string
{
    case IDENTITY_BOOTSTRAP_SUCCEEDED = 'IDENTITY_BOOTSTRAP_SUCCEEDED';
    case RBAC_BOOTSTRAP_SUCCEEDED = 'RBAC_BOOTSTRAP_SUCCEEDED';
    case ROLE_ASSIGNED = 'ROLE_ASSIGNED';
    case ROLE_REVOKED = 'ROLE_REVOKED';
    case ROLE_ASSIGN_DENIED = 'ROLE_ASSIGN_DENIED';
    case ROLE_REVOKE_DENIED = 'ROLE_REVOKE_DENIED';
    case LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED = 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED';
    case LOGIN_PRIMARY_SUCCEEDED = 'LOGIN_PRIMARY_SUCCEEDED';
    case LOGIN_FAILED = 'LOGIN_FAILED';
    case LOGOUT = 'LOGOUT';
    case TOTP_ENROLLMENT_STARTED = 'TOTP_ENROLLMENT_STARTED';
    case TOTP_ENROLLED = 'TOTP_ENROLLED';
    case MFA_SUCCEEDED = 'MFA_SUCCEEDED';
    case MFA_FAILED = 'MFA_FAILED';
    case TOTP_REPLAY_REJECTED = 'TOTP_REPLAY_REJECTED';
    case RECOVERY_CODES_GENERATED = 'RECOVERY_CODES_GENERATED';
    case RECOVERY_CODES_REGENERATED = 'RECOVERY_CODES_REGENERATED';
    case RECOVERY_CODE_CONSUMED = 'RECOVERY_CODE_CONSUMED';
    case RECOVERY_AUTH_SUCCEEDED = 'RECOVERY_AUTH_SUCCEEDED';
    case RECOVERY_AUTH_FAILED = 'RECOVERY_AUTH_FAILED';
    case TOTP_REPLACEMENT_STARTED = 'TOTP_REPLACEMENT_STARTED';
    case TOTP_REPLACED = 'TOTP_REPLACED';

    public function isAuth(): bool
    {
        return !in_array($this, [self::IDENTITY_BOOTSTRAP_SUCCEEDED, self::RBAC_BOOTSTRAP_SUCCEEDED,
            self::ROLE_ASSIGNED, self::ROLE_REVOKED, self::ROLE_ASSIGN_DENIED, self::ROLE_REVOKE_DENIED,
            self::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED], true);
    }

    public function isCriticalAuth(): bool
    {
        return in_array($this, [self::TOTP_ENROLLMENT_STARTED, self::TOTP_ENROLLED, self::RECOVERY_CODES_GENERATED,
            self::RECOVERY_CODES_REGENERATED, self::RECOVERY_CODE_CONSUMED, self::TOTP_REPLACEMENT_STARTED, self::TOTP_REPLACED], true);
    }

    public function isAuthDenial(): bool
    {
        return in_array($this, [self::LOGIN_FAILED, self::MFA_FAILED, self::TOTP_REPLAY_REJECTED, self::RECOVERY_AUTH_FAILED], true);
    }

    public function authComponent(): OpsAuditSourceComponent
    {
        return match ($this) {
            self::LOGIN_PRIMARY_SUCCEEDED, self::LOGIN_FAILED, self::LOGOUT => OpsAuditSourceComponent::AUTHENTICATION,
            self::TOTP_ENROLLMENT_STARTED, self::TOTP_ENROLLED, self::MFA_SUCCEEDED, self::MFA_FAILED, self::TOTP_REPLAY_REJECTED => OpsAuditSourceComponent::MFA,
            self::RECOVERY_CODES_GENERATED, self::RECOVERY_CODES_REGENERATED, self::RECOVERY_CODE_CONSUMED,
            self::RECOVERY_AUTH_SUCCEEDED, self::RECOVERY_AUTH_FAILED => OpsAuditSourceComponent::RECOVERY,
            self::TOTP_REPLACEMENT_STARTED, self::TOTP_REPLACED => OpsAuditSourceComponent::TOTP_REPLACEMENT,
            default => throw new \InvalidArgumentException('Not an authentication event.'),
        };
    }
}
