<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use App\Security\Identity\OpsUser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class OpsPasswordCostEqualizer
{
    public function __construct(private readonly PasswordHasherFactoryInterface $factory) {}

    public function consume(): void
    {
        // Comparable current hasher cost, not mathematically constant timing.
        // Nothing is stored and no fake account is created.
        $this->factory->getPasswordHasher(OpsUser::class)->hash(bin2hex(random_bytes(32)));
    }
}
