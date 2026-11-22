<?php

declare(strict_types=1);

namespace App\Security\Password;

final class OpsPasswordPolicy
{
    public const MIN_LENGTH = 15;
    public const MAX_LENGTH = 128;

    public function __construct(private readonly OpsPasswordBlocklistInterface $blocklist) {}

    public function normalize(#[\SensitiveParameter] string $password): string
    {
        if (!mb_check_encoding($password, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid password encoding.');
        }
        $normalized = \Normalizer::normalize($password, \Normalizer::FORM_C);
        if ($normalized === false) {
            throw new \InvalidArgumentException('Invalid password encoding.');
        }
        $length = mb_strlen($normalized, 'UTF-8');
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('Password must contain 15 to 128 Unicode code points.');
        }

        return $normalized;
    }

    public function validateForNewPassword(#[\SensitiveParameter] string $password): string
    {
        $normalized = $this->normalize($password);
        if ($this->blocklist->isBlocked($normalized)) {
            throw new \InvalidArgumentException('This password is not permitted.');
        }

        return $normalized;
    }
}
