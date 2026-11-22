<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Audit\{OpsAuthenticationAudit, OpsAuthenticationAuditSubscriber, OpsAuditEventCode as Code,
    OpsAuditOutcome, OpsAuditReason, OpsAuditRole, OpsAuditSourceChannel, OpsAuditSourceComponent, OpsAuditId,
    OpsSecurityAuditEvent, OpsSecurityAuditWriter};
use App\Security\Mfa\OpsMfaSessionState;
use App\Tests\Fixtures\{AuthAuditFixture, SecurityAuditFixture};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class AuthenticationAuditContractTest extends TestCase
{
    public function testExactTaxonomyAndTiersAndHistoricalMigrationRemainClosed(): void
    {
        self::assertCount(22, Code::cases());
        $auth = array_values(array_filter(Code::cases(), static fn ($c) => $c->isAuth()));
        self::assertCount(15, $auth);
        self::assertCount(7, array_filter($auth, static fn ($c) => $c->isCriticalAuth()));
        self::assertCount(8, array_filter($auth, static fn ($c) => !$c->isCriticalAuth()));
        foreach ($auth as $code) {
            $event = SecurityAuditFixture::event($code);
            self::assertSame(OpsAuditSourceChannel::HTTP, $event->channel);
            self::assertSame($code->authComponent(), $event->component);
            self::assertNull($event->role);
        }
        self::assertSame('f8227da65a04e8963f6b5d3e629da847bc0a4f24a7aad2b7a42925a1b6673fe9',
            hash_file('sha256', dirname(__DIR__, 2).'/migrations/Version20261120000100.php'));
        foreach (['SESSION_EXPIRED', 'SESSION_INVALIDATED', 'PASSWORD_HASH_UPGRADED', 'RECOVERY_STATUS_VIEWED',
            'TOTP_REPLACEMENT_SETUP_VIEWED'] as $value) self::assertNull(Code::tryFrom($value));
    }

    public static function invalidAuthEvents(): iterable
    {
        foreach (Code::cases() as $code) {
            if (!$code->isAuth()) continue;
            foreach (['channel', 'component', 'role', 'outcome', 'secret_actor'] as $change) yield $code->value.'/'.$change => [$code, $change];
        }
    }

    #[DataProvider('invalidAuthEvents')]
    public function testNewEventsRejectIncoherentOrSecretBearingPayloads(Code $code, string $change): void
    {
        $event = SecurityAuditFixture::event($code);
        $args = [$event->operationId, $code, $event->outcome, $event->channel, $event->component,
            $event->actorUserId, $event->targetUserId, $event->role, $event->reason, $event->securityVersionBefore, $event->securityVersionAfter];
        match ($change) {
            'channel' => $args[3] = OpsAuditSourceChannel::SYSTEM,
            'component' => $args[4] = OpsAuditSourceComponent::RBAC_MUTATION,
            'role' => $args[7] = OpsAuditRole::AUDITOR,
            'outcome' => $args[2] = OpsAuditOutcome::FAILED,
            'secret_actor' => $args[5] = 'password-secret-recovery-session-canary',
        };
        $this->expectException(\InvalidArgumentException::class);
        new OpsSecurityAuditEvent(...$args);
    }

    public function testNewAuthenticationReasonsCannotLeakIntoHistoricalRbacContract(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OpsSecurityAuditEvent(OpsAuditId::generate(), Code::ROLE_ASSIGN_DENIED, OpsAuditOutcome::DENIED,
            OpsAuditSourceChannel::HTTP, OpsAuditSourceComponent::RBAC_MUTATION, '1', '2', OpsAuditRole::AUDITOR, OpsAuditReason::MFA_INVALID);
    }

    public function testCriticalFailurePropagatesWithoutTransactionOwnershipOrRetry(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects(self::once())->method('executeStatement')->willThrowException(new \RuntimeException('QA storage unavailable.'));
        $db->expects(self::never())->method('beginTransaction');
        $db->expects(self::never())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $this->expectException(\RuntimeException::class);
        AuthAuditFixture::service($db, new MockClock())->critical(Code::TOTP_ENROLLED, '1');
    }

    public function testTierTwoFailureLogsOnlyCanonicalCodeAndNeverRetries(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(false);
        $db->expects(self::once())->method('executeStatement')->willThrowException(new \RuntimeException('secret exception canary'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('ops.durable_audit_unavailable', ['event_code' => 'LOGIN_FAILED']);
        $stack = new RequestStack(); $stack->push(Request::create('/login', 'POST'));
        $audit = AuthAuditFixture::service($db, new MockClock(), $stack, $logger);
        $audit->diagnostic(Code::LOGIN_FAILED, reason: OpsAuditReason::INVALID_CREDENTIALS);
        $audit->diagnostic(Code::LOGIN_FAILED, reason: OpsAuditReason::INVALID_CREDENTIALS);
    }

    public function testDedicatedReplaySuppressesGenericMfaFailureEvenWhenAppendFails(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(false);
        $db->expects(self::once())->method('executeStatement')->willThrowException(new \RuntimeException());
        $stack = new RequestStack(); $request = Request::create('/mfa/check', 'POST'); $stack->push($request);
        $audit = AuthAuditFixture::service($db, new MockClock(), $stack);
        $audit->replayRejected('1');
        $observer = new OpsAuthenticationAuditSubscriber($audit, new OpsMfaSessionState());
        $user = IdentityFixture::user();
        $observer->onFailure(new TwoFactorAuthenticationEvent($request, new PostAuthenticationToken($user, 'main', $user->getRoles())));
        self::assertTrue($audit->replayDelivered($request));
    }
}
