<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;

final class OpsTotpReplayFingerprinter
{
    public const KEY_VERSION = 1;
    private readonly \Closure $keyResolver;

    public function __construct(#[\SensitiveParameter] ?string $encodedKey, private readonly OpsTotpCodeInput $input)
    {
        $this->keyResolver = static fn(): ?string => $encodedKey;
    }

    public function fingerprint(string $userId, #[\SensitiveParameter] string $code): OpsTotpReplayFingerprint
    {
        OpsUser::assertId($userId);
        $code = $this->input->requireCanonical($code);
        $encoded = ($this->keyResolver)();
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (!is_string($key) || strlen($key) !== 32 || base64_encode($key) !== $encoded) {
            if (is_string($key)) sodium_memzero($key);
            throw new \RuntimeException('MFA replay protection is not configured.');
        }
        $message = "Mrhbazhni OPS\0TOTP replay\0v1\0".$userId."\0".$code;
        try {
            return new OpsTotpReplayFingerprint(hash_hmac('sha256', $message, $key, true), self::KEY_VERSION);
        } finally {
            sodium_memzero($key);
            sodium_memzero($message);
        }
    }

    public function __debugInfo(): array { return ['keyVersion' => self::KEY_VERSION]; }
    public function __serialize(): array { throw new \LogicException('Replay services cannot be serialized.'); }
}
