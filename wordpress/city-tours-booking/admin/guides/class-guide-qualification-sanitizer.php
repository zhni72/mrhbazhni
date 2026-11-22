<?php
require_once __DIR__ . '/../../includes/class-guide-qualification-eligibility.php';

/** Validates privileged form input without performing persistence. */
class CityToursGuideQualificationSanitizer {
    public static function normalize_submission($rows, $existing, ?string $utc_now = null): array {
        $rules = new CityToursGuideQualificationEligibility();
        $parsed = $rules->parse_qualifications($existing);
        if (!$parsed['valid'] || !is_array($rows)) {
            return self::failure('Invalid qualification storage or submitted rows. Existing qualifications were preserved.');
        }
        $entries = array_map(static function ($record) { return $record['raw']; }, $parsed['records']);
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['type'] ?? null) !== 'guide_certification'
                || !in_array($row['verification_status'] ?? null, ['pending', 'verified', 'rejected'], true)) {
                return self::failure('Each qualification needs a supported type and a valid verification status.');
            }
            $index = $row['existing_index'] ?? '';
            if (!is_string($index) && !is_int($index)) {
                return self::failure('Invalid qualification history index.');
            }
            $previous = null;
            if ((string) $index !== '') {
                if (!ctype_digit((string) $index) || !isset($parsed['records'][(int) $index]) || isset($seen[(int) $index])) {
                    return self::failure('Invalid or duplicate qualification history index.');
                }
                $record = $parsed['records'][(int) $index];
                if (!$record['valid'] || !$record['supported']) {
                    return self::failure('Unrecognized history cannot be overwritten through this form.');
                }
                $seen[(int) $index] = true;
                $previous = $record['entry'];
            }
            $entry = ['type' => 'guide_certification', 'verification_status' => $row['verification_status']];
            foreach (['label', 'issuer', 'reference', 'issued_date', 'expiry_date', 'notes'] as $key) {
                $value = $row[$key] ?? null;
                if ($value !== null && !is_string($value)) {
                    return self::failure('Qualification fields must contain text, not arrays or objects.');
                }
                $value = $value ?? '';
                if (!in_array($key, ['issued_date', 'expiry_date'], true)) {
                    $value = $key === 'notes' ? sanitize_textarea_field($value) : sanitize_text_field($value);
                }
                $entry[$key] = trim($value) === '' ? null : trim($value);
            }
            $entry['verified_at'] = null;
            if ($entry['verification_status'] === 'verified') {
                $entry['verified_at'] = $previous !== null && $previous['verification_status'] === 'verified'
                    ? $previous['verified_at']
                    : ($utc_now ?? gmdate('Y-m-d H:i:s'));
            }
            $normalized = $rules->normalize_qualification($entry);
            if (!$normalized['valid']) {
                return self::failure('Invalid qualification dates: ' . implode(', ', $normalized['errors']) . '.');
            }
            if ($previous !== null) {
                $entries[(int) $index] = $normalized['entry'];
            } else {
                $entries[] = $normalized['entry'];
            }
        }
        foreach ($parsed['records'] as $record) {
            if ($record['valid'] && $record['supported'] && !isset($seen[$record['index']])) {
                return self::failure('Saved qualification history cannot be removed. Change its verification status instead.');
            }
        }
        $json = empty($entries) ? null : wp_json_encode(array_values($entries));
        if ($json === false) {
            return self::failure('Unable to encode qualifications. Existing qualifications were preserved.');
        }
        return ['success' => true, 'json' => $json, 'errors' => []];
    }

    private static function failure(string $message): array {
        return ['success' => false, 'json' => null, 'errors' => [$message]];
    }
}
