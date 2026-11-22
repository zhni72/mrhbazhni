<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OpsRbacRepository
{
    // The DB is the source of assignments; an altered definition must not extend a role.
    private const MATRIX = [
            'SECURITY_ADMIN' => ['DASHBOARD_VIEW', 'IDENTITIES_VIEW', 'IDENTITIES_MANAGE', 'ROLE_ASSIGN'],
            'OPERATIONS_MANAGER' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'TOURS_MANAGE', 'ORGANIZED_TRIPS_VIEW', 'ORGANIZED_TRIPS_MANAGE', 'RESERVATIONS_VIEW', 'DEPARTURE_TEAM_VIEW'],
            'RESERVATIONS_MANAGER' => ['DASHBOARD_VIEW', 'RESERVATIONS_VIEW', 'RESERVATIONS_MANAGE'],
            'TEAM_MANAGER' => ['DASHBOARD_VIEW', 'ORGANIZED_TRIPS_VIEW', 'GUIDES_VIEW', 'GUIDES_MANAGE', 'OPERATIONAL_STAFF_VIEW', 'OPERATIONAL_STAFF_MANAGE', 'DEPARTURE_TEAM_VIEW', 'DEPARTURE_TEAM_MANAGE'],
            'AUDITOR' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'ORGANIZED_TRIPS_VIEW', 'RESERVATIONS_VIEW', 'GUIDES_VIEW', 'OPERATIONAL_STAFF_VIEW', 'DEPARTURE_TEAM_VIEW'],
    ];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
    ) {}

    public function grants(OpsUser $user, OpsPermission $permission): bool
    {
        if ($user->status !== OpsUserStatus::ACTIVE || $permission === OpsPermission::AUDIT_VIEW) return false;

        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT ur.role_code, r.code AS catalog_role, rp.permission_code, p.code AS catalog_permission
                 FROM ops_users u
                 JOIN ops_user_roles ur ON ur.user_id = u.id AND ur.revoked_at IS NULL
                 LEFT JOIN ops_roles r ON r.code = ur.role_code
                 LEFT JOIN ops_role_permissions rp ON rp.role_code = r.code
                 LEFT JOIN ops_permissions p ON p.code = rp.permission_code
                 WHERE u.id = ? AND u.status = ? AND u.security_version = ?",
                [$user->id, OpsUserStatus::ACTIVE->value, $user->securityVersion],
            );
            $effective = [];
            foreach ($rows as $row) {
                $role = $row['role_code'];
                $code = $row['permission_code'];
                if (!is_string($role) || !isset(self::MATRIX[$role]) || $role !== $row['catalog_role']
                    || !is_string($code) || $code !== $row['catalog_permission'] || OpsPermission::tryFrom($code) === null) {
                    return false;
                }
                $effective[$role][] = $code;
            }

            $granted = false;
            foreach ($effective as $role => $codes) {
                $expected = self::MATRIX[$role];
                sort($codes, SORT_STRING);
                sort($expected, SORT_STRING);
                if ($codes !== $expected) return false;
                $granted = $granted || in_array($permission->value, $codes, true);
            }
            return $granted;
        } catch (\Throwable) {
            return false;
        }
    }
}
