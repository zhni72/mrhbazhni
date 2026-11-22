<?php

declare(strict_types=1);

namespace App\Tours\Api;

use App\Tours\{ClassicTourProvisioningBackend, ProvisioningResult, TourOperationalData, TourType};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class PreparedClassicTourBackend implements ClassicTourProvisioningBackend
{
    public function isAvailable(): bool { return false; }

    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        return ProvisioningResult::BACKEND_UNAVAILABLE;
    }

    public function command(AuthoritativeTour $tour, string $operationId): ProvisioningCommand
    {
        if ($tour->data->type !== TourType::CLASSIC) throw new ToursApiException(ApiErrorCode::UNKNOWN_TOUR_TYPE);
        return new ProvisioningCommand($operationId, $tour->data->id, $tour->revision);
    }
}
