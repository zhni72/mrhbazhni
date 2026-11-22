<?php
/**
 * Versioned migration for Organized Trips operational staff.
 *
 * This file intentionally has no side effects when included.
 *
 * @package MRHBAZHNI_BOOKING
 */

class CityToursMigration20260929OrganizedOperationalStaff {
    public const VERSION = '20260929.1';

    /**
     * Create the Organized Trips operational staff tables.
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

        $statements = [
            'operational_staff' => self::operational_staff_sql(),
            'organized_staff_assignments' => self::organized_staff_assignments_sql(),
        ];

        foreach ($statements as $table => $sql) {
            if (!$db->query($sql)) {
                $result['errors'][] = $table . ': ' . $db->error;
                return $result;
            }

            $result['created_or_verified'][] = $table;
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

        self::verify_table($db, $schema, 'operational_staff', self::operational_staff_columns(), $result);
        self::verify_table($db, $schema, 'organized_staff_assignments', self::organized_staff_assignments_columns(), $result);
        self::verify_enum($db, $schema, 'operational_staff', 'status', ['active', 'inactive'], $result);
        self::verify_enum($db, $schema, 'organized_staff_assignments', 'assignment_role', ['trip_leader', 'certified_guide', 'driver', 'driver_guide'], $result);
        self::verify_enum($db, $schema, 'organized_staff_assignments', 'status', ['assigned', 'confirmed', 'completed', 'cancelled'], $result);
        self::verify_indexes($db, $schema, 'operational_staff', ['uq_operational_staff_email', 'idx_operational_staff_status'], $result);
        self::verify_indexes($db, $schema, 'organized_staff_assignments', ['uq_organized_staff_assignment', 'idx_osa_departure_status', 'idx_osa_staff_status', 'idx_osa_role'], $result);
        self::verify_foreign_key($db, $schema, 'organized_staff_assignments', 'fk_osa_departure', 'departure_id', 'tour_departures', 'departure_id', $result);
        self::verify_foreign_key($db, $schema, 'organized_staff_assignments', 'fk_osa_staff', 'staff_id', 'operational_staff', 'staff_id', $result);

        $result['success'] = empty($result['errors']);
        return $result;
    }

    private static function operational_staff_sql(): string {
        return "
            CREATE TABLE IF NOT EXISTS operational_staff (
                staff_id INT(11) NOT NULL AUTO_INCREMENT,
                first_name VARCHAR(100) NOT NULL,
                last_name VARCHAR(100) NOT NULL,
                email VARCHAR(255) NULL,
                phone VARCHAR(30) NULL,
                languages LONGTEXT NULL,
                capabilities LONGTEXT NULL,
                qualifications LONGTEXT NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                notes TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (staff_id),
                UNIQUE KEY uq_operational_staff_email (email),
                KEY idx_operational_staff_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ";
    }

    private static function organized_staff_assignments_sql(): string {
        return "
            CREATE TABLE IF NOT EXISTS organized_staff_assignments (
                assignment_id INT(11) NOT NULL AUTO_INCREMENT,
                departure_id INT(11) NOT NULL,
                staff_id INT(11) NOT NULL,
                assignment_role ENUM('trip_leader','certified_guide','driver','driver_guide') NOT NULL,
                service_start_date DATE NULL,
                service_end_date DATE NULL,
                service_start_time TIME NULL,
                service_end_time TIME NULL,
                status ENUM('assigned','confirmed','completed','cancelled') NOT NULL DEFAULT 'assigned',
                notes TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (assignment_id),
                UNIQUE KEY uq_organized_staff_assignment (departure_id, staff_id, assignment_role),
                KEY idx_osa_departure_status (departure_id, status),
                KEY idx_osa_staff_status (staff_id, status),
                KEY idx_osa_role (assignment_role),
                CONSTRAINT fk_osa_departure FOREIGN KEY (departure_id)
                    REFERENCES tour_departures(departure_id)
                    ON UPDATE CASCADE
                    ON DELETE RESTRICT,
                CONSTRAINT fk_osa_staff FOREIGN KEY (staff_id)
                    REFERENCES operational_staff(staff_id)
                    ON UPDATE CASCADE
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ";
    }

    private static function operational_staff_columns(): array {
        return [
            'staff_id',
            'first_name',
            'last_name',
            'email',
            'phone',
            'languages',
            'capabilities',
            'qualifications',
            'status',
            'notes',
            'created_at',
            'updated_at',
        ];
    }

    private static function organized_staff_assignments_columns(): array {
        return [
            'assignment_id',
            'departure_id',
            'staff_id',
            'assignment_role',
            'service_start_date',
            'service_end_date',
            'service_start_time',
            'service_end_time',
            'status',
            'notes',
            'created_at',
            'updated_at',
        ];
    }

    private static function is_valid_connection(mysqli $db): bool {
        return $db instanceof mysqli && !$db->connect_errno;
    }

    private static function current_schema(mysqli $db): string {
        $rows = self::select_rows($db, 'SELECT DATABASE() AS schema_name');
        return (string) ($rows[0]['schema_name'] ?? '');
    }

    private static function verify_table(mysqli $db, string $schema, string $table, array $required_columns, array &$result): void {
        $table_rows = self::select_rows(
            $db,
            "SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "'"
        );

        if (empty($table_rows)) {
            $result['errors'][] = $table . ':missing_table';
            return;
        }

        $table_info = $table_rows[0];
        $result['checks'][$table]['engine'] = (string) ($table_info['ENGINE'] ?? '');
        $result['checks'][$table]['collation'] = (string) ($table_info['TABLE_COLLATION'] ?? '');

        if (($table_info['ENGINE'] ?? '') !== 'InnoDB') {
            $result['errors'][] = $table . ':engine_not_innodb';
        }

        if (($table_info['TABLE_COLLATION'] ?? '') !== 'utf8mb4_unicode_ci') {
            $result['errors'][] = $table . ':collation_mismatch';
        }

        $columns = self::column_names($db, $schema, $table);
        foreach ($required_columns as $column) {
            if (!in_array($column, $columns, true)) {
                $result['errors'][] = $table . ':missing_column:' . $column;
            }
        }

        $result['checks'][$table]['columns'] = $columns;
    }

    private static function verify_enum(mysqli $db, string $schema, string $table, string $column, array $expected, array &$result): void {
        $rows = self::select_rows(
            $db,
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "' AND COLUMN_NAME = '" . $db->real_escape_string($column) . "'"
        );

        $column_type = (string) ($rows[0]['COLUMN_TYPE'] ?? '');
        $result['checks'][$table]['enums'][$column] = $column_type;

        foreach ($expected as $value) {
            if (strpos($column_type, "'" . $value . "'") === false) {
                $result['errors'][] = $table . ':enum_missing:' . $column . ':' . $value;
            }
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
        $rows = self::select_rows(
            $db,
            "SELECT rc.UPDATE_RULE, rc.DELETE_RULE, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME
             FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
                ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
               AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
               AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE rc.CONSTRAINT_SCHEMA = '" . $db->real_escape_string($schema) . "'
               AND rc.TABLE_NAME = '" . $db->real_escape_string($table) . "'
               AND rc.CONSTRAINT_NAME = '" . $db->real_escape_string($constraint) . "'"
        );

        if (empty($rows)) {
            $result['errors'][] = $table . ':missing_foreign_key:' . $constraint;
            return;
        }

        $fk = $rows[0];
        $result['checks'][$table]['foreign_keys'][$constraint] = $fk;

        if (($fk['COLUMN_NAME'] ?? '') !== $column || ($fk['REFERENCED_TABLE_NAME'] ?? '') !== $referenced_table || ($fk['REFERENCED_COLUMN_NAME'] ?? '') !== $referenced_column) {
            $result['errors'][] = $table . ':foreign_key_target_mismatch:' . $constraint;
        }

        if (($fk['UPDATE_RULE'] ?? '') !== 'CASCADE') {
            $result['errors'][] = $table . ':foreign_key_update_rule_mismatch:' . $constraint;
        }

        if (($fk['DELETE_RULE'] ?? '') !== 'RESTRICT') {
            $result['errors'][] = $table . ':foreign_key_delete_rule_mismatch:' . $constraint;
        }
    }

    private static function column_names(mysqli $db, string $schema, string $table): array {
        $rows = self::select_rows(
            $db,
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $db->real_escape_string($schema) . "' AND TABLE_NAME = '" . $db->real_escape_string($table) . "'"
        );

        return array_map(static function ($row) {
            return (string) ($row['COLUMN_NAME'] ?? '');
        }, $rows);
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
