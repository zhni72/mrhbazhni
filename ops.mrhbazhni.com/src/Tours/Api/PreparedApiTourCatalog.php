<?php

declare(strict_types=1);

namespace App\Tours\Api;

use App\Tours\{TourCatalog, TourOperationalData};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Not bound in 3A1. Opt-in is constructor-only for contract tests/future approved wiring. */
#[Exclude]
final class PreparedApiTourCatalog implements TourCatalog
{
    public function __construct(private readonly ToursApiClient $api, private readonly bool $enabled = false) {}

    public function isAvailable(): bool { return $this->enabled; }

    public function all(): array
    {
        if (!$this->enabled) return [];
        $items = []; $seen = []; $cursors = []; $cursor = null;
        for ($page = 0; $page < 50; ++$page) {
            $result = $this->api->catalog($cursor, 100);
            foreach ($result->items as $tour) {
                if (isset($seen[$tour->data->id])) WireFormat::reject();
                $seen[$tour->data->id] = true;
                $items[] = $tour->data;
            }
            $cursor = $result->nextCursor;
            if ($cursor === null) return $items;
            if (isset($cursors[$cursor])) WireFormat::reject();
            $cursors[$cursor] = true;
        }
        WireFormat::reject();
    }

    public function find(string $tourId): ?TourOperationalData
    {
        if (!$this->enabled) return null;
        try { return $this->api->tour($tourId)->data; }
        catch (ToursApiException $exception) {
            if ($exception->reason === ApiErrorCode::TOUR_NOT_FOUND) return null;
            throw $exception;
        }
    }
}
