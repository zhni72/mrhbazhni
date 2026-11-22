<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\{TwoFactorFormRendererInterface, TwoFactorProviderInterface};
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;

// Keep the persisted security token's OpsUser unchanged; the adapter is request-local.
final class OpsTotpProvider implements TwoFactorProviderInterface
{
    public function __construct(
        private readonly TwoFactorProviderInterface $inner,
        private readonly OpsTotpVerificationFactory $identities,
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsTotpReplacementRepository $replacements,
    ) {}

    public function beginAuthentication(AuthenticationContextInterface $context): bool
    {
        $user = $context->getUser();
        if (!$user instanceof OpsUser) return false;
        $user = $this->guard->fresh($user);
        $identity = $this->identities->forVerification($user);
        // A quarantined projection can enter the challenge for saved codes only.
        return $identity !== null ? $identity->isTotpAuthenticationEnabled() : $this->replacements->hasQuarantinedFactor($user->id);
    }

    public function needsPreparation(): bool { return false; }
    public function prepareAuthentication(object $user): void {}
    public function getFormRenderer(): TwoFactorFormRendererInterface { return $this->inner->getFormRenderer(); }

    public function validateAuthenticationCode(object $user, string $authenticationCode): bool
    {
        try {
            if (!$user instanceof OpsUser) return false;
            $identity = $this->identities->forVerification($this->guard->fresh($user));
            return $identity !== null && $identity->isTotpAuthenticationEnabled()
                && $this->inner->validateAuthenticationCode($identity, $authenticationCode);
        } catch (\Throwable) {
            throw new InvalidTwoFactorCodeException(InvalidTwoFactorCodeException::MESSAGE);
        }
    }
}
