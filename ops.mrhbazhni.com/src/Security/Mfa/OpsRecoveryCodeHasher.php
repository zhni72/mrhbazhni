<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class OpsRecoveryCodeHasher
{
    public function __construct(private readonly PasswordHasherFactoryInterface $factory) {}

    public function hash(#[\SensitiveParameter] string $code): string
    {
        if ($code === '' || strlen($code) > 1024) throw new \InvalidArgumentException('Invalid recovery code input.');
        return $this->factory->getPasswordHasher(OpsUser::class)->hash($code);
    }

    public function verify(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $hash): bool
    {
        return $code !== '' && strlen($code) <= 1024 && $this->isHash($hash)
            && $this->factory->getPasswordHasher(OpsUser::class)->verify($hash, $code);
    }

    public function isHash(#[\SensitiveParameter] string $hash): bool
    {
        return strlen($hash) <= 255 && in_array(password_get_info($hash)['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true);
    }
}
