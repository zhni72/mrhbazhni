<?php

declare(strict_types=1);

namespace App\Tours;

enum TourType: string
{
    case CLASSIC = 'CLASSIC';
    case ORGANIZED = 'ORGANIZED';
    case UNKNOWN = 'UNKNOWN';

    public function label(): string
    {
        return match ($this) {
            self::CLASSIC => 'Classique',
            self::ORGANIZED => 'Voyage organisé',
            self::UNKNOWN => 'Type inconnu',
        };
    }
}
