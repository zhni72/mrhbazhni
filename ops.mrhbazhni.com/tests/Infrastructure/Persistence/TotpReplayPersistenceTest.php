<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Mfa\{OpsTotpCodeInput, OpsTotpReplayClaim, OpsTotpReplayFingerprinter, OpsTotpReplayRepository};
use App\Tests\Security\MfaReplayFixture;
use Doctrine\DBAL\{Connection, Exception\DriverException};
use PHPUnit\Framework\Attributes\DataProvider;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class TotpReplayPersistenceTest extends KernelTestCase
{
    private ?Connection $db = null;
    private array $ownedUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local opt-in only.');
        $host = getenv('OPS_DB_QA_HOST');
        $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        if (!is_string($host) || !preg_match('/^mrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+$/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') throw new \LogicException('Refusing non-isolated replay QA target.');
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        // Ledger claims must commit, so these owned fixtures use explicit teardown.
        self::assertFalse($this->db->isTransactionActive());
        self::assertTrue($this->db->isAutoCommit());
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            foreach ($this->ownedUsers as $id) {
                $this->db->executeStatement('DELETE FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]);
                $this->db->executeStatement('DELETE FROM ops_users WHERE id = ?', [$id]);
            }
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testReplaySchemaIndexesCollationAndConstraints(): void
    {
        $rows = $this->db->fetchAllAssociative("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ops_mfa_totp_replays' ORDER BY ORDINAL_POSITION");
        self::assertSame(['id', 'ops_user_id', 'code_fingerprint', 'key_version', 'used_at', 'expires_at'], array_column($rows, 'COLUMN_NAME'));
        $columns = array_column($rows, null, 'COLUMN_NAME');
        self::assertSame('binary(32)', $columns['code_fingerprint']['COLUMN_TYPE']);
        foreach ($rows as $row) self::assertSame('NO', $row['IS_NULLABLE']);
        self::assertSame(6, (int) $columns['used_at']['DATETIME_PRECISION']);
        self::assertSame(6, (int) $columns['expires_at']['DATETIME_PRECISION']);
        $table = $this->db->fetchAssociative("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ops_mfa_totp_replays'");
        self::assertSame('InnoDB', $table['ENGINE']); self::assertSame('utf8mb4_bin', $table['TABLE_COLLATION']);
        $unique = $this->db->fetchAllAssociative("SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ops_mfa_totp_replays' AND INDEX_NAME = 'uniq_ops_mfa_totp_replay_user_code' ORDER BY SEQ_IN_INDEX");
        self::assertSame(['ops_user_id', 'code_fingerprint'], array_column($unique, 'COLUMN_NAME'));
        foreach ($unique as $row) self::assertSame(0, (int) $row['NON_UNIQUE']);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ops_mfa_totp_replays' AND INDEX_NAME = 'idx_ops_mfa_totp_replay_expiry'"));
        $fk = $this->db->fetchAssociative("SELECT DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_ops_mfa_totp_replay_user'");
        self::assertSame(['DELETE_RULE' => 'RESTRICT', 'UPDATE_RULE' => 'RESTRICT'], $fk);
        $ddl = strtolower($this->db->fetchAssociative('SHOW CREATE TABLE ops_mfa_totp_replays')['Create Table']);
        self::assertStringNotContainsString('enum(', $ddl);
        self::assertStringContainsString('chk_ops_mfa_totp_replay_version', $ddl);
        self::assertStringContainsString('chk_ops_mfa_totp_replay_expiry', $ddl);
    }

    public function testExactReplayBeforeExpiryAndSameCodeAfterExpiry(): void
    {
        $id = $this->user(); $clock = new MockClock('2026-11-06T14:15:16.123456+02:00'); $at = $clock->now();
        $fp = $this->fingerprinter()->fingerprint($id, '123456');
        $repository = $this->repository();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repository->claim($id, $fp, $at, $at->modify('+120 seconds')));
        self::assertSame(OpsTotpReplayClaim::REUSED, $repository->claim($id, $fp, $at, $at->modify('+120 seconds')));
        $row = $this->db->fetchAssociative('SELECT code_fingerprint, key_version, used_at, expires_at FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]);
        self::assertSame(32, strlen($row['code_fingerprint']));
        self::assertFalse(str_contains($row['code_fingerprint'], '123456'));
        self::assertSame(1, (int) $row['key_version']);
        self::assertSame('2026-11-06 12:15:16.123456', $row['used_at']);
        self::assertSame('2026-11-06 12:17:16.123456', $row['expires_at']);
        foreach (['UPDATE ops_mfa_totp_replays SET key_version = 0 WHERE ops_user_id = ?',
            'UPDATE ops_mfa_totp_replays SET expires_at = used_at WHERE ops_user_id = ?'] as $sql) {
            try { $this->db->executeStatement($sql, [$id]); self::fail('Invalid ledger state must fail.'); }
            catch (DriverException) { self::assertTrue(true); }
        }
        try { $this->db->executeStatement('DELETE FROM ops_users WHERE id = ?', [$id]); self::fail('FK must restrict removal.'); }
        catch (DriverException) { self::assertTrue(true); }
        $clock->modify('+121 seconds'); $fresh = $clock->now();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repository->claim($id, $fp, $fresh, $fresh->modify('+120 seconds')));
        self::assertSame(OpsTotpReplayClaim::REUSED, $repository->claim($id, $fp, $fresh, $fresh->modify('+120 seconds')));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]));
        self::assertSame('2026-11-06 12:17:17.123456', $this->db->fetchOne('SELECT used_at FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]));
    }

    #[DataProvider('expiryBoundaries')]
    public function testExactExpiryBoundaryUsesInjectedUtcMicroseconds(string $offset, OpsTotpReplayClaim $expected): void
    {
        $id = $this->user(); $clock = new MockClock('2026-11-06T14:15:16.123456+02:00');
        $fp = $this->fingerprinter()->fingerprint($id, '123456'); $at = $clock->now();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $this->repository()->claim($id, $fp, $at, $at->modify('+120 seconds')));
        $clock->modify('+120 seconds'); $clock->modify($offset); $now = $clock->now();
        self::assertSame($expected, $this->repository()->claim($id, $fp, $now, $now->modify('+120 seconds')));
        self::assertSame(OpsTotpReplayClaim::REUSED, $this->repository()->claim($id, $fp, $now, $now->modify('+120 seconds')));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]));
    }

    public static function expiryBoundaries(): iterable
    {
        yield 'one-microsecond-before' => ['-1 microsecond', OpsTotpReplayClaim::REUSED];
        yield 'exactly-at-expiry' => ['+0 microseconds', OpsTotpReplayClaim::SUCCESS];
        yield 'one-microsecond-after' => ['+1 microsecond', OpsTotpReplayClaim::SUCCESS];
    }

    public function testScopedReclamationPreservesOtherUsersDigestsAndActiveRows(): void
    {
        $one = $this->user(); $two = $this->user(); $fpService = $this->fingerprinter();
        $fp = $fpService->fingerprint($one, '123456'); $other = $fpService->fingerprint($one, '654321');
        $active = $fpService->fingerprint($one, '987654'); $clock = new MockClock('2026-11-06T12:00:00.123456Z');
        $old = $clock->now(); $expiry = $old->modify('+120 seconds'); $repo = $this->repository();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($one, $fp, $old, $expiry));
        $oldId = $this->db->lastInsertId();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($one, $other, $old, $expiry));
        $untouched = [$this->db->lastInsertId()];
        // Identical bytes under another user exercise the user-ID predicate itself.
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($two, $fp, $old, $expiry));
        $untouched[] = $this->db->lastInsertId();
        $clock->modify('+121 seconds'); $now = $clock->now();
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($one, $active, $now, $now->modify('+120 seconds')));
        $untouched[] = $this->db->lastInsertId();
        $sql = 'SELECT id, ops_user_id, code_fingerprint, used_at, expires_at FROM ops_mfa_totp_replays WHERE id IN (?, ?, ?) ORDER BY id';
        $before = $this->db->fetchAllAssociative($sql, $untouched);
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($one, $fp, $now, $now->modify('+120 seconds')));
        $freshId = $this->db->lastInsertId();
        self::assertNotSame($oldId, $freshId);
        self::assertTrue($before === $this->db->fetchAllAssociative($sql, $untouched));
        self::assertSame(4, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id IN (?, ?)', [$one, $two]));
        self::assertSame(OpsTotpReplayClaim::REUSED, $repo->claim($one, $active, $now, $now->modify('+120 seconds')));
        self::assertSame(OpsTotpReplayClaim::SUCCESS, $repo->claim($two, $fp, $now, $now->modify('+120 seconds')));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE id = ?', [$freshId]));
    }

    public function testDifferentUserScopeAcceptsSameValidNumericTotpIndependently(): void
    {
        $one = $this->user(); $two = $this->user();
        $p = MfaReplayFixture::pipeline($this->repository());
        $first = MfaReplayFixture::identity($one); $second = MfaReplayFixture::identity($two);
        $code = $p['factory']->createTotpForUser($first)->now();
        self::assertTrue($code === $p['factory']->createTotpForUser($second)->now());
        self::assertTrue($p['authenticator']->checkCode($first, $code));
        self::assertTrue($p['authenticator']->checkCode($second, $code));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id IN (?, ?)', [$one, $two]));
        $this->expectException(InvalidTwoFactorCodeException::class);
        $p['authenticator']->checkCode($first, $code);
    }

    public function testForeignUserFailureIsInfrastructureFailureNotReuse(): void
    {
        $id = '18446744073709551615'; $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        self::assertSame(OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE,
            $this->repository()->claim($id, $this->fingerprinter()->fingerprint($id, '123456'), $at, $at->modify('+120 seconds')));
    }

    #[DataProvider('concurrentHistories')]
    public function testConcurrentDoubleSubmitBarrierAfterCryptoBeforeClaim(string $history): void
    {
        $id = $this->user(); $key = base64_encode(random_bytes(32)); $workers = [];
        $p = MfaReplayFixture::pipeline($this->repository(), new OpsTotpReplayFingerprinter($key, new OpsTotpCodeInput()));
        $user = MfaReplayFixture::identity($id); $code = $p['factory']->createTotpForUser($user)->now();
        $now = $p['clock']->now(); $historicalId = null; $expectedUsedAt = $now;
        if ($history !== 'none') {
            $usedAt = $now->modify($history === 'expired' ? '-121 seconds' : '-1 second');
            self::assertSame(OpsTotpReplayClaim::SUCCESS,
                $this->repository()->claim($id, $p['fingerprinter']->fingerprint($id, $code), $usedAt, $usedAt->modify('+120 seconds')));
            $historicalId = $this->db->lastInsertId();
            if ($history === 'active') $expectedUsedAt = $usedAt;
        }
        $script = <<<'PHP'
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$input = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (getenv('OPS_DB_QA_ENABLED') !== '1' || parse_url(getenv('OPS_DATABASE_URL'), PHP_URL_HOST) !== getenv('OPS_DB_QA_HOST')) exit(3);
$kernel = new App\Kernel('test', false); $kernel->boot();
$repository = $kernel->getContainer()->get('test.ops_replay_repository');
$fp = new App\Security\Mfa\OpsTotpReplayFingerprinter($input['key'], new App\Security\Mfa\OpsTotpCodeInput());
$p = App\Tests\Security\MfaReplayFixture::pipeline($repository, $fp);
$user = App\Tests\Security\MfaReplayFixture::identity($input['id']);
$code = $p['factory']->createTotpForUser($user)->now();
$p['events']->addListener(Scheb\TwoFactorBundle\Security\TwoFactor\Event\TotpCodeEvents::VALID, static function (): void {
    echo "READY\n"; fflush(STDOUT);
    if (fgets(STDIN) !== "GO\n") throw new RuntimeException('Invalid QA barrier release.');
}, 2048);
try { echo $p['authenticator']->checkCode($user, $code) ? "SUCCESS\n" : "REJECTED\n"; }
catch (Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException) { echo "REJECTED\n"; }
$kernel->shutdown();
PHP;
        try {
            for ($i = 0; $i < 2; ++$i) {
                $process = proc_open([PHP_BINARY, '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
                if (!is_resource($process)) throw new \RuntimeException('Could not start replay QA worker.');
                stream_set_timeout($pipes[1], 240);
                fwrite($pipes[0], json_encode(['id' => $id, 'key' => $key], JSON_THROW_ON_ERROR)."\n"); fflush($pipes[0]);
                $workers[] = [$process, $pipes];
            }
            // Both native TOTP results must be valid before either DELETE/INSERT pair.
            foreach ($workers as [$process, $pipes]) self::assertSame("READY\n", fgets($pipes[1]), 'Worker did not reach the post-crypto barrier.');
            foreach ($workers as [$process, $pipes]) { fwrite($pipes[0], "GO\n"); fflush($pipes[0]); fclose($pipes[0]); }
            $results = [];
            foreach ($workers as [$process, $pipes]) {
                $result = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                self::assertSame(0, proc_close($process), 'Replay worker failed: '.$error);
                $results[] = trim($result);
            }
            $workers = [];
            sort($results);
            self::assertSame($history === 'active' ? ['REJECTED', 'REJECTED'] : ['REJECTED', 'SUCCESS'], $results);
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ? AND expires_at > ?',
                [$id, $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]));
            $row = $this->db->fetchAssociative('SELECT id, used_at FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$id]);
            self::assertSame($expectedUsedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'), $row['used_at']);
            if ($history === 'active') self::assertSame($historicalId, (string) $row['id']);
            if ($history === 'expired') self::assertNotSame($historicalId, (string) $row['id']);
            $p = MfaReplayFixture::pipeline($this->repository(), new OpsTotpReplayFingerprinter($key, new OpsTotpCodeInput()));
            $user = MfaReplayFixture::identity($id); $code = $p['factory']->createTotpForUser($user)->now();
            $at = $p['clock']->now();
            self::assertSame(OpsTotpReplayClaim::REUSED, $this->repository()->claim($id, $p['fingerprinter']->fingerprint($id, $code), $at, $at->modify('+120 seconds')));
        } finally {
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            }
        }
    }

    public static function concurrentHistories(): iterable
    {
        yield 'no-history' => ['none'];
        yield 'expired-history' => ['expired'];
        yield 'active-history' => ['active'];
    }

    private function user(): string
    {
        $email = 'r2-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email,
            'password_hash' => password_hash('synthetic replay fixture', PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Owned replay QA fixture',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
        $id = $this->db->lastInsertId(); $this->ownedUsers[] = $id; return $id;
    }

    private function repository(): OpsTotpReplayRepository { return self::getContainer()->get('test.ops_replay_repository'); }
    private function fingerprinter(): OpsTotpReplayFingerprinter { return new OpsTotpReplayFingerprinter(base64_encode(random_bytes(32)), new OpsTotpCodeInput()); }
}
