<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DbalFoundationTest extends KernelTestCase
{
    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') {
            self::markTestSkipped('Opt-in local ephemeral database QA only.');
        }

        self::bootKernel();
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $params = $this->connection->getParams();
        self::assertSame('mrhbazhni_ops_c4b_test', $params['dbname'] ?? null);
        self::assertSame('ops_runtime', $params['user'] ?? null);
        self::assertSame(getenv('OPS_DB_QA_HOST'), $params['host'] ?? null);
        self::assertStringStartsWith('mrhbazhni-c4b-', $params['host'] ?? '');
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->close();
        }
        parent::tearDown();
    }

    public function testNamedConnectionsResolveWithoutOrm(): void
    {
        $migrator = self::getContainer()->get('doctrine.dbal.migrations_connection');
        self::assertInstanceOf(Connection::class, $migrator);
        self::assertSame('ops_migrator', $migrator->getParams()['user']);
        self::assertSame('mrhbazhni_ops_c4b_test', $migrator->getParams()['dbname']);
        self::assertSame('default', self::getContainer()->get('doctrine')->getDefaultConnectionName());
        self::assertFalse(self::getContainer()->has('doctrine.orm.entity_manager'));
        self::assertSame('+00:00', $this->connection->fetchOne('SELECT @@session.time_zone'));
    }

    public function testInsertReadUpdateSavepointAndRollback(): void
    {
        $row = $this->syntheticUser();
        self::assertSame(1, $this->connection->insert('ops_users', $row));
        $id = $this->connection->lastInsertId();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$id]));
        self::assertSame(1, $this->connection->update('ops_users', ['display_name' => 'C4B updated'], ['id' => $id]));

        $this->connection->beginTransaction();
        $this->connection->update('ops_users', ['display_name' => 'C4B nested'], ['id' => $id]);
        $this->connection->rollBack();
        self::assertSame('C4B updated', $this->connection->fetchOne('SELECT display_name FROM ops_users WHERE id = ?', [$id]));

        $this->connection->rollBack();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ops_users WHERE email_canonical = ?', [$row['email_canonical']]));
    }

    public function testDeleteIsPermitted(): void
    {
        $row = $this->syntheticUser();
        $this->connection->insert('ops_users', $row);
        self::assertSame(1, $this->connection->delete('ops_users', ['email_canonical' => $row['email_canonical']]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ops_users WHERE email_canonical = ?', [$row['email_canonical']]));
    }

    public function testCanonicalEmailUniquenessIsEnforcedByDatabase(): void
    {
        $row = $this->syntheticUser();
        $this->connection->insert('ops_users', $row);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->insert('ops_users', $row);
    }

    public function testRuntimeCannotCreateTable(): void
    {
        // MySQL-family DDL may implicitly commit; keep this permission probe outside DML transactions.
        $this->connection->rollBack();
        try {
            $this->connection->executeStatement('CREATE TABLE ops_c4b_runtime_ddl_probe (id INT NOT NULL PRIMARY KEY)');
            self::fail('Runtime DDL unexpectedly succeeded; isolated QA requires migrator cleanup.');
        } catch (DriverException $exception) {
            self::assertSame('42000', $exception->getSQLState());
            self::assertSame(1142, $exception->getPrevious()?->getCode());
        }
    }

    private function syntheticUser(): array
    {
        $email = 'c4b-'.bin2hex(random_bytes(8)).'@example.invalid';

        return [
            'email' => $email,
            'email_canonical' => $email,
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'DISABLED',
            'display_name' => 'C4B synthetic fixture',
            'created_at' => gmdate('Y-m-d H:i:s').'.123456',
            'updated_at' => gmdate('Y-m-d H:i:s').'.123456',
        ];
    }
}
