<?php

declare(strict_types=1);

use App\Security\Audit\{OpsAuditEventCode, OpsSecurityAuditWriter};
use App\Tests\Fixtures\{RbacMutationFixture, SecurityAuditFixture};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__).'/bootstrap.php';

try {
    if ($argc !== 2) exit(10);
    $db = RbacMutationFixture::db();
    $op = SecurityAuditFixture::parentOperation($argv[1]);
    $event = SecurityAuditFixture::event(OpsAuditEventCode::ROLE_ASSIGNED, $op);
    echo 'READY '.$db->fetchOne('SELECT CONNECTION_ID()')."\n";
    flush();
    if (trim((string) fgets(STDIN)) !== 'GO') exit(11);
    try {
        (new OpsSecurityAuditWriter($db, new MockClock('2026-11-20T12:34:56.123456Z')))->write($event);
        echo "INSERTED\n";
    } catch (UniqueConstraintViolationException) {
        echo "DUPLICATE\n";
    }
} catch (\Throwable) {
    fwrite(STDERR, "Isolated audit worker failed.\n");
    exit(12);
}
