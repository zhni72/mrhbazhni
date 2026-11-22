<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;

final class OpsTotpVerificationFactory
{
    public function __construct(private readonly OpsTotpRepository $repository, private readonly OpsMfaSecretCipher $cipher) {}
    public function forVerification(OpsUser $user): ?OpsTotpVerificationIdentity
    {
        $row = $this->repository->findByUserId($user->id);
        return $row === null || $row->status === OpsTotpStatus::REVOKED ? null
            : new OpsTotpVerificationIdentity($user, $row, $this->cipher);
    }
}
