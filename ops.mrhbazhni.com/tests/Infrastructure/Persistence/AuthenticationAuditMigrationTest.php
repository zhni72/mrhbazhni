<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Audit\{OpsAuditEventCode as Code, OpsSecurityAuditWriter};
use App\Tests\Fixtures\{AuthAuditFixture, RbacMutationFixture, SecurityAuditFixture};
use Doctrine\DBAL\{Connection, Exception\DriverException};
use Doctrine\Migrations\Exception\AbortMigration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AuthenticationAuditMigrationTest extends TestCase
{
    private Connection $admin;
    private Connection $runtime;
    private OpsSecurityAuditWriter $writer;

    protected function setUp(): void
    {
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        $this->admin = SecurityAuditFixture::admin();
        $this->runtime = RbacMutationFixture::db();
        $this->writer = new OpsSecurityAuditWriter($this->runtime, new MockClock());
        self::assertSame(0, (int) $this->admin->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events'));
    }

    protected function tearDown(): void
    {
        if (!isset($this->admin)) return;
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        // A failed assertion must not leave later QA on the narrow historical checks.
        $ddl = $this->admin->fetchAssociative('SHOW CREATE TABLE ops_security_audit_events')['Create Table'];
        if (!str_contains($ddl, 'LOGIN_PRIMARY_SUCCEEDED')) AuthAuditFixture::migrate($this->admin, 'up');
        $this->runtime->close(); $this->admin->close();
    }

    public function testAdditiveUpDownUpPreservesIndexesAndHistoricalRows(): void
    {
        $before = $this->indexes();
        $this->writer->write(SecurityAuditFixture::event(Code::ROLE_ASSIGNED));
        AuthAuditFixture::migrate($this->admin, 'down');
        self::assertSame($before, $this->indexes());
        self::assertSame(1, (int) $this->admin->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events'));
        try { $this->writer->write(SecurityAuditFixture::event(Code::LOGIN_FAILED)); self::fail('Historical check accepted extended code.'); }
        catch (DriverException) { self::addToAssertionCount(1); }
        AuthAuditFixture::migrate($this->admin, 'up');
        self::assertSame($before, $this->indexes());
        foreach (Code::cases() as $code) $this->writer->write(SecurityAuditFixture::event($code));
        self::assertSame(23, (int) $this->admin->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events'));
    }

    public function testDowngradeNeverErasesExtendedHistoryOrWeakensItsChecks(): void
    {
        $this->writer->write(SecurityAuditFixture::event(Code::RECOVERY_AUTH_FAILED));
        $ddl = $this->admin->fetchAssociative('SHOW CREATE TABLE ops_security_audit_events')['Create Table'];
        try { AuthAuditFixture::migrate($this->admin, 'down'); self::fail('Extended history was narrowed.'); }
        catch (AbortMigration) { self::addToAssertionCount(1); }
        self::assertSame($ddl, $this->admin->fetchAssociative('SHOW CREATE TABLE ops_security_audit_events')['Create Table']);
        self::assertSame(1, (int) $this->admin->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events'));
    }

    private function indexes(): array
    {
        return $this->admin->fetchAllAssociative('SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?
            ORDER BY INDEX_NAME, SEQ_IN_INDEX', ['ops_security_audit_events']);
    }
}
