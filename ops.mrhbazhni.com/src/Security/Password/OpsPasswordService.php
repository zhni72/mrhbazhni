<?php

declare(strict_types=1);

namespace App\Security\Password;

use App\Security\Identity\OpsUser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class OpsPasswordService
{
    public function __construct(
        private readonly PasswordHasherFactoryInterface $factory,
        private readonly OpsPasswordPolicy $policy,
    ) {}

    public function hash(#[\SensitiveParameter] string $password): string
    {
        return $this->factory->getPasswordHasher(OpsUser::class)->hash($this->policy->validateForNewPassword($password));
    }

    public function verify(OpsUser $user, #[\SensitiveParameter] string $password): bool
    {
        if ($user->isSessionSnapshot()) {
            return false;
        }
        try {
            $normalized = $this->policy->normalize($password);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return $this->factory->getPasswordHasher($user)->verify($user->getPassword(), $normalized);
    }

    public function needsRehash(OpsUser $user): bool
    {
        return !$user->isSessionSnapshot() && $this->factory->getPasswordHasher($user)->needsRehash($user->getPassword());
    }
}
