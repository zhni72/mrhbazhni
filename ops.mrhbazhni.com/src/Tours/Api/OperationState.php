<?php

declare(strict_types=1);

namespace App\Tours\Api;

enum OperationState: string
{
    case PENDING = 'PENDING';
    case RUNNING = 'RUNNING';
    case SUCCEEDED = 'SUCCEEDED';
    case REJECTED = 'REJECTED';
    case FAILED = 'FAILED';

    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::REJECTED, self::FAILED], true);
    }
}
