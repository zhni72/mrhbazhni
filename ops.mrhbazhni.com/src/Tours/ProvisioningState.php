<?php

declare(strict_types=1);

namespace App\Tours;

enum ProvisioningState: string
{
    case NOT_PROVISIONED = 'NOT_PROVISIONED';
    case READY = 'READY';
    case BACKEND_UNAVAILABLE = 'BACKEND_UNAVAILABLE';
    case UNKNOWN = 'UNKNOWN';

    public function label(): string
    {
        return match ($this) {
            self::NOT_PROVISIONED => 'Non provisionné',
            self::READY => 'Prêt',
            self::BACKEND_UNAVAILABLE => 'Backend non raccordé',
            self::UNKNOWN => 'État inconnu',
        };
    }
}
