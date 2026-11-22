<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[Exclude]
final class OpsUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    private bool $sessionSnapshot = false;

    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly string $emailCanonical,
        #[\SensitiveParameter] private string $passwordHash,
        public readonly OpsUserStatus $status,
        public readonly string $displayName,
        public readonly int $securityVersion,
        public readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $updatedAt,
        public readonly ?\DateTimeImmutable $lastLoginAt,
        public readonly ?\DateTimeImmutable $credentialsChangedAt,
    ) {
        self::assertId($id);
        if ($securityVersion < 1 || $passwordHash === '') {
            throw new \InvalidArgumentException('Invalid identity security state.');
        }
        foreach ([$createdAt, $updatedAt, $lastLoginAt, $credentialsChangedAt] as $date) {
            if ($date !== null && $date->getTimezone()->getName() !== 'UTC') {
                throw new \InvalidArgumentException('Identity timestamps must be explicit UTC.');
            }
        }
    }

    public static function assertId(string $id): void
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id)
            || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
            throw new \InvalidArgumentException('Invalid identity identifier.');
        }
    }

    public function getUserIdentifier(): string { return $this->emailCanonical; }
    public function getRoles(): array { return ['ROLE_OPS_USER']; }
    #[\Deprecated]
    public function eraseCredentials(): void {}
    public function getPassword(): string { return $this->passwordHash; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function isSessionSnapshot(): bool { return $this->sessionSnapshot; }

    // Symfony PasswordUpgraderInterface requires synchronizing the supplied instance.
    // This is a rehash only: identity/version/credential-change time cannot be mutated.
    public function applyPasswordUpgrade(#[\SensitiveParameter] string $hash, \DateTimeImmutable $at): void
    {
        if ($this->sessionSnapshot || $hash === '' || $at->getTimezone()->getName() !== 'UTC') {
            throw new \LogicException('Cannot upgrade this identity snapshot.');
        }
        $this->passwordHash = $hash;
        $this->updatedAt = $at;
    }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $this->status === OpsUserStatus::ACTIVE
            && $user->status === OpsUserStatus::ACTIVE
            && $this->id === $user->id
            && $this->emailCanonical === $user->emailCanonical
            && $this->securityVersion === $user->securityVersion
            && $this->credentialsChangedAt == $user->credentialsChangedAt
            && hash_equals($this->passwordFingerprint(), $user->passwordFingerprint());
    }

    private function passwordFingerprint(): string
    {
        return $this->sessionSnapshot ? $this->passwordHash : hash('crc32c', $this->passwordHash);
    }

    public function __serialize(): array
    {
        return [
            'id' => $this->id, 'email' => $this->email, 'emailCanonical' => $this->emailCanonical,
            'passwordFingerprint' => $this->passwordFingerprint(), 'status' => $this->status->value,
            'displayName' => $this->displayName, 'securityVersion' => $this->securityVersion,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'lastLoginAt' => $this->lastLoginAt, 'credentialsChangedAt' => $this->credentialsChangedAt,
        ];
    }

    public function __unserialize(array $data): void
    {
        if (!is_string($data['passwordFingerprint'] ?? null)
            || !preg_match('/^[0-9a-f]{8}$/D', $data['passwordFingerprint'])) {
            throw new \UnexpectedValueException('Invalid identity session snapshot.');
        }
        $this->__construct($data['id'], $data['email'], $data['emailCanonical'], $data['passwordFingerprint'],
            OpsUserStatus::from($data['status']), $data['displayName'], $data['securityVersion'],
            $data['createdAt'], $data['updatedAt'], $data['lastLoginAt'], $data['credentialsChangedAt']);
        $this->sessionSnapshot = true;
    }

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'status' => $this->status->value, 'securityVersion' => $this->securityVersion];
    }
}
