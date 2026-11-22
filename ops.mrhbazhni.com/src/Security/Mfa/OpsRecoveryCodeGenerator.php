<?php

declare(strict_types=1);

namespace App\Security\Mfa;

final class OpsRecoveryCodeGenerator
{
    private readonly \Closure $random;

    public function __construct(?callable $random = null)
    {
        $this->random = $random === null ? random_bytes(...) : \Closure::fromCallable($random);
    }

    public function generate(): array
    {
        $codes = [];
        for ($attempt = 0; count($codes) < 10 && $attempt < 128; ++$attempt) {
            $bytes = ($this->random)(16);
            if (!is_string($bytes) || strlen($bytes) !== 16) throw new \RuntimeException('Recovery randomness unavailable.');
            $canonical = strtoupper(bin2hex($bytes));
            $codes[$canonical] = true;
        }
        if (count($codes) !== 10) throw new \RuntimeException('Recovery randomness unavailable.');
        return array_map(strval(...), array_keys($codes));
    }
}
