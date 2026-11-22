<?php

declare(strict_types=1);

use App\Security\Identity\OpsUserRepository;
use App\Security\Session\OpsSessionLifetimeGuard;
use App\Tests\Fixtures\{RbacMutationFixture, RecoveryQaConnection};

require dirname(__DIR__).'/bootstrap.php';

try {
    if ($argc !== 6 || !in_array($argv[1], ['assign', 'revoke'], true) || !in_array($argv[5], ['normal', 'expire'], true)) exit(11);
    $db = RbacMutationFixture::db(true);
    $actor = (new OpsUserRepository($db))->findById($argv[2]);
    if ($actor === null || !$db instanceof RecoveryQaConnection) exit(12);
    [$service, $mfa, $clock] = RbacMutationFixture::context($db, $actor);
    if (!$mfa->isSatisfied()) exit(13);
    if ($argv[5] === 'expire') {
        $db->afterReplacementIo = static function (string $sql) use ($clock): void {
            if ($sql === RbacMutationFixture::LOCK_SQL) $clock->sleep(OpsSessionLifetimeGuard::IDLE_SECONDS);
        };
    }
    try {
        $changed = $argv[1] === 'assign' ? $service->assignRole($argv[3], $argv[4]) : $service->revokeRole($argv[3], $argv[4]);
        echo $changed ? "CHANGED\n" : "NOOP\n";
    } catch (\RuntimeException $refused) {
        if ($refused->getMessage() !== 'RBAC operation refused.' || $refused->getPrevious() !== null) exit(14);
        echo "REFUSED\n";
    }
} catch (\Throwable) {
    fwrite(STDERR, "RBAC QA worker failed.\n");
    exit(15);
}
