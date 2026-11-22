<?php

declare(strict_types=1);

namespace App\Security\Audit;

use App\Security\Identity\OpsUser;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsSecurityAuditEvent
{
    public function __construct(
        public OpsAuditId $operationId,
        public OpsAuditEventCode $code,
        public OpsAuditOutcome $outcome,
        public OpsAuditSourceChannel $channel,
        public OpsAuditSourceComponent $component,
        public ?string $actorUserId = null,
        public ?string $targetUserId = null,
        public ?OpsAuditRole $role = null,
        public ?OpsAuditReason $reason = null,
        public ?int $securityVersionBefore = null,
        public ?int $securityVersionAfter = null,
    ) {
        $this->validate();
    }

    public function validate(): void
    {
        foreach ([$this->actorUserId, $this->targetUserId] as $id) {
            if ($id !== null) OpsUser::assertId($id);
        }
        foreach ([$this->securityVersionBefore, $this->securityVersionAfter] as $version) {
            if ($version !== null && ($version < 1 || $version > 4294967295)) self::reject();
        }

        if ($this->code->isAuth()) {
            $this->validateAuth();
            return;
        }
        if (in_array($this->reason, [OpsAuditReason::INVALID_CREDENTIALS, OpsAuditReason::RATE_LIMITED,
            OpsAuditReason::MFA_INVALID, OpsAuditReason::TOTP_REPLAY, OpsAuditReason::RECOVERY_INVALID], true)) self::reject();

        $identity = $this->code === OpsAuditEventCode::IDENTITY_BOOTSTRAP_SUCCEEDED;
        $bootstrap = $identity || $this->code === OpsAuditEventCode::RBAC_BOOTSTRAP_SUCCEEDED;
        $success = $bootstrap || in_array($this->code, [OpsAuditEventCode::ROLE_ASSIGNED, OpsAuditEventCode::ROLE_REVOKED], true);
        $component = $identity ? OpsAuditSourceComponent::IDENTITY_BOOTSTRAP
            : ($bootstrap ? OpsAuditSourceComponent::RBAC_BOOTSTRAP : OpsAuditSourceComponent::RBAC_MUTATION);

        // FAILED is a closed outcome reserved for a later explicit event-code extension.
        if ($this->component !== $component
            || $this->outcome !== ($success ? OpsAuditOutcome::SUCCESS : OpsAuditOutcome::DENIED)) self::reject();

        if ($success) {
            if ($this->targetUserId === null || $this->reason !== null || $this->securityVersionAfter === null) self::reject();
            if ($bootstrap && ($this->actorUserId !== null || $this->channel !== OpsAuditSourceChannel::CLI)) self::reject();
            if ($identity) {
                if ($this->role !== null || $this->securityVersionBefore !== null || $this->securityVersionAfter !== 1) self::reject();
            } else {
                if ($this->role === null || $this->securityVersionBefore === null
                    || $this->securityVersionAfter !== $this->securityVersionBefore + 1) self::reject();
                if ($bootstrap && $this->role !== OpsAuditRole::SECURITY_ADMIN) self::reject();
                if (!$bootstrap && $this->actorUserId === null) self::reject();
                if ($this->code === OpsAuditEventCode::ROLE_ASSIGNED && $this->actorUserId === $this->targetUserId) self::reject();
            }
            return;
        }

        if ($this->reason === null || $this->securityVersionBefore !== null || $this->securityVersionAfter !== null) self::reject();
        $lastAdmin = $this->code === OpsAuditEventCode::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED;
        if ($lastAdmin) {
            if ($this->reason !== OpsAuditReason::LAST_SECURITY_ADMIN || $this->role !== OpsAuditRole::SECURITY_ADMIN
                || $this->actorUserId === null || $this->targetUserId === null) self::reject();
        } elseif ($this->reason === OpsAuditReason::LAST_SECURITY_ADMIN || $this->reason === OpsAuditReason::BOOTSTRAP_PRECONDITION) {
            self::reject();
        } elseif ($this->reason === OpsAuditReason::UNKNOWN_ROLE) {
            if ($this->role !== null) self::reject();
        } elseif ($this->role === null) {
            self::reject();
        }
        if ($this->reason === OpsAuditReason::SELF_ASSIGNMENT
            && ($this->code !== OpsAuditEventCode::ROLE_ASSIGN_DENIED || $this->actorUserId === null
                || $this->actorUserId !== $this->targetUserId)) self::reject();
    }

    private function validateAuth(): void
    {
        if ($this->channel !== OpsAuditSourceChannel::HTTP || $this->component !== $this->code->authComponent()
            || $this->role !== null) self::reject();
        if ($this->code->isAuthDenial()) {
            $allowed = match ($this->code) {
                OpsAuditEventCode::LOGIN_FAILED => [OpsAuditReason::INVALID_CREDENTIALS, OpsAuditReason::RATE_LIMITED],
                OpsAuditEventCode::MFA_FAILED => [OpsAuditReason::MFA_INVALID],
                OpsAuditEventCode::TOTP_REPLAY_REJECTED => [OpsAuditReason::TOTP_REPLAY],
                OpsAuditEventCode::RECOVERY_AUTH_FAILED => [OpsAuditReason::RECOVERY_INVALID, OpsAuditReason::RATE_LIMITED],
                default => [],
            };
            if ($this->outcome !== OpsAuditOutcome::DENIED || !in_array($this->reason, $allowed, true)
                || $this->actorUserId !== null || $this->securityVersionBefore !== null || $this->securityVersionAfter !== null
                || ($this->code === OpsAuditEventCode::LOGIN_FAILED && $this->targetUserId !== null)) self::reject();
            return;
        }
        if ($this->outcome !== OpsAuditOutcome::SUCCESS || $this->reason !== null || $this->actorUserId === null) self::reject();
        if (!$this->code->isCriticalAuth()) {
            if ($this->targetUserId !== null || $this->securityVersionBefore !== null || $this->securityVersionAfter !== null) self::reject();
            return;
        }
        if ($this->targetUserId !== $this->actorUserId) self::reject();
        $incremented = in_array($this->code, [OpsAuditEventCode::RECOVERY_CODES_REGENERATED,
            OpsAuditEventCode::TOTP_REPLACEMENT_STARTED, OpsAuditEventCode::TOTP_REPLACED], true);
        if ($incremented) {
            if ($this->securityVersionBefore === null || $this->securityVersionAfter !== $this->securityVersionBefore + 1) self::reject();
        } elseif (($this->securityVersionBefore === null) !== ($this->securityVersionAfter === null)
            || $this->securityVersionBefore !== $this->securityVersionAfter) self::reject();
    }

    private static function reject(): never
    {
        throw new \InvalidArgumentException('Incoherent security audit event.');
    }
}
