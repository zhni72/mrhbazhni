<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsEncryptedMfaSecret, OpsMfaSecretCipher, OpsRecoveryCodeRepository, OpsSchebPersister, OpsTotpRepository, OpsTotpStatus, OpsTotpVerificationFactory};
use Doctrine\DBAL\{Connection, Exception\DriverException, Exception\UniqueConstraintViolationException};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class MfaPersistenceTest extends KernelTestCase
{
    private ?Connection $db = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        $host = getenv('OPS_DB_QA_HOST');
        $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        if (!is_string($host) || !preg_match('/^mrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+$/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') throw new \LogicException('Refusing non-isolated MFA QA target.');
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testSchemaHasOnlyEncryptedOrHashedMaterialAndRestrictiveForeignKeys(): void
    {
        $columns = $this->db->fetchAllAssociative('SELECT COLUMN_NAME, COLUMN_TYPE, DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['ops_mfa_totp']);
        $byName = array_column($columns, null, 'COLUMN_NAME');
        self::assertCount(9, $columns);
        self::assertStringContainsString('blob', $byName['secret_ciphertext']['COLUMN_TYPE']);
        self::assertSame('binary(24)', $byName['secret_nonce']['COLUMN_TYPE']);
        self::assertSame(6, (int) $byName['created_at']['DATETIME_PRECISION']);
        self::assertSame(6, (int) $byName['confirmed_at']['DATETIME_PRECISION']);
        $recovery = $this->db->fetchFirstColumn('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', ['ops_mfa_recovery_codes']);
        self::assertSame(['id', 'ops_user_id', 'batch_id', 'code_hash', 'created_at', 'used_at', 'lookup_fingerprint', 'lookup_key_version'], $recovery);
        $foreign = $this->db->fetchAllAssociative("SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('ops_mfa_totp', 'ops_mfa_recovery_codes') ORDER BY CONSTRAINT_NAME");
        self::assertCount(3, $foreign); // C4C3C1 adds the recovery-code batch/owner FK.
        foreach ($foreign as $row) { self::assertSame('RESTRICT', $row['DELETE_RULE']); self::assertSame('RESTRICT', $row['UPDATE_RULE']); }
        foreach (['ops_mfa_totp', 'ops_mfa_recovery_codes'] as $table) {
            $ddl = $this->db->fetchAssociative('SHOW CREATE TABLE '.$table)['Create Table'];
            self::assertStringNotContainsString('enum(', strtolower($ddl));
        }
    }

    public function testEncryptedRepositoryRoundTripCasPersisterAndRevocation(): void
    {
        $id = $this->user();
        $repository = new OpsTotpRepository($this->db);
        $key = base64_encode(random_bytes(32));
        $cipher = new OpsMfaSecretCipher($key);
        $seed = 'JBSWY3DPEHPK3PXP';
        $at = new \DateTimeImmutable('2026-11-06T14:15:16.123456+02:00');
        self::assertNull($repository->findByUserId($id));
        $sealed = $cipher->encrypt($id, $seed);
        $enrollmentId = $repository->savePending($id, $sealed, $at);
        $row = $repository->findByUserId($id);
        self::assertSame($enrollmentId, $row->id);
        self::assertSame(OpsTotpStatus::PENDING, $row->status);
        self::assertNull($row->confirmedAt);
        self::assertSame('12:15:16.123456', $row->createdAt->format('H:i:s.u'));
        self::assertSame('UTC', $row->createdAt->getTimezone()->getName());
        self::assertTrue($cipher->decrypt($id, $row->secret) === $seed);
        self::assertFalse(str_contains($row->secret->ciphertext, $seed));
        try { $repository->savePending($id, $sealed, $at); self::fail('Unique owner required.'); }
        catch (UniqueConstraintViolationException) { self::assertTrue(true); }
        self::assertFalse($repository->activateVerified($id, $cipher->encrypt($id, $seed), $at));
        $bad = $row->secret->ciphertext; $bad[0] = chr(ord($bad[0]) ^ 1);
        foreach ([new OpsEncryptedMfaSecret($bad, $row->secret->nonce, 1)] as $tampered) {
            try { $cipher->decrypt($id, $tampered); self::fail('Tamper must fail.'); }
            catch (\RuntimeException) { self::assertTrue(true); }
        }
        try { (new OpsMfaSecretCipher(base64_encode(random_bytes(32))))->decrypt($id, $row->secret); self::fail('Wrong key must fail.'); }
        catch (\RuntimeException) { self::assertTrue(true); }
        $user = (new OpsUserRepository($this->db))->findById($id);
        $factory = new OpsTotpVerificationFactory($repository, $cipher);
        $identity = $factory->forVerification($user);
        $staleIdentity = $factory->forVerification($user);
        $clock = new MockClock('2026-11-06T12:16:00.654321Z');
        $persister = new OpsSchebPersister($repository, $clock, $this->db, \App\Tests\Fixtures\AuthAuditFixture::service($this->db, $clock));
        $persister->persist($identity); // Unstaged means no mutation.
        self::assertSame(OpsTotpStatus::PENDING, $repository->findByUserId($id)->status);
        $identity->stageActivationAfterVerification();
        $persister->persist($identity);
        self::assertNull($identity->stagedActivation());
        $persister->persist($identity); // Idempotent acknowledgement.
        self::assertSame(OpsTotpStatus::ACTIVE, $repository->findByUserId($id)->status);
        self::assertSame('654321', $repository->findByUserId($id)->confirmedAt->format('u'));
        $staleIdentity->stageActivationAfterVerification();
        try { $persister->persist($staleIdentity); self::fail('Stale activation must not persist.'); }
        catch (\RuntimeException) { self::assertTrue(true); }
        self::assertTrue($factory->forVerification($user)->isTotpAuthenticationEnabled());
        self::assertFalse($repository->activateVerified($id, $sealed, $at));
        self::assertTrue($repository->revoke($id, $at));
        self::assertFalse($repository->revoke($id, $at));
        self::assertNull($factory->forVerification($user));
        try { $this->db->delete('ops_users', ['id' => $id]); self::fail('Security evidence must restrict deletion.'); }
        catch (DriverException) { self::assertTrue(true); }
        try { $persister->persist(new \stdClass()); self::fail('No generic object persistence.'); }
        catch (\InvalidArgumentException) { self::assertTrue(true); }
    }

    #[DataProvider('invalidStatuses')]
    public function testStatusConstraintRejectsAliases(string $status): void
    {
        $id = $this->user();
        $this->pending($id);
        $this->expectException(DriverException::class);
        $this->db->executeStatement('UPDATE ops_mfa_totp SET status = ? WHERE ops_user_id = ?', [$status, $id]);
    }

    public static function invalidStatuses(): iterable
    {
        foreach (['', 'UNKNOWN', 'pending', 'ACTIVE ', ' REVOKED', 'REVOKED '] as $status) yield [$status];
    }

    public function testKeyVersionAndForeignOwnerConstraints(): void
    {
        $id = $this->user(); $this->pending($id);
        try { $this->db->executeStatement('UPDATE ops_mfa_totp SET secret_key_version = ? WHERE ops_user_id = ?', [0, $id]); self::fail('Version zero prohibited.'); }
        catch (DriverException) { self::assertTrue(true); }
        try { $this->pending('18446744073709551615'); self::fail('Unknown owner prohibited.'); }
        catch (DriverException) { self::assertTrue(true); }
    }

    public function testRecoveryHashesAndExactlyOnceConsumption(): void
    {
        $id = $this->user();
        $hasher = self::getContainer()->get('test.ops_recovery_hasher');
        $repository = self::getContainer()->get('test.ops_recovery_repository');
        $at = new \DateTimeImmutable('2026-11-06T12:00:00.123456Z');
        $code = 'synthetic-qa-not-a-real-recovery-code';
        $hash = $hasher->hash($code);
        self::assertTrue($hasher->isHash($hash));
        self::assertFalse(str_contains($hash, $code));
        self::assertFalse($hasher->verify($code.'x', $hash));
        $repository->saveHashes($id, str_repeat('a', 32), [$hash], $at);
        self::assertTrue($this->db->fetchOne('SELECT code_hash FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]) === $hash);
        self::assertFalse($repository->verifyAndConsume($id, 'incorrect', $at));
        self::assertTrue($repository->verifyAndConsume($id, $code, $at));
        self::assertFalse($repository->verifyAndConsume($id, $code, $at));
        self::assertSame('2026-11-06 12:00:00.123456', $this->db->fetchOne('SELECT used_at FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]));
        $this->expectException(UniqueConstraintViolationException::class);
        $repository->saveHashes($id, str_repeat('b', 32), [$hash], $at);
    }

    public function testConcurrentRecoveryConsumersHaveOnlyOneWinner(): void
    {
        // This one committed fixture is visible to both isolated worker processes.
        $this->db->rollBack();
        $id = $this->user();
        $hasher = self::getContainer()->get('test.ops_recovery_hasher');
        $repository = self::getContainer()->get('test.ops_recovery_repository');
        $code = 'synthetic-concurrent-qa-only';
        $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        $workers = [];
        try {
            $repository->saveHashes($id, str_repeat('c', 32), [$hasher->hash($code)], $at);
            $script = <<<'PHP'
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$kernel = new App\Kernel('test', false); $kernel->boot();
$repo = $kernel->getContainer()->get('test.ops_recovery_repository');
echo $repo->verifyAndConsume($input['id'], $input['code'], new DateTimeImmutable('2026-11-06T12:00:00Z')) ? '1' : '0';
$kernel->shutdown();
PHP;
            for ($i = 0; $i < 2; ++$i) {
                $process = proc_open([PHP_BINARY, '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
                if (!is_resource($process)) throw new \RuntimeException('Could not start isolated QA worker.');
                fwrite($pipes[0], json_encode(['id' => $id, 'code' => $code], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
                $workers[] = [$process, $pipes];
            }
            $wins = 0;
            foreach ($workers as [$process, $pipes]) {
                $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                self::assertSame(0, proc_close($process), 'Isolated worker failed: '.$error);
                self::assertContains($out, ['0', '1']); $wins += (int) $out;
            }
            $workers = [];
            self::assertSame(1, $wins);
        } finally {
            foreach ($workers as [$process, $pipes]) { if (is_resource($process)) { proc_terminate($process); proc_close($process); } }
            $this->db->executeStatement('DELETE FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]);
            $this->db->executeStatement('DELETE FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$id]);
            $this->db->executeStatement('DELETE FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$id]);
            $this->db->executeStatement('DELETE FROM ops_users WHERE id = ?', [$id]);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]));
    }

    private function pending(string $id): void
    {
        $cipher = new OpsMfaSecretCipher(base64_encode(random_bytes(32)));
        (new OpsTotpRepository($this->db))->savePending($id, $cipher->encrypt($id, 'SYNTHETICSEED'), new \DateTimeImmutable('2026-11-06T12:00:00Z'));
    }

    private function user(): string
    {
        $email = 'c3a-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email,
            'password_hash' => password_hash('synthetic qa only', PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Rollback MFA QA',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
        return $this->db->lastInsertId();
    }
}
