<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Tours\{TourCatalog, TourOperationalData};
use App\Tours\Api\{PreparedApiTourCatalog, ToursApiClient, ToursApiException};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class HttpTourCatalog implements TourCatalog
{
    private bool $unavailable = false;
    private PreparedApiTourCatalog $catalog;

    public function __construct(private readonly HttpToursConfiguration $configuration, ToursApiClient $api)
    {
        $this->catalog = new PreparedApiTourCatalog($api, $configuration->enabled);
    }

    public function isAvailable(): bool { return $this->configuration->enabled && !$this->unavailable; }

    public function all(): array
    {
        try { $rows = $this->catalog->all(); $this->unavailable = false; return $rows; }
        catch (ToursApiException) { $this->unavailable = true; return []; }
    }

    public function find(string $tourId): ?TourOperationalData
    {
        try { $tour = $this->catalog->find($tourId); $this->unavailable = false; return $tour; }
        catch (ToursApiException $error) { $this->unavailable = true; throw new ToursApiException($error->reason); }
    }
}
