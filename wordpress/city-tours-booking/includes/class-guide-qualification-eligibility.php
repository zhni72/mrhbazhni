<?php
/** Shared, read-only guide certification rules for City and Organized. */
class CityToursGuideQualificationEligibility {
    private $business_date;

    public function __construct(?string $as_of = null) {
        $this->business_date = $as_of ?? (function_exists('current_datetime') ? current_datetime()->format('Y-m-d') : null);
    }

    public function parse_qualifications($storage): array {
        if ($storage === null || $storage === '') {
            return ['valid' => true, 'records' => [], 'errors' => []];
        }
        if (is_string($storage)) {
            $storage = json_decode($storage);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return ['valid' => false, 'records' => [], 'errors' => ['invalid_json']];
            }
        }
        if (!is_array($storage) || array_keys($storage) !== ($storage ? range(0, count($storage) - 1) : [])) {
            return ['valid' => false, 'records' => [], 'errors' => ['invalid_array_root']];
        }

        $records = [];
        foreach ($storage as $index => $raw) {
            $entry = $raw instanceof stdClass ? get_object_vars($raw) : $raw;
            $normalized = $this->normalize_qualification($entry);
            $records[] = [
                'index' => $index,
                'raw' => $raw,
                'valid' => $normalized['valid'],
                'supported' => $normalized['valid'] && $normalized['entry']['type'] === 'guide_certification',
                'entry' => $normalized['entry'],
                'errors' => $normalized['errors'],
            ];
        }
        return ['valid' => true, 'records' => $records, 'errors' => []];
    }

    public function normalize_qualification($entry): array {
        $invalid = ['valid' => false, 'entry' => null, 'errors' => ['invalid_entry']];
        if (!is_array($entry) || !isset($entry['type'], $entry['verification_status'])
            || !is_string($entry['type']) || trim($entry['type']) === ''
            || !in_array($entry['verification_status'], ['pending', 'verified', 'rejected'], true)) {
            return $invalid;
        }
        $normalized = ['type' => $entry['type'], 'verification_status' => $entry['verification_status']];
        foreach (['label', 'issuer', 'reference', 'issued_date', 'expiry_date', 'verified_at', 'notes'] as $key) {
            $value = $entry[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                return $invalid;
            }
            $value = $value === null ? null : trim($value);
            if ($value === '') {
                $value = null;
            }
            if (in_array($key, ['issued_date', 'expiry_date'], true) && $value !== null && !self::valid_date($value)) {
                return ['valid' => false, 'entry' => null, 'errors' => ['invalid_' . $key]];
            }
            if ($key === 'verified_at' && $value !== null) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
                if (!$date || $date->format('Y-m-d H:i:s') !== $value || !self::valid_date(substr($value, 0, 10))) {
                    return ['valid' => false, 'entry' => null, 'errors' => ['invalid_verified_at']];
                }
            }
            $normalized[$key] = $value;
        }
        if ($normalized['issued_date'] !== null && $normalized['expiry_date'] !== null
            && $normalized['expiry_date'] < $normalized['issued_date']) {
            return ['valid' => false, 'entry' => null, 'errors' => ['expiry_before_issued_date']];
        }
        return ['valid' => true, 'entry' => $normalized, 'errors' => []];
    }

    public function get_certification_status(array $guide): array {
        $result = ['eligible' => false, 'code' => 'none', 'certification' => null];
        // City uses status; a contradictory legacy is_active flag fails closed.
        if (($guide['status'] ?? null) !== 'active'
            || (array_key_exists('is_active', $guide) && !in_array($guide['is_active'], [1, '1', true], true))) {
            $result['code'] = 'inactive';
            return $result;
        }
        $parsed = $this->parse_qualifications($guide['qualifications'] ?? null);
        if (!$parsed['valid'] || $this->business_date === null || !self::valid_date($this->business_date)) {
            $result['code'] = 'invalid';
            return $result;
        }
        $seen = [];
        foreach ($parsed['records'] as $record) {
            if (!$record['valid']) {
                $seen['invalid'] = true;
                continue;
            }
            if (!$record['supported']) {
                continue;
            }
            $entry = $record['entry'];
            if ($entry['verification_status'] === 'verified') {
                if ($entry['expiry_date'] === null || $entry['expiry_date'] >= $this->business_date) {
                    return ['eligible' => true, 'code' => 'eligible', 'certification' => $entry];
                }
                $seen['expired'] = true;
            } else {
                $seen[$entry['verification_status']] = true;
            }
        }
        // A valid independent certification wins above; otherwise invalid > expired > rejected > pending.
        foreach (['invalid', 'expired', 'rejected', 'pending'] as $code) {
            if (isset($seen[$code])) {
                $result['code'] = $code;
                break;
            }
        }
        return $result;
    }

    public function get_valid_certification(array $guide): ?array {
        return $this->get_certification_status($guide)['certification'];
    }

    public function is_certified_guide_eligible(array $guide): bool {
        return $this->get_certification_status($guide)['eligible'];
    }

    public static function status_label(string $code): string {
        $labels = ['eligible' => 'Verified / Eligible', 'inactive' => 'Inactive', 'none' => 'Not configured',
            'pending' => 'Pending', 'rejected' => 'Rejected', 'expired' => 'Expired', 'invalid' => 'Invalid'];
        return $labels[$code] ?? 'Invalid';
    }

    private static function valid_date(string $value): bool {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }
}
