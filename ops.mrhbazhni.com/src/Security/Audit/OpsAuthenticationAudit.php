<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\{Request, RequestStack};

/** Trusted, secret-free HTTP audit intentions. The central writer alone persists. */
final class OpsAuthenticationAudit
{
    private \WeakMap $requests;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsSecurityAuditWriter $writer,
        private readonly RequestStack $stack,
        #[Autowire(service: 'monolog.logger.ops_security')] private readonly LoggerInterface $logger,
    ) { $this->requests = new \WeakMap(); }

    public function critical(OpsAuditEventCode $code, string $id, ?int $before = null, ?int $after = null): void
    {
        if (!$code->isCriticalAuth() || !$this->db->isTransactionActive()) throw new \LogicException('Critical audit requires its mutation transaction.');
        $this->writer->write(new OpsSecurityAuditEvent(
            OpsAuditId::generate(), $code, OpsAuditOutcome::SUCCESS, OpsAuditSourceChannel::HTTP, $code->authComponent(),
            actorUserId: $id, targetUserId: $id, securityVersionBefore: $before, securityVersionAfter: $after,
        ));
    }

    public function diagnostic(OpsAuditEventCode $code, ?string $id = null, ?OpsAuditReason $reason = null): void
    {
        $request = $this->stack->getMainRequest();
        $state = $request === null ? [] : ($this->requests[$request] ?? []);
        if (isset($state['delivered'][$code->value])) return;
        $state['delivered'][$code->value] = true;
        if ($request !== null) $this->requests[$request] = $state;
        try {
            if (!$code->isAuth() || $code->isCriticalAuth() || $this->db->isTransactionActive()) throw new \LogicException('Diagnostic audit unavailable.');
            $denied = $code->isAuthDenial();
            $this->writer->write(new OpsSecurityAuditEvent(
                OpsAuditId::generate(), $code, $denied ? OpsAuditOutcome::DENIED : OpsAuditOutcome::SUCCESS,
                OpsAuditSourceChannel::HTTP, $code->authComponent(),
                actorUserId: $denied ? null : $id,
                targetUserId: $denied && $code !== OpsAuditEventCode::LOGIN_FAILED ? $id : null, reason: $reason,
            ));
        } catch (\Throwable) {
            try { $this->logger->warning('ops.durable_audit_unavailable', ['event_code' => $code->value]); }
            catch (\Throwable) { /* Logging must not alter the existing security decision. */ }
        }
    }

    public function replayRejected(string $id): void
    {
        if ($request = $this->stack->getMainRequest()) {
            $state = $this->requests[$request] ?? [];
            $state['replay'] = true;
            $this->requests[$request] = $state;
        }
        $this->diagnostic(OpsAuditEventCode::TOTP_REPLAY_REJECTED, $id, OpsAuditReason::TOTP_REPLAY);
    }

    public function markRecoveryRateLimited(Request $request): void
    {
        $state = $this->requests[$request] ?? [];
        $state['rate_limited'] = true;
        $this->requests[$request] = $state;
    }

    public function replayDelivered(Request $request): bool { return ($this->requests[$request]['replay'] ?? false) === true; }
    public function recoveryRateLimited(Request $request): bool { return ($this->requests[$request]['rate_limited'] ?? false) === true; }
}
