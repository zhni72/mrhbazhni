<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Audit\OpsAuditRole;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Identity enumeration is called only after IDENTITIES_VIEW authorization. */
final class OpsRbacAdminReadRepository
{
    public const PAGE_SIZE = 50;
    public const MAX_PAGE = 10000;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
    ) {}

    public function page(int $page): array
    {
        if ($page < 1 || $page > self::MAX_PAGE) throw new \InvalidArgumentException('Invalid page.');
        $users = $this->db->fetchAllAssociative(
            'SELECT id, email, display_name, status FROM ops_users ORDER BY id ASC LIMIT ? OFFSET ?',
            [self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        $hasNext = count($users) > self::PAGE_SIZE;
        $users = array_slice($users, 0, self::PAGE_SIZE);
        $assignments = [];
        if ($users !== []) {
            $rows = $this->db->fetchAllAssociative(
                'SELECT user_id, role_code FROM ops_user_roles
                 WHERE user_id IN (?) AND role_code IN (?) AND revoked_at IS NULL ORDER BY user_id, role_code',
                [array_column($users, 'id'), array_map(static fn (OpsAuditRole $role) => $role->value, OpsAuditRole::cases())],
                [ArrayParameterType::STRING, ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                if (OpsAuditRole::tryFrom($row['role_code']) !== null) {
                    $assignments[(string) $row['user_id']][] = $row['role_code'];
                }
            }
        }
        foreach ($users as &$user) {
            $user['id'] = (string) $user['id'];
            $user['roles'] = $assignments[$user['id']] ?? [];
        }
        unset($user);
        return ['users' => $users, 'page' => $page, 'has_next' => $hasNext];
    }
}
