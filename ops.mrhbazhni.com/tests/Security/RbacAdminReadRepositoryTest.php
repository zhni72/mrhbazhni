<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Rbac\OpsRbacAdminReadRepository;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use PHPUnit\Framework\TestCase;

final class RbacAdminReadRepositoryTest extends TestCase
{
    public function testReadProjectionAndBoundedPreparedQueries(): void
    {
        $db = $this->createMock(Connection::class);
        $users = [];
        for ($i = 1; $i <= 51; ++$i) $users[] = ['id' => (string) $i, 'email' => $i.'@example.invalid', 'display_name' => 'QA', 'status' => 'ACTIVE'];
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params, array $types) use (&$calls, $users): array {
                if (++$calls === 1) {
                    self::assertSame('SELECT id, email, display_name, status FROM ops_users ORDER BY id ASC LIMIT ? OFFSET ?', $sql);
                    self::assertSame([51, 50], $params);
                    self::assertSame([ParameterType::INTEGER, ParameterType::INTEGER], $types);
                    return $users;
                }
                self::assertStringContainsString('revoked_at IS NULL', $sql);
                self::assertStringContainsString('role_code IN (?)', $sql);
                self::assertSame(array_map(strval(...), range(1, 50)), $params[0]);
                self::assertCount(5, $params[1]);
                self::assertSame([ArrayParameterType::STRING, ArrayParameterType::STRING], $types);
                return [['user_id' => '1', 'role_code' => 'AUDITOR'], ['user_id' => '2', 'role_code' => 'UNEXPECTED']];
            },
        );
        $data = (new OpsRbacAdminReadRepository($db))->page(2);
        self::assertSame(2, $data['page']);
        self::assertTrue($data['has_next']);
        self::assertCount(50, $data['users']);
        self::assertSame(['AUDITOR'], $data['users'][0]['roles']);
        self::assertSame([], $data['users'][1]['roles']);
        self::assertSame(['id', 'email', 'display_name', 'status', 'roles'], array_keys($data['users'][0]));
    }

    public function testEmptyPageDoesNotReadAssignments(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn([]);
        self::assertSame(['users' => [], 'page' => 1, 'has_next' => false], (new OpsRbacAdminReadRepository($db))->page(1));
    }

    public function testInvalidPageDoesNotQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');
        foreach ([0, -1, 10001] as $page) {
            try { (new OpsRbacAdminReadRepository($db))->page($page); self::fail('Expected invalid page.'); }
            catch (\InvalidArgumentException) { self::addToAssertionCount(1); }
        }
    }
}
