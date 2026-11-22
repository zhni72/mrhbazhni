<?php

declare(strict_types=1);

namespace App\Security\Identity;

enum OpsUserStatus: string
{
    case ACTIVE = 'ACTIVE';
    case SUSPENDED = 'SUSPENDED';
    case DISABLED = 'DISABLED';
}
