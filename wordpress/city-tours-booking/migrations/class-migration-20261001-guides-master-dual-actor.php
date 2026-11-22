<?php
/**
 * Versioned migration for guides-master Organized Trip actors.
 *
 * This file intentionally has no side effects when included.
 *
 * @package MRHBAZHNI_BOOKING
 */

class CityToursMigration20261001GuidesMasterDualActor {
    public const VERSION = '20261001.1';

    /**
     * Add guide qualification storage and dual-actor Organized assignments.
     */
    public static function up(mysqli $db): array {
        $result = [
            'success' => false,
            'version' => self::VERSION,
            'created_or_verified' => [],
            'errors' => [],
        ];

        if (!self::is_valid_connection($db)) {
            $result['errors'][] = 'invalid_mysqli_connection';
            return $result;
        }

        $schema = self::current_schema($db);
        if ($schema === '') {
            $result['errors'][] = 'schema_unavailable';
            return $result;
        }

        $preflight = self::preflight($db, $schema);
        if (!$preflight['success']) {
            $result['errors'] = array_merge($result['errors'], $preflight['errors']);
            return $result;
        }

        $steps = self::planned_steps($db, $schema);
        foreach ($steps as $label => $sql) {
            if (!$db->query($sql)) {
                $result['errors'][] = $label . ': ' . $db->error;
                return $result;
            }

            $result['created_or_verified'][] = $label;
        }

        $verification = self::verify($db);
        $result['success'] = !empty($verification['success']);
        if (!$result['success']) {
            $result['errors'] = array_merge($result['errors'], $verification['errors'] ?? []);
        }

        return $result;
    }

    /**
     * Verify the migration schema without writing data.
     */
    public static function verify(mysqli $db): array {
        $result = [
            'success' => false,
            'version' => self::VERSION,
            'checks' => [],
            'errors' => [],
        ];

        if (!self::is_valid_connection($db)) {
            $result['errors'][] = 'invalid_mysqli_connection';
            return $result;
        }

        $schema = self::current_schema($db);
        if ($schema === '') {
            $result['errors'][] = 'schema_unavailable';
            return $result;
        }

        $preflight = self::preflight($db, $schema);
        if (!$preflight['success']) {
            $result['errors'] = array_merge($result['errors'], $preflight['errors']);
            return $result;
        }

        self::verify_guide_qualifications($db, $schema, $result);
        self::verify_column_nullable($db, $schema, 'organized_staff_assignments', 'staff_id', true, $result);
        self::verify_column($db, $schema, 'organized_staff_assignments', 'guide_id', 'int(11)', true, $result);
        self::verify_foreign_key($db, $schema, 'organized_staff_assignments', 'fk_osa_staff', 'staff_id', 'operational_staff', 'staff_id', $result);
        self::verify_foreign_key($db, $schema, 'organized_staff_assignments', 'fk_osa_guide', 'guide_id', 'guides', 'guide_id', $result);
        self::verify_indexes($db, $schema, 'organized_staff_assignments', ['uq_organized_staff_assignment', 'uq_osa_guide_assignment', 'idx_osa_guide_status'], $result);
        self::verify_check_constraint($db, $schema, 'organized_staff_assignments', 'chk_osa_exactly_one_actor', $result);

        $result['success'] = empty($result['errors']);
        return $result;
    }

    private static function planned_steps(mysqli $db, string $schema): array {
        $steps = [];

        if (!self::column_exists($db, $schema, 'guides', 'qualifications')) {
            $steps['guides.qualifications'] = "
                ALTER TABLE guides
                ADD COLUMN qualifications LONGTEXT
                    CHARACTER SET utf8mb4
                    COLLATE utf8mb4_bin
                    DEFAULT NULL
                    CHECK (json_valid(qualifications))
            ";
        }

        if (!self::column_exists($db, $schema, 'organized_staff_assignments', 'guide_id')) {
            $steps['organized_staff_assignments.guide_id'] = "
                ALTER TABLE organized_staff_assignments
                ADD COLUMN guide_id INT(11) NULL AFTER staff_id
            ";
        }

        $staff_column = self::column_info($db, $schema, 'organized_staff_assignments', 'staff_id');
        $staff_needs_nullable = (($staff_column['IS_NULLABLE'] ?? '') !== 'YES');
        $staff_fk = self::foreign_key_info($db, $schema, 'organized_staff_assignments', 'fk_osa_staff');
        $staff_fk_recreate_required = $staff_needs_nullable
            || !self::foreign_key_has_actor_contract($staff_fk, 'staff_id', 'operational_staff', 'staff_id');

        if (!empty($staff_fk) && $staff_fk_recreate_required) {
            $steps['organized_staff_assignments.drop_fk_osa_staff'] = "
                ALTER TABLE organized_staff_assignments
                DROP FOREIGN KEY fk_osa_staff
            ";
        }

        if ($staff_needs_nullable) {
            $steps['organized_staff_assignments.staff_id_nullable'] = "
                ALTER TABLE organized_staff_assignments
                MODIFY staff_id INT(11) NULL
            ";
        }

        if ($staff_fk_recreate_required) {
            $steps['organized_staff_assignments.fk_osa_staff'] = "
                ALTER TABLE organized_staff_assignments
                ADD CONSTRAINT fk_osa_staff
                    FOREIGN KEY (staff_id)
                    REFERENCES operational_staff(staff_id)
                    ON UPDATE RESTRICT
                    ON DELETE RESTRICT
            ";
        }

        $guide_fk = self::foreign_key_info($db, $schema, 'organized_staff_assignments', 'fk_osa_guide');
        if (!self::foreign_key_has_actor_contract($guide_fk, 'guide_id', 'guides', 'guide_id')) {
            if (!empty($guide_fk)) {
                $steps['organized_staff_assignments.drop_fk_osa_guide'] = "
                    ALTER TABLE organized_staff_assignments
                    DROP FOREIGN KEY fk_osa_guide
                ";
            }

            $steps['organized_staff_assignments.fk_osa_guide'] = "
                ALTER TABLE organized_staff_assignments
                ADD CONSTRAINT fk_osa_guide
                    FOREIGN KEY (guide_id)
                    REFERENCES guides(guide_id)
                    ON UPDATE RESTRICT
                    ON DELETE RESTRICT
            ";
        }

        if (!self::index_exists($db, $schema, 'organized_staff_assignments', 'uq_osa_guide_assignment')) {
            $steps['organized_staff_assignments.uq_osa_guide_assignment'] = "
                ALTER TABLE organized_staff_assignments
                ADD UNIQUE KEY uq_osa_guide_assignment (departure_id, guide_id, assignment_role)
            ";
        }

        if (!self::index_exists($db, $schema, 'organized_staff_assignments', 'idx_osa_guide_status')) {
            $steps['organized_staff_assignments.idx_osa_guide_status'] = "
                ALTER TABLE organized_staff_assignments
                ADD KEY idx_osa_guide_status (guide_id, status)
            ";
        }

        if (!self::check_constraint_exists($db, $schema, 'organized_staff_assignments', 'chk_osa_exactly_one_actor')) {
            $steps['organized_staff_assignments.chk_osa_exactly_one_actor'] = "
                ALTER TABLE organized_staff_assignments
                ADD CONSTRAINT chk_osa_exactly_one_actor
                CHECK (
                    (
                        staff_id IS NOT NULL
                        AND guide_id IS NULL
                    )
                    OR
                    (
                        staff_id IS NULL
                        AND guide_id IS NOT NULL
                    )
                )
            ";
        }

        return $steps;
    }

    private static function preflight(mysqli $db, string $schema): array {
        $result = [
            'success' => false,
            'errors' => [],
        ];

        foreach (['guides', 'organized_staff_assignments', 'operational_staff', 'tour_departures'] as $table) {
            if (!self::table_exists($db, $schema, $table)) {
                $result['errors'][] = $table . ':missing_table';
            }
        }

        if (!self::column_exists($db, $schema, 'guides', 'guide_id')) {
            $result['errors'][] = 'guides:missing_column:guide_id';
        }

        if (!self::column_exists($db, $schema, 'organized_staff_assignments', 'staff_id')) {
            $result['errors'][] = 'organized_staff_assignments:missing_column:staff_id';
        }

        if (!empty($result['errors'])) {
            return $result;
        }

        $guide_id = self::column_info($db, $schema, 'guides', 'guide_id');
        if (strtolower((string) ($guide_id['COLUMN_TYPE'] ?? '')) !== 'int(11)') {
            $result['errors'][] = 'guides:guide_id_type_mismatch';
        }

        $staff_id = self::column_info($db, $schema, 'organized_staff_assignments', 'staff_id');
        if (strtolower((string) ($staff_id['COLUMN_TYPE'] ?? '')) !== 'int(11)') {
            $result['errors'][] = 'organized_staff_assignments:staff_id_type_mismatch';
        }

        $result['success'] = empty($result['errors']);
        return $result;
    }

    private static function verify_guide_qualifications(mysqli $db, string $schema, array &$result): void {
        $column = self::column_info($db, $schema, 'guides', 'qualifications');
        $result['checks']['guides']['qualifications'] = $column;

        if (empty($column)) {
            $result['errors'][] = 'guides:missing_column:qualifications';
            return;
        }

        if (strtolower((string) ($column['DATA_TYPE'] ?? '')) !== 'longtext') {
            $result['errors'][] = 'guides:qualifications_type_mismatch';
        }

        if (($column['IS_NULLABLE'] ?? '') !== 'YES') {
            $result['errors'][] = 'guides:qualifications_not_nullable';
        }

        if (($column['CHARACTER_SET_NAME'] ?? '') !== 'utf8mb4') {
            $result['errors'][] = 'guides:qualifications_charset_mismatch';
        }

        if (($column['COLLATION_NAME'] ?? '') !== 'utf8mb4_bin') {
            $result['errors'][] = 'guides:qualifications_collation_mismatch';
        }
    }

    private static function verify_column(mysqli $db, string $schema, string $table, string $column, string $expected_type, bool $expected_nullable, array &$result): void {
        $info = self::column_info($db, $schema, $table, $column);
        $result['checks'][$table]['columns'][$column] = $info;

        if (empty($info)) {
            $result['errors'][] = $table . ':missing_column:' . $column;
            return;
        }

        if (strtolower((string) ($info['COLUMN_TYPE'] ?? '')) !== strtolower($expected_type)) {
            $result['errors'][] = $table . ':column_type_mismatch:' . $column;
        }

        $nullable = (($info['IS_NULLABLE'] ?? '') === 'YES');
        if ($nullable !== $expected_nullable) {
            $result['errors'][] = $table . ':column_nullable_mismatch:' . $column;
        }
    }

    private static function verify_column_nullable(mysqli $db, string $schema, string $table, string $column, bool $expected_nullable, array &$result): void {
        $info = self::column_info($db, $schema, $table, $column);
        $result['checks'][$table]['columns'][$column] = $info;

        if (empty($info)) {
            $result['errors'][] = $table . ':missing_column:' . $column;
            return;
        }

        $nullable = (($info['IS_NULLABLE'] ?? '') === 'YES');
        if ($nullable !== $expected_nullable) {
            $result['errors'][] = $table . ':column_nullable_mismatch:' . $column;
        }
    }

    private static function verify_indexes(mysqli $db, string $schema, string $table, array $expected_indexes, array &$result): void {
        $rows = self::select_rows(
            $db,
            "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "'"
        );

        $indexes = array_map(static function ($row) {
            return (string) ($row['INDEX_NAME'] ?? '');
        }, $rows);

        $result['checks'][$table]['indexes'] = $indexes;

        foreach ($expected_indexes as $index) {
            if (!in_array($index, $indexes, true)) {
                $result['errors'][] = $table . ':missing_index:' . $index;
            }
        }
    }

    private static function verify_foreign_key(mysqli $db, string $schema, string $table, string $constraint, string $column, string $referenced_table, string $referenced_column, array &$result): void {
        $rows = self::foreign_key_info($db, $schema, $table, $constraint);

        $result['checks'][$table]['foreign_keys'][$constraint] = $rows[0] ?? null;

        if (empty($rows)) {
            $result['errors'][] = $table . ':missing_foreign_key:' . $constraint;
            return;
        }

        $row = $rows[0];
        if (count($rows) !== 1) {
            $result['errors'][] = $table . ':foreign_key_column_count_mismatch:' . $constraint;
        }

        if (($row['COLUMN_NAME'] ?? '') !== $column) {
            $result['errors'][] = $table . ':foreign_key_column_mismatch:' . $constraint;
        }

        if (($row['REFERENCED_TABLE_NAME'] ?? '') !== $referenced_table || ($row['REFERENCED_COLUMN_NAME'] ?? '') !== $referenced_column) {
            $result['errors'][] = $table . ':foreign_key_reference_mismatch:' . $constraint;
        }

        if (($row['UPDATE_RULE'] ?? '') !== 'RESTRICT') {
            $result['errors'][] = $table . ':foreign_key_update_rule_mismatch:' . $constraint;
        }

        if (($row['DELETE_RULE'] ?? '') !== 'RESTRICT') {
            $result['errors'][] = $table . ':foreign_key_delete_rule_mismatch:' . $constraint;
        }
    }

    private static function verify_check_constraint(mysqli $db, string $schema, string $table, string $constraint, array &$result): void {
        $exists = self::check_constraint_exists($db, $schema, $table, $constraint);
        $result['checks'][$table]['checks'][$constraint] = $exists;

        if (!$exists) {
            $result['errors'][] = $table . ':missing_check:' . $constraint;
        }
    }

    private static function is_valid_connection(mysqli $db): bool {
        return $db instanceof mysqli && !$db->connect_errno;
    }

    private static function current_schema(mysqli $db): string {
        $rows = self::select_rows($db, 'SELECT DATABASE() AS schema_name');
        return (string) ($rows[0]['schema_name'] ?? '');
    }

    private static function table_exists(mysqli $db, string $schema, string $table): bool {
        $rows = self::select_rows(
            $db,
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "' LIMIT 1"
        );

        return !empty($rows);
    }

    private static function column_exists(mysqli $db, string $schema, string $table, string $column): bool {
        return !empty(self::column_info($db, $schema, $table, $column));
    }

    private static function column_info(mysqli $db, string $schema, string $table, string $column): array {
        $rows = self::select_rows(
            $db,
            "SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "'
               AND TABLE_NAME = '" . $db->real_escape_string($table) . "'
               AND COLUMN_NAME = '" . $db->real_escape_string($column) . "'
             LIMIT 1"
        );

        return $rows[0] ?? [];
    }

    private static function index_exists(mysqli $db, string $schema, string $table, string $index): bool {
        $rows = self::select_rows(
            $db,
            "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "' AND INDEX_NAME = '" . $db->real_escape_string($index) . "' LIMIT 1"
        );

        return !empty($rows);
    }

    private static function foreign_key_info(mysqli $db, string $schema, string $table, string $constraint): array {
        return self::select_rows(
            $db,
            "SELECT rc.UPDATE_RULE, rc.DELETE_RULE, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME
             FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
                ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
               AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
               AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE rc.CONSTRAINT_SCHEMA = '" . $db->real_escape_string($schema) . "'
               AND rc.TABLE_NAME = '" . $db->real_escape_string($table) . "'
               AND rc.CONSTRAINT_NAME = '" . $db->real_escape_string($constraint) . "'
             ORDER BY kcu.ORDINAL_POSITION"
        );
    }

    private static function foreign_key_has_actor_contract(array $rows, string $column, string $referenced_table, string $referenced_column): bool {
        if (count($rows) !== 1) {
            return false;
        }

        $row = $rows[0];
        return ($row['COLUMN_NAME'] ?? '') === $column
            && ($row['REFERENCED_TABLE_NAME'] ?? '') === $referenced_table
            && ($row['REFERENCED_COLUMN_NAME'] ?? '') === $referenced_column
            && ($row['UPDATE_RULE'] ?? '') === 'RESTRICT'
            && ($row['DELETE_RULE'] ?? '') === 'RESTRICT';
    }

    private static function check_constraint_exists(mysqli $db, string $schema, string $table, string $constraint): bool {
        $rows = self::select_rows(
            $db,
            "SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = '" . $db->real_escape_string($schema) . "'
               AND TABLE_NAME = '" . $db->real_escape_string($table) . "'
               AND CONSTRAINT_NAME = '" . $db->real_escape_string($constraint) . "'
             LIMIT 1"
        );

        return !empty($rows);
    }

    private static function select_rows(mysqli $db, string $sql): array {
        $result = $db->query($sql);
        if (!$result instanceof mysqli_result) {
            return [];
        }

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }

        $result->free();
        return $rows;
    }
}
