<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsEncryptedMfaSecret
{
    public function __construct(public string $ciphertext, public string $nonce, public int $keyVersion)
    {
        if (strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
            || strlen($ciphertext) < SODIUM_CRYPTO_SECRETBOX_MACBYTES || $keyVersion < 1) {
            throw new \InvalidArgumentException('Invalid encrypted MFA material.');
        }
    }

    public function __debugInfo(): array { return ['keyVersion' => $this->keyVersion]; }
}
