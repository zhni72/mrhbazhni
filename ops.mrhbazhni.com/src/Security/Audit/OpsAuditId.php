<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpsAuditId
{
    private function __construct(private string $binary) {}

    public static function generate(): self
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return new self($bytes);
    }

    public function bytes(): string { return $this->binary; }

    public function toString(): string
    {
        $hex = bin2hex($this->binary);
        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Audit identifiers must be generated server-side.');
    }
}
