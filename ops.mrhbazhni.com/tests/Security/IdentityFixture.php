<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\OpsUser;
use App\Security\Identity\OpsUserStatus;

final class IdentityFixture
{
    public static function user(array $overrides = []): OpsUser
    {
        $at = new \DateTimeImmutable('2026-11-05 12:00:00.123456', new \DateTimeZone('UTC'));
        return new OpsUser(...array_replace([
            'id' => '18446744073709551615', 'email' => 'QA+Ops@example.invalid',
            'emailCanonical' => 'qa+ops@example.invalid', 'passwordHash' => '$synthetic-not-a-live-password-hash',
            'status' => OpsUserStatus::ACTIVE, 'displayName' => 'Synthetic fixture',
            'securityVersion' => 1, 'createdAt' => $at, 'updatedAt' => $at,
            'lastLoginAt' => null, 'credentialsChangedAt' => null,
        ], $overrides));
    }
}
