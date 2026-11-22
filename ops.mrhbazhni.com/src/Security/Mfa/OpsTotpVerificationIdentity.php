<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Scheb\TwoFactorBundle\Model\Totp\{TotpConfigurationInterface, TwoFactorInterface};
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\User\UserInterface;

#[Exclude]
final class OpsTotpVerificationIdentity implements UserInterface, TwoFactorInterface
{
    private readonly string $userId;
    private readonly string $identifier;
    private bool $activationStaged = false;

    public function __construct(OpsUser $user, private readonly OpsTotpEnrollment $enrollment, private readonly OpsMfaSecretCipher $cipher)
    {
        if ($user->id !== $enrollment->userId) throw new \InvalidArgumentException('MFA identity mismatch.');
        $this->userId = $user->id;
        $this->identifier = $user->emailCanonical;
    }

    public function getUserIdentifier(): string { return $this->identifier; }
    public function getOpsUserId(): string { return $this->userId; }
    public function getRoles(): array { return ['ROLE_OPS_USER']; }
    #[\Deprecated]
    public function eraseCredentials(): void {}
    public function isTotpAuthenticationEnabled(): bool { return $this->enrollment->status === OpsTotpStatus::ACTIVE; }
    public function getTotpAuthenticationUsername(): ?string { return $this->identifier; }
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        return $this->enrollment->status === OpsTotpStatus::REVOKED ? null
            : new OpsEncryptedTotpConfiguration($this->userId, $this->enrollment->secret, $this->cipher);
    }

    // C4C3B must verify the code first; staging is never an authentication grant.
    public function stageActivationAfterVerification(): void
    {
        if ($this->enrollment->status !== OpsTotpStatus::PENDING) throw new \LogicException('MFA activation is not pending.');
        $this->activationStaged = true;
    }
    public function stagedActivation(): ?OpsTotpEnrollment { return $this->activationStaged ? $this->enrollment : null; }
    public function acknowledgePersistence(): void { $this->activationStaged = false; }
    public function __debugInfo(): array { return ['userId' => $this->userId, 'status' => $this->enrollment->status->value]; }
    public function __serialize(): array { throw new \LogicException('Transient MFA identity cannot be serialized.'); }
}
