<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Security\Audit\{OpsAuthenticationAudit, OpsSecurityAuditWriter};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\{LoggerInterface, NullLogger};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

final class AuthAuditFixture
{
    public static function service(Connection $db, ClockInterface $clock, ?RequestStack $requests = null, ?LoggerInterface $logger = null): OpsAuthenticationAudit
    {
        return new OpsAuthenticationAudit($db, new OpsSecurityAuditWriter($db, $clock), $requests ?? new RequestStack(), $logger ?? new NullLogger());
    }

    /** Pure replay units do not assert diagnostics; no SQL or real DB is involved. */
    public static function memoryDiagnostic(): OpsAuthenticationAudit
    {
        $db = new class extends Connection {
            public function __construct() { parent::__construct([], new \Doctrine\DBAL\Driver\PDO\MySQL\Driver()); }
            public function isTransactionActive(): bool { return false; }
            public function executeStatement(string $sql, array $params = [], array $types = []): int|string { return 1; }
        };
        return self::service($db, new MockClock());
    }

    public static function cleanup(): void
    {
        RecoveryBatchFixture::assertIsolated();
        $admin = SecurityAuditFixture::admin();
        try { $admin->executeStatement('DELETE FROM ops_security_audit_events'); }
        finally { $admin->close(); }
    }

    public static function migrate(Connection $admin, string $direction): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261120000200.php';
        $migration = new \DoctrineMigrations\Version20261120000200($admin, new NullLogger());
        $migration->$direction(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $admin->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
    }
}
