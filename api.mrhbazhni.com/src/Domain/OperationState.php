<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

enum OperationState: string
{
    case PENDING = 'PENDING';
    case RUNNING = 'RUNNING';
    case SUCCEEDED = 'SUCCEEDED';
    case REJECTED = 'REJECTED';
    case FAILED = 'FAILED';

    public function terminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::REJECTED, self::FAILED], true);
    }
}
