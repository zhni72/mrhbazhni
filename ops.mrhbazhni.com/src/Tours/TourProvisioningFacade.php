<?php

declare(strict_types=1);

namespace App\Tours;

final class TourProvisioningFacade
{
    public function __construct(
        private readonly ClassicTourProvisioningService $classic,
        private readonly OrganizedTripProvisioningService $organized,
    ) {}

    public function stateFor(TourOperationalData $tour): ProvisioningState
    {
        if ($tour->type === TourType::UNKNOWN) return ProvisioningState::UNKNOWN;
        return $this->isAvailable($tour->type) ? $tour->provisioningState : ProvisioningState::BACKEND_UNAVAILABLE;
    }

    public function canProvision(TourOperationalData $tour): bool
    {
        return $tour->type !== TourType::UNKNOWN
            && $tour->provisioningState === ProvisioningState::READY
            && $this->isAvailable($tour->type);
    }

    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        try {
            return match ($tour->type) {
                TourType::CLASSIC => $this->classic->provision($tour),
                TourType::ORGANIZED => $this->organized->provision($tour),
                TourType::UNKNOWN => ProvisioningResult::UNKNOWN_TYPE,
            };
        } catch (ProvisioningObservation $observation) {
            throw $observation;
        } catch (\Throwable) {
            return ProvisioningResult::BACKEND_UNAVAILABLE;
        }
    }

    private function isAvailable(TourType $type): bool
    {
        try {
            return match ($type) {
                TourType::CLASSIC => $this->classic->isAvailable(),
                TourType::ORGANIZED => $this->organized->isAvailable(),
                TourType::UNKNOWN => false,
            };
        } catch (\Throwable) {
            return false;
        }
    }
}
