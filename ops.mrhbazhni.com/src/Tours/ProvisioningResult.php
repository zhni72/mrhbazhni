<?php

declare(strict_types=1);

namespace App\Tours;

/** Only refusals exist in this baseline: no backend can report a fake success. */
enum ProvisioningResult: string
{
    case BACKEND_UNAVAILABLE = 'PROVISIONING_BACKEND_UNAVAILABLE';
    case UNKNOWN_TYPE = 'UNKNOWN_TOUR_TYPE';
    case NOT_READY = 'PROVISIONING_NOT_READY';

    public function message(): string
    {
        return match ($this) {
            self::BACKEND_UNAVAILABLE => 'Le service de provisioning n’est pas encore raccordé.',
            self::UNKNOWN_TYPE => 'Le type de ce tour ne permet pas le provisioning.',
            self::NOT_READY => 'Ce tour n’est pas prêt pour le provisioning.',
        };
    }

    public function httpStatus(): int
    {
        return $this === self::BACKEND_UNAVAILABLE ? 503 : 409;
    }
}
