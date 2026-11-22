<?php

declare(strict_types=1);

namespace App\Security\Password;

final class LocalOpsPasswordBlocklist implements OpsPasswordBlocklistInterface
{
    public function isBlocked(#[\SensitiveParameter] string $normalizedPassword): bool
    {
        // A deliberately small replaceable seed, not a compromised-password corpus.
        return in_array($normalizedPassword, [
            'passwordpassword', '123456789012345', '1234567890123456',
            'mrhbazhni123456789', 'Mrhbazhni123456789', 'Mrhbazhni OPS password',
        ], true);
    }
}
