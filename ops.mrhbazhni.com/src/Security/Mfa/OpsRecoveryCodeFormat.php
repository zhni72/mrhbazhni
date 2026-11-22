<?php

declare(strict_types=1);

namespace App\Security\Mfa;

final class OpsRecoveryCodeFormat
{
    public static function canonicalize(#[\SensitiveParameter] string $value): string
    {
        if (preg_match('/\A[0-9A-F]{32}\z/D', $value)) return $value;
        if (preg_match('/\A[0-9A-F]{8}(?:-[0-9A-F]{8}){3}\z/D', $value)) return str_replace('-', '', $value);
        return '';
    }

    public static function display(#[\SensitiveParameter] string $canonical): string
    {
        if (!preg_match('/\A[0-9A-F]{32}\z/D', $canonical)) throw new \InvalidArgumentException('Invalid recovery code format.');
        return implode('-', str_split($canonical, 8));
    }
}
