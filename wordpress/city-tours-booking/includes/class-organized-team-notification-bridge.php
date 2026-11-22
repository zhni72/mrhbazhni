<?php
/**
 * Persistence bridge between Organized Departure Team domain events
 * and the dedicated notification outbox.
 *
 * This class does not send email.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTeamNotificationBridge {

    /**
     * @var CityToursOrganizedOperationalStaffRepository
     */
    private $staff_repository;

    /**
     * @var CityToursOrganizedTeamNotificationRepository
     */
    private $notification_repository;

    /**
     * @var bool
     */
    private $registered = false;

    public function __construct(
        CityToursOrganizedOperationalStaffRepository $staff_repository,
        CityToursOrganizedTeamNotificationRepository $notification_repository
    ) {
        $this->staff_repository = $staff_repository;
        $this->notification_repository = $notification_repository;
    }

    /**
     * Register WordPress listeners once.
     */
    public function register_hooks(): bool {
        if ($this->registered) {
            return true;
        }

        if (!function_exists('add_action')) {
            return false;
        }

        add_action(
            'ctb_organized_team_assignment_created',
            [$this, 'on_assignment_created'],
            10,
            2
        );

        add_action(
            'ctb_organized_team_assignment_status_changed',
            [$this, 'on_assignment_status_changed'],
            10,
            3
        );

        $this->registered = true;

        return true;
    }

    /**
     * Persist the initial "assigned" notification.
     */
    public function on_assignment_created(
        $assignment,
        $trip_window
    ): array {
        return $this->handle_event(
            $assignment,
            'assigned',
            null,
            is_array($trip_window) ? $trip_window : null
        );
    }

    /**
     * Persist a notification after a real assignment status transition.
     */
    public function on_assignment_status_changed(
        $assignment,
        $from_status,
        $to_status
    ): array {
        return $this->handle_event(
            $assignment,
            strtolower(trim((string) $to_status)),
            strtolower(trim((string) $from_status)),
            null
        );
    }

    private function handle_event(
        $assignment,
        string $event_type,
        ?string $from_status,
        ?array $trip_window
    ): array {
        try {
            if (!is_array($assignment)) {
                return $this->failure('invalid_assignment_payload');
            }

            $assignment_id = (int) (
                $assignment['assignment_id'] ?? 0
            );

            $departure_id = (int) (
                $assignment['departure_id'] ?? 0
            );

            $assignment_role = strtolower(
                trim((string) (
                    $assignment['assignment_role'] ?? ''
                ))
            );

            if (
                $assignment_id <= 0
                || $departure_id <= 0
                || !in_array(
                    $assignment_role,
                    [
                        'trip_leader',
                        'certified_guide',
                        'driver',
                        'driver_guide',
                    ],
                    true
                )
                || !in_array(
                    $event_type,
                    [
                        'assigned',
                        'confirmed',
                        'completed',
                        'cancelled',
                    ],
                    true
                )
            ) {
                return $this->failure('invalid_event_payload');
            }

            $actor = $this->resolve_actor($assignment);

            if (empty($actor['success'])) {
                return $actor;
            }

            $actor_type = (string) $actor['actor_type'];
            $actor_id = (int) $actor['actor_id'];
            $actor_row = $actor['actor'];

            $recipient_name = trim(
                (string) ($actor_row['first_name'] ?? '')
                . ' '
                . (string) ($actor_row['last_name'] ?? '')
            );

            if ($recipient_name === '') {
                $recipient_name = null;
            }

            $recipient_email = trim(
                (string) ($actor_row['email'] ?? '')
            );

            if ($recipient_email === '') {
                $recipient_email = null;
            }

            $departure_context =
                $this->staff_repository->get_departure_context(
                    $departure_id
                );

            $context = [
                'assignment_id' => $assignment_id,
                'departure_id' => $departure_id,
                'actor_type' => $actor_type,
                'actor_id' => $actor_id,
                'assignment_role' => $assignment_role,
                'event_type' => $event_type,
                'from_status' => $from_status,
                'to_status' => $event_type,
                'service_start_date' =>
                    $assignment['service_start_date'] ?? null,
                'service_end_date' =>
                    $assignment['service_end_date'] ?? null,
                'service_start_time' =>
                    $assignment['service_start_time'] ?? null,
                'service_end_time' =>
                    $assignment['service_end_time'] ?? null,
                'departure' => is_array($departure_context)
                    ? $departure_context
                    : null,
                'trip_window' => $trip_window,
            ];

            $context_json = json_encode(
                $context,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
            );

            if (!is_string($context_json)) {
                return $this->failure('context_encode_failed');
            }

            $dedupe_key = sprintf(
                'organized_team:%d:%s:email',
                $assignment_id,
                $event_type
            );

            $result =
                $this->notification_repository->create_pending(
                    [
                        'assignment_id' => $assignment_id,
                        'departure_id' => $departure_id,
                        'actor_type' => $actor_type,
                        'actor_id' => $actor_id,
                        'assignment_role' => $assignment_role,
                        'event_type' => $event_type,
                        'recipient_email' => $recipient_email,
                        'recipient_name' => $recipient_name,
                        'dedupe_key' => $dedupe_key,
                        'subject' => $this->subject_for_event(
                            $event_type
                        ),
                        'template' => $this->template_for_event(
                            $event_type
                        ),
                        'context_json' => $context_json,
                    ]
                );

            if (empty($result['success'])) {
                $this->log(
                    'Notification persistence failed for assignment #'
                    . $assignment_id
                    . ' / '
                    . $event_type
                );

                return $this->failure(
                    'notification_persistence_failed'
                );
            }

            return [
                'success' => true,
                'code' => !empty($result['created'])
                    ? 'notification_created'
                    : 'notification_already_exists',
                'created' => !empty($result['created']),
                'notification_id' => (int) (
                    $result['notification_id'] ?? 0
                ),
                'notification' =>
                    $result['notification'] ?? null,
            ];

        } catch (Throwable $throwable) {
            $this->log(
                'Bridge failure: '
                . $throwable->getMessage()
            );

            return $this->failure('bridge_exception');
        }
    }

    /**
     * Resolve the dual actor from the frozen assignment XOR contract.
     */
    private function resolve_actor(array $assignment): array {
        $staff_id = isset($assignment['staff_id'])
            ? (int) $assignment['staff_id']
            : 0;

        $guide_id = isset($assignment['guide_id'])
            ? (int) $assignment['guide_id']
            : 0;

        $has_staff = $staff_id > 0;
        $has_guide = $guide_id > 0;

        if ($has_staff === $has_guide) {
            return $this->failure('actor_xor_invalid');
        }

        if ($has_staff) {
            $actor = $this->staff_repository->get_staff(
                $staff_id
            );

            if (!$actor) {
                return $this->failure('staff_not_found');
            }

            return [
                'success' => true,
                'code' => 'actor_resolved',
                'actor_type' => 'staff',
                'actor_id' => $staff_id,
                'actor' => $actor,
            ];
        }

        $actor = $this->staff_repository->get_guide(
            $guide_id
        );

        if (!$actor) {
            return $this->failure('guide_not_found');
        }

        return [
            'success' => true,
            'code' => 'actor_resolved',
            'actor_type' => 'guide',
            'actor_id' => $guide_id,
            'actor' => $actor,
        ];
    }

    private function subject_for_event(
        string $event_type
    ): string {
        $subjects = [
            'assigned' =>
                'Mrhbazhni — Organized trip assignment',
            'confirmed' =>
                'Mrhbazhni — Organized trip assignment confirmed',
            'completed' =>
                'Mrhbazhni — Organized trip assignment completed',
            'cancelled' =>
                'Mrhbazhni — Organized trip assignment cancelled',
        ];

        return $subjects[$event_type]
            ?? 'Mrhbazhni — Organized trip update';
    }

    private function template_for_event(
        string $event_type
    ): string {
        return 'organized-team-' . $event_type;
    }

    private function failure(string $code): array {
        return [
            'success' => false,
            'code' => $code,
            'created' => false,
            'notification_id' => 0,
            'notification' => null,
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log(
                'MRHBA Organized Team Notification Bridge: '
                . $message
            );
        }
    }
}
