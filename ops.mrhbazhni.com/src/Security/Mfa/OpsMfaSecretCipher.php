<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;

final class OpsMfaSecretCipher
{
    private readonly \Closure $keyResolver;
    public const KEY_VERSION = 1;

    public function __construct(#[\SensitiveParameter] ?string $encodedKey)
    {
        // Avoid exposing the encoded key through ordinary object dumps/var_export.
        $this->keyResolver = static fn(): ?string => $encodedKey;
    }

    public function encrypt(string $userId, #[\SensitiveParameter] string $secret): OpsEncryptedMfaSecret
    {
        OpsUser::assertId($userId);
        if ($secret === '' || strlen($secret) > 1024 || !mb_check_encoding($secret, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid MFA secret.');
        }
        $key = $this->key();
        $payload = json_encode(['format' => 'ops-totp-v1', 'user_id' => $userId, 'secret' => $secret], JSON_THROW_ON_ERROR);
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return new OpsEncryptedMfaSecret(sodium_crypto_secretbox($payload, $nonce, $key), $nonce, self::KEY_VERSION);
        } finally {
            sodium_memzero($key);
            sodium_memzero($payload);
        }
    }

    public function decrypt(string $userId, OpsEncryptedMfaSecret $encrypted): string
    {
        OpsUser::assertId($userId);
        if ($encrypted->keyVersion !== self::KEY_VERSION) {
            throw new \RuntimeException('MFA secret could not be opened.');
        }
        $key = $this->key();
        $payload = false;
        try {
            $payload = sodium_crypto_secretbox_open($encrypted->ciphertext, $encrypted->nonce, $key);
            if ($payload === false) throw new \RuntimeException('MFA secret could not be opened.');
            $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['format'] ?? null) !== 'ops-totp-v1'
                || ($data['user_id'] ?? null) !== $userId || !is_string($data['secret'] ?? null)
                || $data['secret'] === '') {
                throw new \RuntimeException('MFA secret could not be opened.');
            }
            return $data['secret'];
        } catch (\SodiumException | \JsonException | \ValueError) {
            throw new \RuntimeException('MFA secret could not be opened.');
        } finally {
            sodium_memzero($key);
            if (is_string($payload)) sodium_memzero($payload);
        }
    }

    private function key(): string
    {
        $encoded = ($this->keyResolver)();
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
            || base64_encode($key) !== $encoded) {
            if (is_string($key)) sodium_memzero($key);
            throw new \RuntimeException('MFA cryptography is not configured.');
        }
        return $key;
    }

    public function __debugInfo(): array { return ['keyVersion' => self::KEY_VERSION]; }
    public function __serialize(): array { throw new \LogicException('MFA crypto services cannot be serialized.'); }
}
