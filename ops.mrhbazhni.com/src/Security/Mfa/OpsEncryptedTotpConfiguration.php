<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Scheb\TwoFactorBundle\Model\Totp\{TotpConfiguration, TotpConfigurationInterface};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsEncryptedTotpConfiguration implements TotpConfigurationInterface
{
    public const DIGITS = 6;
    public const PERIOD = 30;
    public const ALGORITHM = TotpConfiguration::ALGORITHM_SHA1;

    public function __construct(private string $userId, private OpsEncryptedMfaSecret $material, private OpsMfaSecretCipher $cipher) {}
    // The only plaintext boundary: Scheb/OTPHP verification may read it here.
    public function getSecret(): string { return $this->cipher->decrypt($this->userId, $this->material); }
    public function getAlgorithm(): string { return self::ALGORITHM; }
    public function getPeriod(): int { return self::PERIOD; }
    public function getDigits(): int { return self::DIGITS; }
    public function __debugInfo(): array { return ['userId' => $this->userId, 'period' => self::PERIOD, 'digits' => self::DIGITS]; }
    public function __serialize(): array { throw new \LogicException('Transient TOTP configuration cannot be serialized.'); }
}
