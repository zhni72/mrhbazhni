<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ProvisioningCommand
{
    public function __construct(public string $operationId, public string $tourId, public string $expectedRevision)
    {
        try {
            WireFormat::operationId($operationId); WireFormat::id($tourId); WireFormat::revision($expectedRevision);
        } catch (ToursApiException) {
            throw new ToursApiException(ApiErrorCode::INVALID_REQUEST);
        }
    }

    /** Caller must durably retain this identity before any future transmission. */
    public static function plan(AuthoritativeTour $tour): self
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        return new self($id, $tour->data->id, $tour->revision);
    }

    public function body(): array { return ['tour_id' => $this->tourId, 'expected_revision' => $this->expectedRevision]; }
    public function path(): string { return '/v1/provisioning-operations/'.$this->operationId; }
}
