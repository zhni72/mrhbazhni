<?php

declare(strict_types=1);

namespace App\Security\Mfa;

final class OpsTotpCodeInput
{
    public function requireCanonical(#[\SensitiveParameter] string $code): string
    {
        if (preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
            throw new \InvalidArgumentException('Invalid TOTP input.');
        }
        return $code;
    }
}
