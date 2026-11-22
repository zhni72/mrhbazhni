<?php

declare(strict_types=1);

namespace App\Tests\Fixtures {
    final class RecoveryWorkCounter
    {
        public static ?int $hmacCalls = null;
    }
}

namespace App\Security\Mfa {
    // PHP resolves unqualified calls in this namespace before the native function.
    function hash_hmac(string $algo, #[\SensitiveParameter] string $data, #[\SensitiveParameter] string $key, bool $binary = false): string
    {
        if (\App\Tests\Fixtures\RecoveryWorkCounter::$hmacCalls !== null) {
            ++\App\Tests\Fixtures\RecoveryWorkCounter::$hmacCalls;
        }
        return \hash_hmac($algo, $data, $key, $binary);
    }
}
