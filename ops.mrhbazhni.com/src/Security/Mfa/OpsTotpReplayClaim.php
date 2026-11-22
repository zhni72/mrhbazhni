<?php

declare(strict_types=1);

namespace App\Security\Mfa;

enum OpsTotpReplayClaim: string
{
    case SUCCESS = 'SUCCESS';
    case REUSED = 'REUSED';
    case INFRASTRUCTURE_FAILURE = 'INFRASTRUCTURE_FAILURE';
}
