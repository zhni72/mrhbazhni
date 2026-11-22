<?php

declare(strict_types=1);

namespace App\Security\Password;

interface OpsPasswordBlocklistInterface
{
    public function isBlocked(#[\SensitiveParameter] string $normalizedPassword): bool;
}
