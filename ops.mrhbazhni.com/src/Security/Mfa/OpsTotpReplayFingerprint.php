<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsTotpReplayFingerprint
{
    private \Closure $bytesResolver;

    public function __construct(#[\SensitiveParameter] string $bytes, public int $keyVersion)
    {
        if (strlen($bytes) !== 32 || $keyVersion < 1) throw new \InvalidArgumentException('Invalid replay fingerprint.');
        $this->bytesResolver = static fn(): string => $bytes;
    }

    public function bytes(): string { return ($this->bytesResolver)(); }
    public function __debugInfo(): array { return ['keyVersion' => $this->keyVersion]; }
    public function __serialize(): array { throw new \LogicException('Replay material cannot be serialized.'); }
}
