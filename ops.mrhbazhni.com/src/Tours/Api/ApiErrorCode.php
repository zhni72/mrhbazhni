<?php

declare(strict_types=1);

namespace App\Tours\Api;

enum ApiErrorCode: string
{
    case TOUR_NOT_FOUND = 'TOUR_NOT_FOUND';
    case OPERATION_NOT_FOUND = 'OPERATION_NOT_FOUND';
    case UNKNOWN_TOUR_TYPE = 'UNKNOWN_TOUR_TYPE';
    case PROVISIONING_NOT_READY = 'PROVISIONING_NOT_READY';
    case REVISION_CONFLICT = 'REVISION_CONFLICT';
    case PROVISIONING_ALREADY_COMPLETED = 'PROVISIONING_ALREADY_COMPLETED';
    case PROVISIONING_REJECTED = 'PROVISIONING_REJECTED';
    case PROVISIONING_FAILED = 'PROVISIONING_FAILED';
    case OPERATION_ID_CONFLICT = 'OPERATION_ID_CONFLICT';
    case BACKEND_UNAVAILABLE = 'BACKEND_UNAVAILABLE';
    case INVALID_REQUEST = 'INVALID_REQUEST';
    case UNAUTHENTICATED = 'UNAUTHENTICATED';
    case FORBIDDEN = 'FORBIDDEN';
    case INVALID_RESPONSE = 'INVALID_RESPONSE';

    public function httpStatus(): int
    {
        return match ($this) {
            self::INVALID_REQUEST => 400,
            self::UNAUTHENTICATED => 401,
            self::FORBIDDEN => 403,
            self::TOUR_NOT_FOUND, self::OPERATION_NOT_FOUND => 404,
            self::UNKNOWN_TOUR_TYPE, self::PROVISIONING_REJECTED => 422,
            self::BACKEND_UNAVAILABLE, self::INVALID_RESPONSE => 503,
            default => 409,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::TOUR_NOT_FOUND => 'Ce tour est introuvable.',
            self::OPERATION_NOT_FOUND => 'Cette opération n’est pas encore observable.',
            self::UNKNOWN_TOUR_TYPE => 'Le type de ce tour n’est pas pris en charge.',
            self::PROVISIONING_NOT_READY => 'Ce tour n’est pas prêt pour le provisioning.',
            self::REVISION_CONFLICT => 'Le tour a changé. Une nouvelle lecture est nécessaire.',
            self::PROVISIONING_ALREADY_COMPLETED => 'Ce tour a déjà été provisionné.',
            self::PROVISIONING_REJECTED => 'La commande de provisioning a été refusée.',
            self::PROVISIONING_FAILED => 'L’opération a échoué sans appliquer de changement.',
            self::OPERATION_ID_CONFLICT => 'Cette identité d’opération est déjà liée à une autre commande.',
            self::UNAUTHENTICATED, self::FORBIDDEN => 'Le service n’est pas autorisé.',
            self::INVALID_REQUEST => 'La commande n’est pas valide.',
            self::INVALID_RESPONSE => 'La réponse du service ne respecte pas le contrat attendu.',
            self::BACKEND_UNAVAILABLE => 'Le service de provisioning est temporairement indisponible.',
        };
    }
}
