<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Security\Audit\{OpsAuditEventCode as Code, OpsAuditId, OpsAuditOutcome as Outcome, OpsAuditRole as Role, OpsAuditReason as Reason, OpsAuditSourceChannel as Channel, OpsAuditSourceComponent as Component, OpsSecurityAuditEvent};
use Doctrine\DBAL\{Connection, DriverManager, Tools\DsnParser};

final class SecurityAuditFixture
{
    public static function admin(): Connection
    {
        RecoveryBatchFixture::assertIsolated();
        $url = (string) getenv('OPS_MIGRATIONS_DATABASE_URL');
        $parts = parse_url($url);
        if (($parts['host'] ?? null) !== getenv('OPS_DB_QA_HOST')
            || ($parts['path'] ?? null) !== '/mrhbazhni_ops_c4b_test'
            || ($parts['user'] ?? null) !== 'ops_migrator') throw new \LogicException('Isolated audit QA only.');
        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));
    }

    public static function event(Code $code, ?OpsAuditId $operation = null): OpsSecurityAuditEvent
    {
        $operation ??= OpsAuditId::generate();
        return match ($code) {
            Code::IDENTITY_BOOTSTRAP_SUCCEEDED => new OpsSecurityAuditEvent($operation, $code, Outcome::SUCCESS,
                Channel::CLI, Component::IDENTITY_BOOTSTRAP, targetUserId: '101', securityVersionAfter: 1),
            Code::RBAC_BOOTSTRAP_SUCCEEDED => new OpsSecurityAuditEvent($operation, $code, Outcome::SUCCESS,
                Channel::CLI, Component::RBAC_BOOTSTRAP, targetUserId: '101', role: Role::SECURITY_ADMIN,
                securityVersionBefore: 1, securityVersionAfter: 2),
            Code::ROLE_ASSIGNED, Code::ROLE_REVOKED => new OpsSecurityAuditEvent($operation, $code, Outcome::SUCCESS,
                Channel::HTTP, Component::RBAC_MUTATION, '101', '102', Role::AUDITOR,
                securityVersionBefore: 2, securityVersionAfter: 3),
            Code::ROLE_ASSIGN_DENIED, Code::ROLE_REVOKE_DENIED => new OpsSecurityAuditEvent($operation, $code, Outcome::DENIED,
                Channel::HTTP, Component::RBAC_MUTATION, '101', '102', Role::AUDITOR, Reason::ACTOR_NOT_AUTHORIZED),
            Code::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED => new OpsSecurityAuditEvent($operation, $code, Outcome::DENIED,
                Channel::HTTP, Component::RBAC_MUTATION, '101', '101', Role::SECURITY_ADMIN, Reason::LAST_SECURITY_ADMIN),
            default => self::authEvent($code, $operation),
        };
    }

    private static function authEvent(Code $code, OpsAuditId $operation): OpsSecurityAuditEvent
    {
        $reason = match ($code) {
            Code::LOGIN_FAILED => Reason::INVALID_CREDENTIALS, Code::MFA_FAILED => Reason::MFA_INVALID,
            Code::TOTP_REPLAY_REJECTED => Reason::TOTP_REPLAY, Code::RECOVERY_AUTH_FAILED => Reason::RECOVERY_INVALID,
            default => null,
        };
        $incremented = in_array($code, [Code::RECOVERY_CODES_REGENERATED, Code::TOTP_REPLACEMENT_STARTED, Code::TOTP_REPLACED], true);
        return new OpsSecurityAuditEvent($operation, $code, $code->isAuthDenial() ? Outcome::DENIED : Outcome::SUCCESS,
            Channel::HTTP, $code->authComponent(), actorUserId: $code->isAuthDenial() ? null : '101',
            targetUserId: $code->isCriticalAuth() || ($code->isAuthDenial() && $code !== Code::LOGIN_FAILED) ? '101' : null,
            reason: $reason, securityVersionBefore: $code->isCriticalAuth() ? 1 : null,
            securityVersionAfter: $code->isCriticalAuth() ? ($incremented ? 2 : 1) : null);
    }

    public static function observer(): Connection
    {
        RecoveryBatchFixture::assertIsolated();
        $password = (string) getenv('OPS_AUDIT_QA_ADMIN_PASSWORD');
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $password)) throw new \LogicException('Invalid QA observer scope.');
        $parameters = (new DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('OPS_DATABASE_URL'));
        $parameters['user'] = 'root';
        $parameters['password'] = $password;
        return DriverManager::getConnection($parameters);
    }

    /** Internal QA seam only: replay the parent-generated operation in a second process. */
    public static function parentOperation(string $hex): OpsAuditId
    {
        RecoveryBatchFixture::assertIsolated();
        if (!preg_match('/\A[0-9a-f]{12}4[0-9a-f]{3}[89ab][0-9a-f]{15}\z/D', $hex)) throw new \LogicException('Invalid QA operation.');
        $type = new \ReflectionClass(OpsAuditId::class);
        $id = $type->newInstanceWithoutConstructor();
        $type->getProperty('binary')->setValue($id, hex2bin($hex));
        return $id;
    }
}
