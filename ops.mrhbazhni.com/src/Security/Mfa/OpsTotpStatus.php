<?php

declare(strict_types=1);

namespace App\Security\Mfa;

enum OpsTotpStatus: string
{
    case PENDING = 'PENDING';
    case ACTIVE = 'ACTIVE';
    case REVOKED = 'REVOKED';
}
