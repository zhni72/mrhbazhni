<?php
/**
 * Versioned migration for Organized Departure Team notifications.
 *
 * This file intentionally has no side effects when included.
 *
 * @package MRHBAZHNI_BOOKING
 */

class CityToursMigration20261007OrganizedTeamNotifications {

    public const VERSION = '20261007.1';
    private const TABLE = 'organized_team_notifications';

    /**
     * Create and verify the Organized Team notification outbox.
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
            $result['errors'] = array_merge(
                $result['errors'],
                $preflight['errors']
            );
            return $result;
        }

        if (!self::table_exists($db, $schema, self::TABLE)) {
            if (!$db->query(self::table_sql())) {
                $result['errors'][] = 'create_table: ' . $db->error;
                return $result;
            }

            $result['created_or_verified'][] = self::TABLE . ':created';
        } else {
            $result['created_or_verified'][] = self::TABLE . ':already_exists';
        }

        $verification = self::verify($db);

        $result['success'] = !empty($verification['success']);

        if (!$result['success']) {
            $result['errors'] = array_merge(
                $result['errors'],
                $verification['errors'] ?? []
            );
        }

        return $result;
    }

    /**
     * Verify schema without writing data.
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

        if (!self::table_exists($db, $schema, self::TABLE)) {
            $result['errors'][] = self::TABLE . ':missing_table';
            return $result;
        }

        self::verify_table($db, $schema, $result);

        self::verify_enum(
            $db,
            $schema,
            'actor_type',
            ['staff', 'guide'],
            $result
        );

        self::verify_enum(
            $db,
            $schema,
            'assignment_role',
            ['trip_leader', 'certified_guide', 'driver', 'driver_guide'],
            $result
        );

        self::verify_enum(
            $db,
            $schema,
            'event_type',
            ['assigned', 'confirmed', 'completed', 'cancelled'],
            $result
        );

        self::verify_enum(
            $db,
            $schema,
            'channel',
            ['email'],
            $result
        );

        self::verify_enum(
            $db,
            $schema,
            'status',
            ['pending', 'sent', 'failed', 'skipped'],
            $result
        );

        self::verify_indexes(
            $db,
            $schema,
            [
                'uq_otn_dedupe_key',
                'idx_otn_assignment_event',
                'idx_otn_departure_status',
                'idx_otn_actor',
                'idx_otn_status_created',
            ],
            $result
        );

        self::verify_foreign_key(
            $db,
            $schema,
            'fk_otn_assignment',
            'assignment_id',
            'organized_staff_assignments',
            'assignment_id',
            $result
        );

        $result['success'] = empty($result['errors']);

        return $result;
    }

    private static function table_sql(): string {
        return "
            CREATE TABLE IF NOT EXISTS organized_team_notifications (
                notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                assignment_id INT(11) NOT NULL,
                departure_id INT(11) NOT NULL,

                actor_type ENUM('staff','guide') NOT NULL,
                actor_id INT(11) NOT NULL,

                assignment_role ENUM(
                    'trip_leader',
                    'certified_guide',
                    'driver',
                    'driver_guide'
                ) NOT NULL,

                event_type ENUM(
                    'assigned',
                    'confirmed',
                    'completed',
                    'cancelled'
                ) NOT NULL,

                channel ENUM('email') NOT NULL DEFAULT 'email',

                recipient_email VARCHAR(255) NULL,
                recipient_name VARCHAR(191) NULL,

                dedupe_key VARCHAR(191) NOT NULL,

                subject VARCHAR(255) NOT NULL,
                template VARCHAR(191) NULL,
                context_json LONGTEXT NULL,

                status ENUM(
                    'pending',
                    'sent',
                    'failed',
                    'skipped'
                ) NOT NULL DEFAULT 'pending',

                attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_error TEXT NULL,
                sent_at DATETIME NULL,

                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL
                    DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                PRIMARY KEY (notification_id),

                UNIQUE KEY uq_otn_dedupe_key (dedupe_key),

                KEY idx_otn_assignment_event (
                    assignment_id,
                    event_type
                ),

                KEY idx_otn_departure_status (
                    departure_id,
                    status
                ),

                KEY idx_otn_actor (
                    actor_type,
                    actor_id
                ),

                KEY idx_otn_status_created (
                    status,
                    created_at
                ),

                CONSTRAINT fk_otn_assignment
                    FOREIGN KEY (assignment_id)
                    REFERENCES organized_staff_assignments(assignment_id)
                    ON UPDATE RESTRICT
                    ON DELETE RESTRICT,

                CONSTRAINT chk_otn_context_json
                    CHECK (
                        context_json IS NULL
                        OR JSON_VALID(context_json)
                    )

            ) ENGINE=InnoDB
              DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ";
    }

    private static function preflight(mysqli $db, string $schema): array {
        $result = [
            'success' => false,
            'errors' => [],
        ];

        if (!self::table_exists(
            $db,
            $schema,
            'organized_staff_assignments'
        )) {
            $result['errors'][] =
                'organized_staff_assignments:missing_table';
        }

        if (!empty($result['errors'])) {
            return $result;
        }

        $column = self::column_info(
            $db,
            $schema,
            'organized_staff_assignments',
            'assignment_id'
        );

        if (
            strtolower((string) ($column['COLUMN_TYPE'] ?? ''))
            !== 'int(11)'
        ) {
            $result['errors'][] =
                'organized_staff_assignments:assignment_id_type_mismatch';
        }

        $result['success'] = empty($result['errors']);

        return $result;
    }

    private static function verify_table(
        mysqli $db,
        string $schema,
        array &$result
    ): void {
        $rows = self::select_rows(
            $db,
            "SELECT ENGINE, TABLE_COLLATION
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . self::TABLE
                . "'"
        );

        if (empty($rows)) {
            $result['errors'][] = self::TABLE . ':missing_table';
            return;
        }

        $result['checks']['engine'] =
            (string) ($rows[0]['ENGINE'] ?? '');

        $result['checks']['collation'] =
            (string) ($rows[0]['TABLE_COLLATION'] ?? '');

        if (($rows[0]['ENGINE'] ?? '') !== 'InnoDB') {
            $result['errors'][] = self::TABLE . ':engine_not_innodb';
        }

        if (
            ($rows[0]['TABLE_COLLATION'] ?? '')
            !== 'utf8mb4_unicode_ci'
        ) {
            $result['errors'][] = self::TABLE . ':collation_mismatch';
        }

        $required = [
            'notification_id',
            'assignment_id',
            'departure_id',
            'actor_type',
            'actor_id',
            'assignment_role',
            'event_type',
            'channel',
            'recipient_email',
            'recipient_name',
            'dedupe_key',
            'subject',
            'template',
            'context_json',
            'status',
            'attempt_count',
            'last_error',
            'sent_at',
            'created_at',
            'updated_at',
        ];

        $columns = self::column_names($db, $schema, self::TABLE);
        $result['checks']['columns'] = $columns;

        foreach ($required as $column) {
            if (!in_array($column, $columns, true)) {
                $result['errors'][] =
                    self::TABLE . ':missing_column:' . $column;
            }
        }
    }

    private static function verify_enum(
        mysqli $db,
        string $schema,
        string $column,
        array $expected,
        array &$result
    ): void {
        $info = self::column_info(
            $db,
            $schema,
            self::TABLE,
            $column
        );

        $type = strtolower(
            (string) ($info['COLUMN_TYPE'] ?? '')
        );

        preg_match_all(
            "/'((?:[^'\\\\]|\\\\.)*)'/",
            $type,
            $matches
        );

        $values = $matches[1] ?? [];

        if ($values !== $expected) {
            $result['errors'][] =
                self::TABLE . ':enum_mismatch:' . $column;
        }

        $result['checks']['enum_' . $column] = $values;
    }

    private static function verify_indexes(
        mysqli $db,
        string $schema,
        array $expected,
        array &$result
    ): void {
        $rows = self::select_rows(
            $db,
            "SELECT DISTINCT INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . self::TABLE
                . "'"
        );

        $indexes = array_map(
            static function (array $row): string {
                return (string) ($row['INDEX_NAME'] ?? '');
            },
            $rows
        );

        $result['checks']['indexes'] = $indexes;

        foreach ($expected as $index) {
            if (!in_array($index, $indexes, true)) {
                $result['errors'][] =
                    self::TABLE . ':missing_index:' . $index;
            }
        }
    }

    private static function verify_foreign_key(
        mysqli $db,
        string $schema,
        string $constraint,
        string $column,
        string $referenced_table,
        string $referenced_column,
        array &$result
    ): void {
        $rows = self::select_rows(
            $db,
            "SELECT
                CONSTRAINT_NAME,
                COLUMN_NAME,
                REFERENCED_TABLE_NAME,
                REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . self::TABLE
                . "'
               AND CONSTRAINT_NAME = '"
                . $db->real_escape_string($constraint)
                . "'"
        );

        if (count($rows) !== 1) {
            $result['errors'][] =
                self::TABLE . ':missing_fk:' . $constraint;
            return;
        }

        $row = $rows[0];

        if (
            ($row['COLUMN_NAME'] ?? '') !== $column
            || ($row['REFERENCED_TABLE_NAME'] ?? '')
                !== $referenced_table
            || ($row['REFERENCED_COLUMN_NAME'] ?? '')
                !== $referenced_column
        ) {
            $result['errors'][] =
                self::TABLE . ':fk_mismatch:' . $constraint;
        }

        $result['checks']['foreign_key'] = $row;
    }

    private static function table_exists(
        mysqli $db,
        string $schema,
        string $table
    ): bool {
        $rows = self::select_rows(
            $db,
            "SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . $db->real_escape_string($table)
                . "'"
        );

        return !empty($rows);
    }

    private static function column_names(
        mysqli $db,
        string $schema,
        string $table
    ): array {
        $rows = self::select_rows(
            $db,
            "SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . $db->real_escape_string($table)
                . "'
             ORDER BY ORDINAL_POSITION"
        );

        return array_map(
            static function (array $row): string {
                return (string) ($row['COLUMN_NAME'] ?? '');
            },
            $rows
        );
    }

    private static function column_info(
        mysqli $db,
        string $schema,
        string $table,
        string $column
    ): array {
        $rows = self::select_rows(
            $db,
            "SELECT COLUMN_TYPE, IS_NULLABLE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = '"
                . $db->real_escape_string($schema)
                . "'
               AND TABLE_NAME = '"
                . $db->real_escape_string($table)
                . "'
               AND COLUMN_NAME = '"
                . $db->real_escape_string($column)
                . "'
             LIMIT 1"
        );

        return $rows[0] ?? [];
    }

    private static function current_schema(mysqli $db): string {
        $rows = self::select_rows(
            $db,
            'SELECT DATABASE() AS schema_name'
        );

        return (string) ($rows[0]['schema_name'] ?? '');
    }

    private static function is_valid_connection(mysqli $db): bool {
        return $db instanceof mysqli && !$db->connect_errno;
    }

    private static function select_rows(
        mysqli $db,
        string $sql
    ): array {
        $query = $db->query($sql);

        if (!$query instanceof mysqli_result) {
            return [];
        }

        $rows = [];

        while ($row = $query->fetch_assoc()) {
            $rows[] = $row;
        }

        $query->free();

        return $rows;
    }
}
