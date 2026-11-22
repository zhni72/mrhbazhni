<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Audit\{OpsAuditEventCode as Code, OpsAuditId, OpsAuditOutcome as Outcome, OpsAuditRole as Role, OpsAuditReason as Reason, OpsAuditSourceChannel as Channel, OpsAuditSourceComponent as Component, OpsSecurityAuditEvent as Event, OpsSecurityAuditWriter};
use App\Tests\Fixtures\SecurityAuditFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SecurityAuditEventTest extends TestCase
{
    public function testClosedCatalogAndServerGeneratedIdentifiers(): void
    {
        self::assertCount(22, Code::cases());
        self::assertCount(3, Outcome::cases());
        self::assertCount(3, Channel::cases());
        foreach (Code::cases() as $code) self::assertSame($code, SecurityAuditFixture::event($code)->code);
        $ids = [];
        for ($i = 0; $i < 64; ++$i) {
            $id = OpsAuditId::generate();
            self::assertSame(16, strlen($id->bytes()));
            self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $id->toString());
            $ids[] = $id->bytes();
        }
        self::assertCount(64, array_unique($ids));
        self::assertTrue((new \ReflectionClass(Event::class))->isReadOnly());
        self::assertTrue((new \ReflectionClass(OpsAuditId::class))->getConstructor()->isPrivate());
    }

    public static function invalidCombinations(): iterable
    {
        $valid = [Code::ROLE_ASSIGNED, Outcome::SUCCESS, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR, null, 1, 2];
        foreach ([
            'failed outcome' => [1, Outcome::FAILED], 'denied outcome' => [1, Outcome::DENIED],
            'wrong component' => [3, Component::RBAC_BOOTSTRAP], 'missing actor' => [4, null],
            'missing target' => [5, null], 'zero target' => [5, '0'], 'nonnumeric actor' => [4, 'secret-canary'],
            'overflow target' => [5, '18446744073709551616'], 'missing role' => [6, null],
            'success with reason' => [7, Reason::STORAGE_FAILURE], 'missing version' => [8, null],
            'zero version' => [8, 0], 'version unchanged' => [9, 1], 'version overflow' => [9, 4294967296],
            'version skipped' => [9, 3],
        ] as $label => [$offset, $value]) {
            $args = $valid; $args[$offset] = $value;
            yield $label => [$args];
        }
        yield 'self assign' => [[Code::ROLE_ASSIGNED, Outcome::SUCCESS, Channel::HTTP, Component::RBAC_MUTATION, '1', '1', Role::AUDITOR, null, 1, 2]];
        yield 'bootstrap HTTP' => [[Code::RBAC_BOOTSTRAP_SUCCEEDED, Outcome::SUCCESS, Channel::HTTP, Component::RBAC_BOOTSTRAP, null, '1', Role::SECURITY_ADMIN, null, 1, 2]];
        yield 'bootstrap wrong role' => [[Code::RBAC_BOOTSTRAP_SUCCEEDED, Outcome::SUCCESS, Channel::CLI, Component::RBAC_BOOTSTRAP, null, '1', Role::AUDITOR, null, 1, 2]];
        yield 'identity actor' => [[Code::IDENTITY_BOOTSTRAP_SUCCEEDED, Outcome::SUCCESS, Channel::CLI, Component::IDENTITY_BOOTSTRAP, '1', '2', null, null, null, 1]];
        yield 'identity role' => [[Code::IDENTITY_BOOTSTRAP_SUCCEEDED, Outcome::SUCCESS, Channel::CLI, Component::IDENTITY_BOOTSTRAP, null, '2', Role::AUDITOR, null, null, 1]];
        yield 'identity version' => [[Code::IDENTITY_BOOTSTRAP_SUCCEEDED, Outcome::SUCCESS, Channel::CLI, Component::IDENTITY_BOOTSTRAP, null, '2', null, null, null, 2]];
        yield 'denial success' => [[Code::ROLE_ASSIGN_DENIED, Outcome::SUCCESS, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR]];
        yield 'denial missing reason' => [[Code::ROLE_REVOKE_DENIED, Outcome::DENIED, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR]];
        yield 'denial version' => [[Code::ROLE_ASSIGN_DENIED, Outcome::DENIED, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR, Reason::ACTOR_NOT_AUTHORIZED, 1, 2]];
        yield 'unknown role with role' => [[Code::ROLE_ASSIGN_DENIED, Outcome::DENIED, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR, Reason::UNKNOWN_ROLE]];
        yield 'last admin wrong role' => [[Code::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED, Outcome::DENIED, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::AUDITOR, Reason::LAST_SECURITY_ADMIN]];
        yield 'last admin wrong reason' => [[Code::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED, Outcome::DENIED, Channel::HTTP, Component::RBAC_MUTATION, '1', '2', Role::SECURITY_ADMIN, Reason::UNKNOWN_ROLE]];
    }

    #[DataProvider('invalidCombinations')]
    public function testIncoherentEventsAreRejected(array $arguments): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Event(OpsAuditId::generate(), ...$arguments);
    }

    public function testCanariesHaveNoSupportedFreeTextField(): void
    {
        $canaries = ['Canary-password-!892', '654321', 'RECOVERY-CANARY-ABCD', 'session=canary-secret'];
        foreach ($canaries as $secret) {
            foreach ([Code::class, Outcome::class, Channel::class, Component::class, Role::class, Reason::class] as $type) {
                self::assertNull($type::tryFrom($secret));
            }
            try {
                new Event(OpsAuditId::generate(), $secret, Outcome::SUCCESS, Channel::CLI, Component::IDENTITY_BOOTSTRAP);
                self::fail('Noncanonical code accepted.');
            } catch (\TypeError) { self::addToAssertionCount(1); }
            try {
                new Event(OpsAuditId::generate(), Code::ROLE_ASSIGNED, Outcome::SUCCESS, Channel::HTTP, Component::RBAC_MUTATION,
                    $secret, '2', Role::AUDITOR, null, 1, 2);
                // A numeric TOTP-like value can be a legitimate historical user ID.
                self::assertSame('654321', $secret);
            } catch (\InvalidArgumentException) { self::addToAssertionCount(1); }
        }
        self::assertSame(['operationId', 'code', 'outcome', 'channel', 'component', 'actorUserId', 'targetUserId', 'role', 'reason', 'securityVersionBefore', 'securityVersionAfter'],
            array_map(static fn (\ReflectionParameter $p) => $p->name, (new \ReflectionMethod(Event::class, '__construct'))->getParameters()));
    }

    public function testWriterPropagatesFailureWithoutOwningTransactionsOrRetrying(): void
    {
        $db = $this->createMock(Connection::class);
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) $db->expects(self::never())->method($method);
        $failure = new \RuntimeException('Synthetic audit storage failure.');
        $db->expects(self::once())->method('executeStatement')->willThrowException($failure);
        $writer = new OpsSecurityAuditWriter($db, new MockClock('2026-11-20T12:34:56.123456Z'));
        try {
            $writer->write(SecurityAuditFixture::event(Code::ROLE_ASSIGNED));
            self::fail('Writer swallowed failure.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }
}
