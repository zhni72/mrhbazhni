<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class OpsUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof OpsUser || $user->status !== OpsUserStatus::ACTIVE) {
            throw new CustomUserMessageAccountStatusException('Unable to authenticate.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        $this->checkPreAuth($user);
    }
}
