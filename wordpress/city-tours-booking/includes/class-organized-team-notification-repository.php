<?php
/**
 * Persistence for Organized Departure Team notifications.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTeamNotificationRepository {

    /**
     * @var mysqli|null
     */
    private $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function get_notification(int $notification_id): ?array {
        if ($notification_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT
                notification_id,
                assignment_id,
                departure_id,
                actor_type,
                actor_id,
                assignment_role,
                event_type,
                channel,
                recipient_email,
                recipient_name,
                dedupe_key,
                subject,
                template,
                context_json,
                status,
                attempt_count,
                last_error,
                sent_at,
                created_at,
                updated_at
             FROM organized_team_notifications
             WHERE notification_id = ?
             LIMIT 1',
            'i',
            [$notification_id]
        );
    }

    public function get_by_dedupe_key(string $dedupe_key): ?array {
        $dedupe_key = trim($dedupe_key);

        if ($dedupe_key === '') {
            return null;
        }

        return $this->select_one(
            'SELECT
                notification_id,
                assignment_id,
                departure_id,
                actor_type,
                actor_id,
                assignment_role,
                event_type,
                channel,
                recipient_email,
                recipient_name,
                dedupe_key,
                subject,
                template,
                context_json,
                status,
                attempt_count,
                last_error,
                sent_at,
                created_at,
                updated_at
             FROM organized_team_notifications
             WHERE dedupe_key = ?
             LIMIT 1',
            's',
            [$dedupe_key]
        );
    }

    /**
     * Create one pending notification.
     *
     * Idempotence is enforced both in application logic and by
     * uq_otn_dedupe_key at database level.
     */
    public function create_pending(array $data): array {
        $assignment_id = (int) ($data['assignment_id'] ?? 0);
        $departure_id = (int) ($data['departure_id'] ?? 0);
        $actor_type = trim((string) ($data['actor_type'] ?? ''));
        $actor_id = (int) ($data['actor_id'] ?? 0);
        $assignment_role = trim((string) ($data['assignment_role'] ?? ''));
        $event_type = trim((string) ($data['event_type'] ?? ''));
        $dedupe_key = trim((string) ($data['dedupe_key'] ?? ''));
        $subject = trim((string) ($data['subject'] ?? ''));

        if (
            $assignment_id <= 0
            || $departure_id <= 0
            || !in_array($actor_type, ['staff', 'guide'], true)
            || $actor_id <= 0
            || !in_array(
                $assignment_role,
                ['trip_leader', 'certified_guide', 'driver', 'driver_guide'],
                true
            )
            || !in_array(
                $event_type,
                ['assigned', 'confirmed', 'completed', 'cancelled'],
                true
            )
            || $dedupe_key === ''
            || $subject === ''
        ) {
            return [
                'success' => false,
                'created' => false,
                'notification_id' => 0,
                'notification' => null,
            ];
        }

        $recipient_email = $this->nullable_string(
            $data['recipient_email'] ?? null
        );

        $recipient_name = $this->nullable_string(
            $data['recipient_name'] ?? null
        );

        $template = $this->nullable_string(
            $data['template'] ?? null
        );

        $context_json = $this->nullable_string(
            $data['context_json'] ?? null
        );

        if (
            $context_json !== null
            && !$this->is_valid_json($context_json)
        ) {
            return [
                'success' => false,
                'created' => false,
                'notification_id' => 0,
                'notification' => null,
            ];
        }

        /*
         * Fast idempotent path.
         */
        $existing = $this->get_by_dedupe_key($dedupe_key);

        if ($existing !== null) {
            return [
                'success' => true,
                'created' => false,
                'notification_id' =>
                    (int) ($existing['notification_id'] ?? 0),
                'notification' => $existing,
            ];
        }

        $stored = $this->execute_statement(
            "INSERT INTO organized_team_notifications (
                assignment_id,
                departure_id,
                actor_type,
                actor_id,
                assignment_role,
                event_type,
                channel,
                recipient_email,
                recipient_name,
                dedupe_key,
                subject,
                template,
                context_json,
                status
            ) VALUES (
                ?, ?, ?, ?, ?, ?, 'email',
                ?, ?, ?, ?, ?, ?, 'pending'
            )",
            'iisissssssss',
            [
                $assignment_id,
                $departure_id,
                $actor_type,
                $actor_id,
                $assignment_role,
                $event_type,
                $recipient_email,
                $recipient_name,
                $dedupe_key,
                $subject,
                $template,
                $context_json,
            ]
        );

        if ($stored) {
            $notification_id = (int) (
                $this->connection
                    ? $this->connection->insert_id
                    : 0
            );

            return [
                'success' => $notification_id > 0,
                'created' => $notification_id > 0,
                'notification_id' => $notification_id,
                'notification' =>
                    $notification_id > 0
                        ? $this->get_notification($notification_id)
                        : null,
            ];
        }

        /*
         * Race-safe path:
         * another request may have inserted the same dedupe_key
         * between the initial SELECT and our INSERT.
         */
        $existing = $this->get_by_dedupe_key($dedupe_key);

        if ($existing !== null) {
            return [
                'success' => true,
                'created' => false,
                'notification_id' =>
                    (int) ($existing['notification_id'] ?? 0),
                'notification' => $existing,
            ];
        }

        return [
            'success' => false,
            'created' => false,
            'notification_id' => 0,
            'notification' => null,
        ];
    }

    public function mark_sent(int $notification_id): bool {
        if ($notification_id <= 0) {
            return false;
        }

        $updated = $this->execute_statement(
            "UPDATE organized_team_notifications
             SET
                status = 'sent',
                attempt_count = attempt_count + 1,
                sent_at = NOW(),
                last_error = NULL
             WHERE notification_id = ?
               AND status IN ('pending', 'failed')",
            'i',
            [$notification_id]
        );

        if ($updated) {
            return true;
        }

        $notification = $this->get_notification($notification_id);

        return (
            $notification !== null
            && ($notification['status'] ?? '') === 'sent'
        );
    }

    public function mark_failed(
        int $notification_id,
        string $error
    ): bool {
        if ($notification_id <= 0) {
            return false;
        }

        $error = trim($error);

        if ($error === '') {
            $error = 'email_send_failed';
        }

        return $this->execute_statement(
            "UPDATE organized_team_notifications
             SET
                status = 'failed',
                attempt_count = attempt_count + 1,
                sent_at = NULL,
                last_error = ?
             WHERE notification_id = ?
               AND status IN ('pending', 'failed')",
            'si',
            [$error, $notification_id]
        );
    }

    public function mark_skipped(
        int $notification_id,
        string $reason
    ): bool {
        if ($notification_id <= 0) {
            return false;
        }

        $reason = trim($reason);

        if ($reason === '') {
            $reason = 'notification_skipped';
        }

        $updated = $this->execute_statement(
            "UPDATE organized_team_notifications
             SET
                status = 'skipped',
                last_error = ?,
                sent_at = NULL
             WHERE notification_id = ?
               AND status = 'pending'",
            'si',
            [$reason, $notification_id]
        );

        if ($updated) {
            return true;
        }

        $notification = $this->get_notification($notification_id);

        return (
            $notification !== null
            && ($notification['status'] ?? '') === 'skipped'
        );
    }

    private function nullable_string($value): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function is_valid_json(string $json): bool {
        json_decode($json, true);
        return json_last_error() === JSON_ERROR_NONE;
    }

    private function select_one(
        string $sql,
        string $types = '',
        array $params = []
    ): ?array {
        $rows = $this->select_all($sql, $types, $params);
        return $rows[0] ?? null;
    }

    private function select_all(
        string $sql,
        string $types = '',
        array $params = []
    ): array {
        if (!$this->connection instanceof mysqli) {
            return [];
        }

        $stmt = $this->connection->prepare($sql);

        if (!$stmt) {
            $this->log('Database statement preparation failed.');
            return [];
        }

        if (
            $types !== ''
            && !$this->bind_params($stmt, $types, $params)
        ) {
            $stmt->close();
            return [];
        }

        if (!$stmt->execute()) {
            $this->log('Database statement execution failed.');
            $stmt->close();
            return [];
        }

        $rows = $this->fetch_assoc_rows($stmt);
        $stmt->close();

        return $rows;
    }

    private function execute_statement(
        string $sql,
        string $types = '',
        array $params = []
    ): bool {
        if (!$this->connection instanceof mysqli) {
            return false;
        }

        $stmt = $this->connection->prepare($sql);

        if (!$stmt) {
            $this->log('Database statement preparation failed.');
            return false;
        }

        if (
            $types !== ''
            && !$this->bind_params($stmt, $types, $params)
        ) {
            $stmt->close();
            return false;
        }

        $success = $stmt->execute();
        $affected_rows = $stmt->affected_rows;

        if (!$success) {
            $this->log('Database statement execution failed.');
        }

        $stmt->close();

        return $success && $affected_rows > 0;
    }

    private function bind_params(
        mysqli_stmt $stmt,
        string $types,
        array $params
    ): bool {
        if (strlen($types) !== count($params)) {
            $this->log('Database statement parameter mismatch.');
            return false;
        }

        $refs = [];
        $refs[] = $types;

        foreach ($params as $key => $value) {
            $refs[] = &$params[$key];
        }

        return call_user_func_array(
            [$stmt, 'bind_param'],
            $refs
        );
    }

    private function fetch_assoc_rows(mysqli_stmt $stmt): array {
        if (method_exists($stmt, 'get_result')) {
            $result = $stmt->get_result();

            if ($result instanceof mysqli_result) {
                $rows = [];

                while ($row = $result->fetch_assoc()) {
                    $rows[] = $row;
                }

                $result->free();
                return $rows;
            }
        }

        $metadata = $stmt->result_metadata();

        if (!$metadata instanceof mysqli_result) {
            return [];
        }

        $row = [];
        $refs = [];

        foreach ($metadata->fetch_fields() as $field) {
            $row[$field->name] = null;
            $refs[] = &$row[$field->name];
        }

        call_user_func_array(
            [$stmt, 'bind_result'],
            $refs
        );

        $rows = [];

        while ($stmt->fetch()) {
            $rows[] = array_map(
                static function ($value) {
                    return $value;
                },
                $row
            );
        }

        $metadata->free();

        return $rows;
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log(
                'MRHBA Organized Team Notification Repository: '
                . $message
            );
        }
    }
}
