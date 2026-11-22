<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** @implements UserProviderInterface<OpsUser> */
final class OpsUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private readonly OpsUserRepository $repository,
        private readonly OpsEmailCanonicalizer $canonicalizer,
        private readonly ClockInterface $clock,
    ) {}

    public function loadUserByIdentifier(string $identifier): OpsUser
    {
        try {
            $canonical = $this->canonicalizer->canonicalize($identifier);
        } catch (\InvalidArgumentException) {
            throw new UserNotFoundException('Unable to authenticate.');
        }

        return $this->repository->findByCanonicalEmail($canonical) ?? throw new UserNotFoundException('Unable to authenticate.');
    }

    public function refreshUser(UserInterface $user): OpsUser
    {
        if (!$user instanceof OpsUser) {
            throw new UnsupportedUserException('Unsupported identity.');
        }

        return $this->repository->findById($user->id) ?? throw new UserNotFoundException('Unable to authenticate.');
    }

    public function supportsClass(string $class): bool { return $class === OpsUser::class; }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, #[\SensitiveParameter] string $newHashedPassword): void
    {
        if (!$user instanceof OpsUser) {
            throw new UnsupportedUserException('Unsupported identity.');
        }
        $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        try {
            if ($this->repository->upgradePasswordHash($user, $newHashedPassword, $at)) {
                $user->applyPasswordUpgrade($newHashedPassword, $at);
            }
        } catch (DbalException) {
            // Rehash is opportunistic; never log the credential or SQL parameters.
        }
    }
}
