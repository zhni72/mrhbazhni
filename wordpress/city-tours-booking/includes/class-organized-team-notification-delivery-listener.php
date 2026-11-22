<?php
/**
 * Delivery policy after the Organized Team bridge persists its outbox entry.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTeamNotificationDeliveryListener {

    /** @var CityToursOrganizedTeamNotificationRepository */
    private $repository;

    /** @var CityToursOrganizedTeamNotificationDispatcher */
    private $dispatcher;

    /** @var bool */
    private $registered = false;

    public function __construct(
        CityToursOrganizedTeamNotificationRepository $repository,
        CityToursOrganizedTeamNotificationDispatcher $dispatcher
    ) {
        $this->repository = $repository;
        $this->dispatcher = $dispatcher;
    }

    public function register_hooks(): bool {
        try {
            if ($this->registered) {
                return true;
            }

            if (!function_exists('add_action')) {
                return false;
            }

            add_action(
                'ctb_organized_team_assignment_created',
                [$this, 'on_assignment_created'],
                20,
                2
            );

            add_action(
                'ctb_organized_team_assignment_status_changed',
                [$this, 'on_assignment_status_changed'],
                20,
                3
            );

            $this->registered = true;
            return true;
        } catch (Throwable $throwable) {
            $this->log('Hook registration failed: ' . get_class($throwable));
            return false;
        }
    }

    public function on_assignment_created($assignment, $trip_window): array {
        try {
            return $this->handle_event($assignment, 'assigned');
        } catch (Throwable $throwable) {
            $this->log('Created callback failed: ' . get_class($throwable));
            return $this->result(false, 'listener_exception');
        }
    }

    public function on_assignment_status_changed(
        $assignment,
        $from_status,
        $to_status
    ): array {
        try {
            if (!is_string($to_status)) {
                $this->log('Invalid event.');
                return $this->result(false, 'invalid_event');
            }

            return $this->handle_event(
                $assignment,
                strtolower(trim($to_status))
            );
        } catch (Throwable $throwable) {
            $this->log('Status callback failed: ' . get_class($throwable));
            return $this->result(false, 'listener_exception');
        }
    }

    private function handle_event($assignment, string $event_type): array {
        $raw_id = is_array($assignment)
            ? ($assignment['assignment_id'] ?? null)
            : null;
        $assignment_id = $this->positive_id($raw_id);

        if ($assignment_id === 0) {
            $this->log('Invalid assignment.');
            return $this->result(false, 'invalid_assignment');
        }

        if (!in_array($event_type, ['assigned', 'confirmed', 'completed', 'cancelled'], true)) {
            $this->log('Invalid event for assignment #' . $assignment_id);
            return $this->result(false, 'invalid_event');
        }

        $dedupe_key = 'organized_team:' . $assignment_id . ':' . $event_type . ':email';
        $notification = $this->repository->get_by_dedupe_key($dedupe_key);

        if ($notification === null) {
            $this->log('Notification not found for assignment #' . $assignment_id . ' / ' . $event_type);
            return $this->result(false, 'notification_not_found');
        }

        $notification_id = $this->positive_id($notification['notification_id'] ?? null);
        if ($notification_id === 0) {
            $this->log('Invalid notification identifier for assignment #' . $assignment_id);
            return $this->result(false, 'invalid_notification_id');
        }

        if ($event_type !== 'completed') {
            // Preserve the dispatcher's delivery result and environment/locking safeguards.
            return $this->dispatcher->dispatch($notification_id);
        }

        $status = (string) ($notification['status'] ?? '');
        if ($status === 'skipped') {
            return $this->result(true, 'notification_already_skipped', $notification_id, 'skipped');
        }

        if ($status === 'sent') {
            return $this->result(true, 'notification_already_sent', $notification_id, 'sent');
        }

        if ($status === 'failed') {
            $this->log('Completed notification #' . $notification_id . ' remains failed; not skipped.');
            return $this->result(false, 'completed_failed_notification_not_skipped', $notification_id, 'failed');
        }

        if ($status !== 'pending') {
            $this->log('Invalid status for completed notification #' . $notification_id);
            return $this->result(false, 'notification_status_invalid', $notification_id, $status);
        }

        if (!$this->repository->mark_skipped($notification_id, 'event_delivery_not_required')) {
            $this->log('Skip state update failed for completed notification #' . $notification_id);
            return $this->result(false, 'skip_state_update_failed', $notification_id);
        }

        return $this->result(true, 'event_delivery_not_required', $notification_id, 'skipped');
    }

    private function positive_id($value): int {
        if (!is_int($value) && !is_string($value)) {
            return 0;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? 0 : $id;
    }

    private function result(
        bool $success,
        string $code,
        int $notification_id = 0,
        ?string $status = null
    ): array {
        return [
            'success' => $success,
            'code' => $code,
            'notification_id' => $notification_id,
            'status' => $status,
        ];
    }

    private function log(string $message): void {
        // Even a throwing custom PHP error handler must not break the business mutation.
        try {
            if (function_exists('error_log')) {
                error_log('MRHBA Organized Team Delivery Listener: ' . $message);
            }
        } catch (Throwable $throwable) {
            // Logging is best effort only.
        }
    }
}
