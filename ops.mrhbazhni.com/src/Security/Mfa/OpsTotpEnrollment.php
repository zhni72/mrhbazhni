<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsTotpEnrollment
{
    public function __construct(
        public string $id, public string $userId, public OpsTotpStatus $status,
        public OpsEncryptedMfaSecret $secret, public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt, public ?\DateTimeImmutable $confirmedAt,
    ) {
        OpsUser::assertId($id);
        OpsUser::assertId($userId);
    }

    public function __debugInfo(): array { return ['id' => $this->id, 'userId' => $this->userId, 'status' => $this->status->value]; }
}
