<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;

final class OpsRecoveryLookupFingerprinter
{
    public const KEY_VERSION = 1;
    private const DOMAIN = "mrhbazhni:ops:recovery-code:v1\0";
    private readonly \Closure $keyResolver;

    public function __construct(#[\SensitiveParameter] ?string $encodedKey)
    {
        $this->keyResolver = static fn (): ?string => $encodedKey;
    }

    public function fingerprint(string $userId, #[\SensitiveParameter] string $canonical): string
    {
        OpsUser::assertId($userId);
        if (!preg_match('/\A[0-9A-F]{32}\z/D', $canonical)) {
            throw new \InvalidArgumentException('Invalid recovery code format.');
        }
        $encoded = ($this->keyResolver)();
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        try {
            if (!is_string($key) || strlen($key) !== 32 || base64_encode($key) !== $encoded) {
                throw new \RuntimeException('Recovery lookup is not configured.');
            }
            $message = self::DOMAIN.pack('n', strlen($userId)).$userId.hex2bin($canonical);
            return hash_hmac('sha256', $message, $key, true);
        } finally {
            if (isset($message)) sodium_memzero($message);
            if (is_string($key)) sodium_memzero($key);
            if (is_string($encoded)) sodium_memzero($encoded);
        }
    }

    public function __debugInfo(): array { return ['keyVersion' => self::KEY_VERSION]; }
    public function __serialize(): array { throw new \LogicException('Recovery lookup services cannot be serialized.'); }
}
