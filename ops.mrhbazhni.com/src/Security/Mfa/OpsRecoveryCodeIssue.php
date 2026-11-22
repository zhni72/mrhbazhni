<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class OpsRecoveryCodeIssue
{
    private ?\Closure $display;

    public function __construct(#[\SensitiveParameter] array $canonicalCodes, public readonly bool $regenerated)
    {
        if (count($canonicalCodes) !== 10 || count(array_unique($canonicalCodes)) !== 10) {
            throw new \InvalidArgumentException('Invalid recovery issuance.');
        }
        $codes = array_map(OpsRecoveryCodeFormat::display(...), $canonicalCodes);
        // Closure storage prevents accidental object-property/debug exports of secrets.
        $this->display = static fn (): array => $codes;
    }

    public function takeDisplayCodes(): array
    {
        $display = $this->display ?? throw new \LogicException('Recovery display already consumed.');
        $this->display = null;
        return $display();
    }

    public function __debugInfo(): array { return ['regenerated' => $this->regenerated, 'display_available' => $this->display !== null]; }
    public function __serialize(): array { throw new \LogicException('Recovery issuance must never be serialized.'); }
    private function __clone() {}
}
