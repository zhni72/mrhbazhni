<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

enum ErrorCode: string
{
    case INVALID_REQUEST = 'INVALID_REQUEST';
    case UNAUTHENTICATED = 'UNAUTHENTICATED';
    case FORBIDDEN = 'FORBIDDEN';
    case TOUR_NOT_FOUND = 'TOUR_NOT_FOUND';
    case OPERATION_NOT_FOUND = 'OPERATION_NOT_FOUND';
    case OPERATION_ID_CONFLICT = 'OPERATION_ID_CONFLICT';
    case REVISION_CONFLICT = 'REVISION_CONFLICT';
    case PROVISIONING_NOT_READY = 'PROVISIONING_NOT_READY';
    case PROVISIONING_ALREADY_COMPLETED = 'PROVISIONING_ALREADY_COMPLETED';
    case UNKNOWN_TOUR_TYPE = 'UNKNOWN_TOUR_TYPE';
    case PROVISIONING_REJECTED = 'PROVISIONING_REJECTED';
    case PROVISIONING_FAILED = 'PROVISIONING_FAILED';
    case BACKEND_UNAVAILABLE = 'BACKEND_UNAVAILABLE';

    public function status(): int
    {
        return match ($this) {
            self::INVALID_REQUEST => 400,
            self::UNAUTHENTICATED => 401,
            self::FORBIDDEN => 403,
            self::TOUR_NOT_FOUND, self::OPERATION_NOT_FOUND => 404,
            self::UNKNOWN_TOUR_TYPE, self::PROVISIONING_REJECTED => 422,
            self::BACKEND_UNAVAILABLE => 503,
            default => 409,
        };
    }
}
