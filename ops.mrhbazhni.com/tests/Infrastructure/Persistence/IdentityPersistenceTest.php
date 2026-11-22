<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Identity\{OpsEmailCanonicalizer, OpsUserProvider, OpsUserRepository, OpsUserStatus};
use Doctrine\DBAL\{Connection, Exception\DriverException};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\Validation;

final class IdentityPersistenceTest extends KernelTestCase
{
    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Local isolated opt-in only.');
        $host = getenv('OPS_DB_QA_HOST');
        $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        // Validate the target before any connection is established.
        if (!is_string($host) || !preg_match('/^mrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+$/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') {
            throw new \LogicException('Refusing non-C4C1 isolated database target.');
        }
        self::bootKernel();
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            while ($this->connection->isTransactionActive()) $this->connection->rollBack();
            $this->connection->close();
        }
        parent::tearDown();
    }

    public function testRepositoryProviderRehashUtcAndSecurityVersion(): void
    {
        $this->connection->insert('ops_users', $this->fixture());
        $id = $this->connection->lastInsertId();
        $repository = new OpsUserRepository($this->connection);
        $canonicalizer = new OpsEmailCanonicalizer(Validation::createValidator());
        $clock = new MockClock('2026-11-05T14:30:00.654321+02:00');
        $provider = new OpsUserProvider($repository, $canonicalizer, $clock);
        $user = $provider->loadUserByIdentifier('QA+IDENTITY@EXAMPLE.invalid');
        self::assertSame($id, $user->id);
        self::assertSame(OpsUserStatus::ACTIVE, $user->status);
        self::assertSame('UTC', $user->createdAt->getTimezone()->getName());
        self::assertSame('123456', $user->createdAt->format('u'));
        self::assertNull($user->lastLoginAt);
        self::assertNull($user->credentialsChangedAt);
        $hash = password_hash('synthetic new fixture password', PASSWORD_BCRYPT, ['cost' => 4]);
        $provider->upgradePassword($user, $hash);
        self::assertSame($hash, $repository->findById($id)->getPassword());
        self::assertSame($hash, $user->getPassword());
        self::assertSame('12:30:00.654321', $user->getUpdatedAt()->format('H:i:s.u'));
        self::assertSame(1, $user->securityVersion);
        self::assertTrue($repository->recordLastLogin($id, 1, $clock->now()));
        self::assertSame('12:30:00.654321', $repository->findById($id)->lastLoginAt->format('H:i:s.u'));
        $this->connection->executeStatement('UPDATE ops_users SET security_version = ? WHERE id = ?', [2, $id]);
        $fresh = $provider->refreshUser($user);
        self::assertFalse($user->isEqualTo($fresh));
        self::assertFalse($repository->upgradePasswordHash($user, 'stale-hash', $clock->now()));
        self::assertFalse($repository->recordLastLogin($id, 1, $clock->now()));
        self::assertSame($hash, $repository->findById($id)->getPassword());
        self::assertNull($repository->findByCanonicalEmail('missing@example.invalid'));
        self::assertNull($repository->findById('18446744073709551615'));
    }

    #[DataProvider('validStatuses')]
    public function testValidStatus(string $status): void
    {
        self::assertSame(1, $this->connection->insert('ops_users', $this->fixture($status)));
    }

    public static function validStatuses(): iterable
    {
        foreach (['ACTIVE', 'SUSPENDED', 'DISABLED'] as $status) yield [$status];
    }

    #[DataProvider('invalidStatuses')]
    public function testInvalidStatus(string $status): void
    {
        $this->expectException(DriverException::class);
        $this->connection->insert('ops_users', $this->fixture($status));
    }

    public static function invalidStatuses(): iterable
    {
        foreach (['UNKNOWN', 'active', 'Active', 'ACTIVE ', ' ACTIVE', 'SUSPENDED ', 'DISABLED ', ''] as $status) yield [$status];
    }

    private function fixture(string $status = 'ACTIVE'): array
    {
        return ['email' => 'QA+Identity@example.invalid', 'email_canonical' => 'qa+identity@example.invalid',
            'password_hash' => password_hash('synthetic fixture password', PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => $status, 'display_name' => 'Rollback-only fixture',
            'created_at' => '2026-11-05 12:00:00.123456', 'updated_at' => '2026-11-05 12:00:00.123456'];
    }
}
