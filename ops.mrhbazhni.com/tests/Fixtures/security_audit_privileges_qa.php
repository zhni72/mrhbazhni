<?php

declare(strict_types=1);

use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\DriverManager;

require dirname(__DIR__).'/bootstrap.php';
RecoveryBatchFixture::assertIsolated();
$password = (string) getenv('OPS_AUDIT_QA_ADMIN_PASSWORD');
if (!preg_match('/\A[a-f0-9]{32}\z/D', $password)) throw new LogicException('Invalid owned QA admin scope.');
$p = parse_url((string) getenv('OPS_DATABASE_URL'));
parse_str($p['query'] ?? '', $query);
$admin = DriverManager::getConnection([
    'driver' => 'pdo_mysql', 'host' => $p['host'], 'dbname' => 'mrhbazhni_ops_c4b_test',
    'user' => 'root', 'password' => $password, 'serverVersion' => $query['serverVersion'],
]);
$database = 'mrhbazhni_ops_c4b_test';
// Fail rather than repairing pre-existing broad grants or inherited role access.
$existing = $admin->fetchFirstColumn("SHOW GRANTS FOR 'ops_runtime'@'%'");
if (count($existing) !== 1 || !str_starts_with($existing[0], 'GRANT USAGE ON *.* TO ')) {
    throw new LogicException('Runtime QA identity must start with USAGE only.');
}
$tables = ['ops_users', 'ops_mfa_totp', 'ops_mfa_totp_replays', 'ops_mfa_recovery_codes',
    'ops_mfa_recovery_batches', 'ops_mfa_recovery_active_batches', 'ops_mfa_totp_replacements',
    'ops_identity_bootstrap', 'ops_permissions', 'ops_roles', 'ops_role_permissions', 'ops_user_roles', 'ops_rbac_bootstrap'];
$actual = $admin->fetchFirstColumn('SHOW TABLES');
sort($actual);
$expected = [...$tables, 'ops_security_audit_events'];
sort($expected);
if ($actual !== $expected) throw new LogicException('Unexpected isolated schema.');
foreach ($tables as $table) {
    $admin->executeStatement("GRANT SELECT, INSERT, UPDATE, DELETE ON $database.$table TO 'ops_runtime'@'%'");
}
$admin->executeStatement("GRANT INSERT ON $database.ops_security_audit_events TO 'ops_runtime'@'%'");
$runtime = App\Tests\Fixtures\RbacMutationFixture::db();
$grants = $runtime->fetchFirstColumn('SHOW GRANTS');
foreach ($grants as $grant) {
    $grant = preg_replace('/ IDENTIFIED .*$/', '', $grant);
    if (str_contains($grant, 'WITH GRANT OPTION')) throw new LogicException('Runtime delegation not allowed.');
    if (str_contains($grant, 'ON *.*') && !str_starts_with($grant, 'GRANT USAGE ')) throw new LogicException('Broad global runtime grant.');
    if (preg_match('/ON .?mrhbazhni_ops_c4b_test.?\.\*/', $grant)) throw new LogicException('Broad schema runtime grant.');
    echo 'SANITIZED_RUNTIME_GRANT='.$grant.PHP_EOL;
}
echo "RUNTIME_BROAD_PRIVILEGE_BYPASS=NO\nRUNTIME_TABLE_PRIVILEGES_PROVISIONED=YES\n";

