<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\{ApiProblem, AuthoritativeTourRepository, Command, ErrorCode};

/** Read-only operational snapshot. Product facts are an explicit projection, not WordPress tables. */
final class LegacyOperationalTourRepository implements AuthoritativeTourRepository
{
    public function __construct(private Connection $source,private ?WpTourFactsRepository $wpFacts=null) {}

    public function page(?string $cursor, int $limit): array
    {
        if ($limit < 1 || $limit > 100 || ($cursor !== null && !preg_match('/\Aafter_([1-9][0-9]{0,19})\z/D', $cursor, $match))) {
            throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        }
        $after = $cursor === null ? '0' : $match[1];
        return $this->snapshot(function () use ($after, $limit): array {
            $ids = $this->source->fetchFirstColumn('SELECT tour_id FROM tours WHERE tour_id > :after ORDER BY tour_id LIMIT '.($limit + 1), ['after' => $after]);
            $more = count($ids) > $limit;
            $items = [];
            foreach (array_slice($ids, 0, $limit) as $id) $items[] = $this->read((string) $id) ?? throw new \UnexpectedValueException();
            return ['items' => $items, 'next_cursor' => $more ? 'after_'.end($items)['id'] : null];
        });
    }

    public function find(string $tourId): ?array
    {
        Command::assertTourId($tourId);
        return $this->snapshot(fn (): ?array => $this->read($tourId));
    }

    private function read(string $id): ?array
    {
        $tour = $this->source->fetchAssociative('SELECT tour_id, wc_product_id, name, ville, duration_minutes, min_capacity, max_capacity, base_price_adult, base_price_child, status FROM tours WHERE tour_id = :id', ['id' => $id]);
        if ($tour === false) return null;
        $productId = $this->id($tour['wc_product_id']);
        if ((int) $this->source->fetchOne('SELECT COUNT(*) FROM tours WHERE wc_product_id = :id', ['id' => $productId]) !== 1) throw new \UnexpectedValueException();
        $projection=$this->wpFacts?->find($id);
        $facts = $this->wpFacts===null ? $this->source->fetchAssociative('SELECT wc_product_id, product_type, experience_type, currency, timezone, published, purchasable, in_stock, catalog_price, provenance FROM legacy_product_operational_facts WHERE wc_product_id = :id', ['id' => $productId]) : $this->projectedFacts($projection,$productId);
        if ($facts === false || $facts['provenance'] !== 'verified_wp_operational_v1') throw new \UnexpectedValueException();
        $type = self::classify($facts['product_type'], $facts['experience_type']);
        if ($type === 'UNKNOWN') throw new \UnexpectedValueException();
        if (!preg_match('/\A[A-Z]{3}\z/D', (string) $facts['currency'])) throw new \UnexpectedValueException();
        if (!in_array($this->text($facts['timezone']), \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) throw new \UnexpectedValueException();
        foreach (['published', 'purchasable', 'in_stock'] as $key) if (!in_array((string) $facts[$key], ['0', '1'], true)) throw new \UnexpectedValueException();
        $this->money($facts['catalog_price']);
        $slots = $this->rows('SELECT slot_id, start_time, end_time, week_days, status FROM time_slots WHERE tour_id = :id ORDER BY slot_id LIMIT 1001', $id);
        $departures = $this->rows('SELECT departure_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status FROM tour_departures WHERE tour_id = :id ORDER BY departure_id LIMIT 1001', $id);
        $pickups = $this->rows('SELECT pickup_id, city, meeting_point, address, pickup_time, arrival_before_minutes, note, sort_order, status FROM tour_pickup_points WHERE tour_id = :id ORDER BY pickup_id LIMIT 1001', $id);
        $seasons = $this->rows('SELECT season_name, season_type, start_date, end_date, adult_price, child_price, multiplier, status FROM tour_seasonal_pricing WHERE tour_id = :id LIMIT 1001', $id);
        $rules = $this->rows('SELECT rule_id, rule_type, min_people, max_people, adjustment_type, adjustment_value, start_date, end_date FROM pricing_rules WHERE tour_id = :id ORDER BY rule_id LIMIT 1001', $id);
        $wire = ['id' => $this->id($tour['tour_id']), 'product_id' => $productId,
            'operational_label' => $this->text($tour['name']), 'type' => $type,
            'operational_status' => $this->status($tour['status']), 'provisioning_state' => 'BACKEND_UNAVAILABLE',
            'duration_minutes' => $this->positive($tour['duration_minutes']),
            'min_capacity' => $this->positive($tour['min_capacity']), 'max_capacity' => $this->positive($tour['max_capacity']),
            'adult_price' => $this->money($tour['base_price_adult']), 'child_price' => $this->money($tour['base_price_child']),
            'currency' => $facts['currency'], 'timezone' => $facts['timezone'],
            'slots' => array_map(fn (array $s): array => ['id' => $this->id($s['slot_id']), 'start_time' => $this->clock($s['start_time']), 'end_time' => $this->clock($s['end_time']), 'status' => $this->status($s['status'])], $slots),
            'departures' => array_map(function (array $d): array {
                if (!in_array($d['status'], ['open', 'confirmed', 'closed', 'cancelled'], true)) throw new \UnexpectedValueException();
                return ['id' => $this->id($d['departure_id']), 'departure_date' => $this->date($d['departure_date']), 'reference_start_time' => $this->clock($d['reference_start_time']), 'capacity_total' => $this->positive($d['capacity_total']), 'status' => $d['status']];
            }, $departures),
            'pickups' => array_map(fn (array $p): array => ['id' => $this->id($p['pickup_id']), 'city' => $this->text($p['city']), 'meeting_point' => $this->text($p['meeting_point']), 'pickup_time' => $this->clock($p['pickup_time'])], $pickups)];
        // Raw operational eligibility/settings are included even when deliberately absent from V1 wire.
        $wire['revision'] = 'op1_'.hash('sha256', json_encode(self::canonical(['tour' => $tour, 'facts' => $facts, 'slots' => $slots, 'departures' => $departures, 'pickups' => $pickups, 'seasons' => $seasons, 'rules' => $rules]), JSON_THROW_ON_ERROR));
        if($this->wpFacts!==null && $this->wpFacts->find($id)?->payload['source_sequence']!==$projection?->payload['source_sequence']) throw new \UnexpectedValueException();
        return $wire;
    }

    public static function classify(mixed $productType, mixed $experienceType): string
    {
        return \Mrhbazhni\ToursApi\Domain\AuthoritativeTourTypeResolver::resolve($productType,$experienceType);
    }

    private function projectedFacts(?\Mrhbazhni\ToursApi\Domain\WpTourFactsSnapshot $snapshot,string $productId): array
    {
        $p=$snapshot?->payload;
        if($p===null || !$p['product_exists'] || $p['product_id']!==$productId)throw new \UnexpectedValueException();
        return ['wc_product_id'=>$p['product_id'],'product_type'=>$p['wc_product_type'],'experience_type'=>$p['experience_type'],'currency'=>$p['currency'],'timezone'=>$p['timezone'],'published'=>(int)$p['published'],'purchasable'=>(int)$p['purchasable'],'in_stock'=>(int)$p['in_stock'],'catalog_price'=>$p['catalog_price'],'provenance'=>'verified_wp_operational_v1','source_revision'=>$p['source_revision']];
    }

    private function rows(string $sql, string $id): array
    {
        $rows = $this->source->fetchAllAssociative($sql, ['id' => $id]);
        if (count($rows) > 1000) throw new \UnexpectedValueException();
        return $rows;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value === null ? null : (string) $value;
        if (!array_is_list($value)) { ksort($value, SORT_STRING); return array_map(self::canonical(...), $value); }
        $value = array_map(self::canonical(...), $value);
        usort($value, static fn ($a, $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        return $value;
    }

    private function snapshot(callable $read): mixed
    {
        try {
            if ($this->source->isTransactionActive()) throw new \LogicException('Dedicated source connection required.');
            $this->source->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->source->executeStatement('SET TRANSACTION READ ONLY');
            $this->source->beginTransaction();
            $result = $read();
            $this->source->commit();
            return $result;
        } catch (\Throwable) {
            try { if ($this->source->isTransactionActive()) $this->source->rollBack(); } catch (\Throwable) { $this->source->close(); }
            throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
        }
    }

    private function id(mixed $v): string { $v = (string) $v; if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $v)) throw new \UnexpectedValueException(); return $v; }
    private function positive(mixed $v): int { $v = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]); if ($v === false) throw new \UnexpectedValueException(); return $v; }
    private function text(mixed $v): string { if (!is_string($v) || !preg_match('/\A(?!\s*\z)[^\x00-\x1F\x7F]{1,200}\z/uD', $v)) throw new \UnexpectedValueException(); return $v; }
    private function status(mixed $v): string { if (!is_string($v) || !preg_match('/\A[a-z][a-z_]{0,31}\z/D', $v)) throw new \UnexpectedValueException(); return $v; }
    private function money(mixed $v): string { $v = (string) $v; if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D', $v)) throw new \UnexpectedValueException(); return $v; }
    private function clock(mixed $v): string { if (!is_string($v) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/D', $v)) throw new \UnexpectedValueException(); return $v; }
    private function date(mixed $v): string { if (!is_string($v) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) throw new \UnexpectedValueException(); return $v; }
}
