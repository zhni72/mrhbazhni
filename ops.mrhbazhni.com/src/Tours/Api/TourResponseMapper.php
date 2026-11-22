<?php

declare(strict_types=1);

namespace App\Tours\Api;

use App\Tours\{ProvisioningState, TourOperationalData, TourType};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class TourResponseMapper
{
    public function tour(#[\SensitiveParameter] array $body): AuthoritativeTour
    {
        $row = WireFormat::object($body, ['id', 'operational_label', 'type', 'operational_status', 'provisioning_state',
            'product_id', 'duration_minutes', 'min_capacity', 'max_capacity', 'adult_price', 'child_price', 'currency',
            'slots', 'departures', 'pickups', 'revision', 'timezone']);
        $type = is_string($row['type']) ? TourType::tryFrom($row['type']) : null;
        $state = is_string($row['provisioning_state']) ? ProvisioningState::tryFrom($row['provisioning_state']) : null;
        if ($type === null || $type === TourType::UNKNOWN || $state === null) WireFormat::reject();
        $adult = $row['adult_price'] === null ? null : WireFormat::money($row['adult_price']);
        $child = $row['child_price'] === null ? null : WireFormat::money($row['child_price']);
        $currency = $row['currency'];
        if ($currency !== null && (!is_string($currency) || !preg_match('/\A[A-Z]{3}\z/D', $currency))) WireFormat::reject();
        if (($adult !== null || $child !== null) && $currency === null) WireFormat::reject();
        $timezone = WireFormat::text($row['timezone']);
        return new AuthoritativeTour(new TourOperationalData(
            WireFormat::id($row['id']), WireFormat::text($row['operational_label']), $type,
            $row['operational_status'] === null ? null : WireFormat::status($row['operational_status']), $state,
            $row['product_id'] === null ? null : WireFormat::id($row['product_id']),
            $row['duration_minutes'] === null ? null : WireFormat::positive($row['duration_minutes']),
            $row['min_capacity'] === null ? null : WireFormat::positive($row['min_capacity']),
            $row['max_capacity'] === null ? null : WireFormat::positive($row['max_capacity']),
            $adult, $child, $currency,
            $this->rows($row['slots'], 'slot'), $this->rows($row['departures'], 'departure'), $this->rows($row['pickups'], 'pickup'),
        ), WireFormat::revision($row['revision']), $timezone);
    }

    public function page(#[\SensitiveParameter] array $body): TourCatalogPage
    {
        $row = WireFormat::object($body, ['items', 'next_cursor']);
        $items = [];
        foreach (WireFormat::items($row['items'], 100) as $item) {
            if (!is_array($item)) WireFormat::reject();
            $items[] = $this->tour($item);
        }
        return new TourCatalogPage($items, WireFormat::cursor($row['next_cursor']));
    }

    private function rows(#[\SensitiveParameter] mixed $rows, string $kind): array
    {
        $result = []; $ids = [];
        foreach (WireFormat::items($rows) as $raw) {
            $fields = match ($kind) {
                'slot' => ['id', 'start_time', 'end_time', 'status'],
                'departure' => ['id', 'departure_date', 'reference_start_time', 'capacity_total', 'status'],
                'pickup' => ['id', 'city', 'meeting_point', 'pickup_time'],
            };
            $row = WireFormat::object($raw, $fields);
            $id = WireFormat::id($row['id']);
            if (isset($ids[$id])) WireFormat::reject();
            $ids[$id] = true;
            $result[] = match ($kind) {
                'slot' => ['id' => $id, 'start_time' => WireFormat::clock($row['start_time']),
                    'end_time' => WireFormat::clock($row['end_time']), 'status' => WireFormat::status($row['status'])],
                'departure' => ['id' => $id, 'departure_date' => WireFormat::date($row['departure_date']),
                    'reference_start_time' => WireFormat::clock($row['reference_start_time']),
                    'capacity_total' => WireFormat::positive($row['capacity_total']), 'status' => $this->departureStatus($row['status'])],
                'pickup' => ['id' => $id, 'city' => WireFormat::text($row['city']),
                    'meeting_point' => WireFormat::text($row['meeting_point']), 'pickup_time' => WireFormat::clock($row['pickup_time'])],
            };
        }
        return $result;
    }

    private function departureStatus(mixed $status): string
    {
        if (!in_array($status, ['open', 'confirmed', 'closed', 'cancelled'], true)) WireFormat::reject();
        return $status;
    }
}
