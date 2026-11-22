<?php
/**
 * Delivery dispatcher for Organized Departure Team notifications.
 *
 * Responsibilities:
 * - validate an outbox notification
 * - block delivery outside production
 * - render the dedicated Organized Team template
 * - resolve the tour name without requiring tour status=active
 * - invoke an injectable email transport
 * - persist sent / failed / skipped state
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTeamNotificationDispatcher {

    /**
     * @var CityToursOrganizedTeamNotificationRepository
     */
    private $notification_repository;

    /**
     * @var mysqli|null
     */
    private $connection;

    /**
     * @var callable
     */
    private $transport;

    /**
     * @var callable
     */
    private $environment_resolver;

    /**
     * @var string
     */
    private $content_template;

    /**
     * @var string
     */
    private $base_template;

    public function __construct(
        CityToursOrganizedTeamNotificationRepository $notification_repository,
        $connection = null,
        $transport = null,
        $environment_resolver = null,
        ?string $template_dir = null
    ) {
        $this->notification_repository =
            $notification_repository;

        $this->connection =
            $connection instanceof mysqli
                ? $connection
                : null;

        $this->transport = is_callable($transport)
            ? $transport
            : static function (
                string $to,
                string $subject,
                string $html,
                array $headers
            ): bool {
                if (!function_exists('wp_mail')) {
                    return false;
                }

                return (bool) wp_mail(
                    $to,
                    $subject,
                    $html,
                    $headers
                );
            };

        $this->environment_resolver =
            is_callable($environment_resolver)
                ? $environment_resolver
                : static function (): string {
                    if (
                        function_exists(
                            'wp_get_environment_type'
                        )
                    ) {
                        return (string)
                            wp_get_environment_type();
                    }

                    return 'unknown';
                };

        if ($template_dir === null) {
            $template_dir =
                dirname(__DIR__)
                . '/admin/notifications/views/templates/';
        }

        $template_dir = rtrim(
            (string) $template_dir,
            '/\\'
        ) . DIRECTORY_SEPARATOR;

        $this->content_template =
            $template_dir
            . 'organized-team-notification.php';

        $this->base_template =
            $template_dir
            . 'email-template-base-organized.php';
    }

    /**
     * Dispatch one outbox notification.
     */
    public function dispatch(
        int $notification_id
    ): array {
        if ($notification_id <= 0) {
            return $this->failure(
                'invalid_notification_id'
            );
        }

        $lock_name =
            'ctb_otn_' . $notification_id;

        $lock_acquired =
            $this->acquire_lock($lock_name);

        if (!$lock_acquired) {
            return $this->failure(
                'dispatch_lock_unavailable'
            );
        }

        try {
            return $this->dispatch_locked(
                $notification_id
            );
        } catch (Throwable $throwable) {
            $this->log(
                'Dispatcher exception for notification #'
                . $notification_id
                . ': '
                . $throwable->getMessage()
            );

            return $this->failure(
                'dispatcher_exception'
            );
        } finally {
            $this->release_lock($lock_name);
        }
    }

    private function dispatch_locked(
        int $notification_id
    ): array {
        $notification =
            $this->notification_repository
                ->get_notification(
                    $notification_id
                );

        if (!is_array($notification)) {
            return $this->failure(
                'notification_not_found'
            );
        }

        $status = strtolower(
            trim(
                (string) (
                    $notification['status'] ?? ''
                )
            )
        );

        if ($status === 'sent') {
            return $this->success(
                'notification_already_sent',
                $notification_id,
                'sent'
            );
        }

        if ($status === 'skipped') {
            return $this->success(
                'notification_already_skipped',
                $notification_id,
                'skipped'
            );
        }

        if (
            !in_array(
                $status,
                ['pending', 'failed'],
                true
            )
        ) {
            return $this->failure(
                'notification_status_invalid',
                $notification_id
            );
        }

        if (
            ($notification['channel'] ?? '')
            !== 'email'
        ) {
            return $this->failure(
                'unsupported_channel',
                $notification_id
            );
        }

        $recipient = trim(
            (string) (
                $notification['recipient_email']
                ?? ''
            )
        );

        if (!$this->is_valid_email($recipient)) {
            if ($status === 'pending') {
                $updated =
                    $this->notification_repository
                        ->mark_skipped(
                            $notification_id,
                            'missing_or_invalid_recipient'
                        );

                if ($updated) {
                    return $this->success(
                        'notification_skipped_invalid_recipient',
                        $notification_id,
                        'skipped'
                    );
                }

                return $this->failure(
                    'skip_state_update_failed',
                    $notification_id
                );
            }

            return $this->failure(
                'invalid_recipient_on_failed_notification',
                $notification_id
            );
        }

        $environment = strtolower(
            trim(
                (string) call_user_func(
                    $this->environment_resolver
                )
            )
        );

        /*
         * Fail closed:
         * delivery is allowed only when WordPress explicitly reports
         * the production environment.
         */
        if ($environment !== 'production') {
            if ($status === 'pending') {
                $reason =
                    $environment === 'staging'
                        ? 'staging_mail_blocked'
                        : 'non_production_mail_blocked';

                $updated =
                    $this->notification_repository
                        ->mark_skipped(
                            $notification_id,
                            $reason
                        );

                if ($updated) {
                    return $this->success(
                        'notification_skipped_non_production',
                        $notification_id,
                        'skipped'
                    );
                }

                return $this->failure(
                    'skip_state_update_failed',
                    $notification_id
                );
            }

            return $this->failure(
                'failed_notification_retry_blocked_non_production',
                $notification_id
            );
        }

        $rendered =
            $this->render_notification(
                $notification
            );

        if (empty($rendered['success'])) {
            $error_code = (string) (
                $rendered['code']
                ?? 'render_failed'
            );

            $updated =
                $this->notification_repository
                    ->mark_failed(
                        $notification_id,
                        $error_code
                    );

            if (!$updated) {
                return $this->failure(
                    'render_failed_state_update_failed',
                    $notification_id
                );
            }

            return $this->failure(
                $error_code,
                $notification_id,
                'failed'
            );
        }

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: Mrhbazhni <contact@mrhbazhni.com>',
            'Reply-To: Mrhbazhni <contact@mrhbazhni.com>',
            'X-Mailer: Mrhbazhni Booking System',
        ];

        $sent = false;

        try {
            $sent = (bool) call_user_func(
                $this->transport,
                $recipient,
                (string) (
                    $notification['subject'] ?? ''
                ),
                (string) $rendered['html'],
                $headers
            );
        } catch (Throwable $throwable) {
            $this->log(
                'Transport exception for notification #'
                . $notification_id
                . ': '
                . $throwable->getMessage()
            );

            $sent = false;
        }

        if (!$sent) {
            $updated =
                $this->notification_repository
                    ->mark_failed(
                        $notification_id,
                        'email_send_failed'
                    );

            if (!$updated) {
                return $this->failure(
                    'send_failed_state_update_failed',
                    $notification_id
                );
            }

            return $this->failure(
                'email_send_failed',
                $notification_id,
                'failed'
            );
        }

        $updated =
            $this->notification_repository
                ->mark_sent(
                    $notification_id
                );

        if (!$updated) {
            $this->log(
                'Email transport accepted notification #'
                . $notification_id
                . ' but sent state could not be persisted.'
            );

            return $this->failure(
                'email_sent_state_update_failed',
                $notification_id
            );
        }

        return $this->success(
            'notification_sent',
            $notification_id,
            'sent'
        );
    }

    private function render_notification(
        array $notification
    ): array {
        if (
            !is_file($this->content_template)
            || !is_file($this->base_template)
        ) {
            return [
                'success' => false,
                'code' => 'notification_template_missing',
                'html' => null,
            ];
        }

        $context_json = trim(
            (string) (
                $notification['context_json']
                ?? ''
            )
        );

        $context = [];

        if ($context_json !== '') {
            $decoded = json_decode(
                $context_json,
                true
            );

            if (!is_array($decoded)) {
                return [
                    'success' => false,
                    'code' => 'notification_context_invalid',
                    'html' => null,
                ];
            }

            $context = $decoded;
        }

        $departure =
            isset($context['departure'])
            && is_array($context['departure'])
                ? $context['departure']
                : [];

        $tour_id = (int) (
            $departure['tour_id'] ?? 0
        );

        $tour_name =
            $this->resolve_tour_name($tour_id);

        $recipient_name = trim(
            (string) (
                $notification['recipient_name']
                ?? ''
            )
        );

        $event_type = trim(
            (string) (
                $notification['event_type']
                ?? ''
            )
        );

        $assignment_role = trim(
            (string) (
                $notification['assignment_role']
                ?? ''
            )
        );

        $assignment_id = (int) (
            $notification['assignment_id']
            ?? 0
        );

        $departure_id = (int) (
            $notification['departure_id']
            ?? 0
        );

        $departure_date = trim(
            (string) (
                $departure['departure_date']
                ?? ''
            )
        );

        $service_start_date = trim(
            (string) (
                $context['service_start_date']
                ?? ''
            )
        );

        $service_end_date = trim(
            (string) (
                $context['service_end_date']
                ?? ''
            )
        );

        $service_start_time = trim(
            (string) (
                $context['service_start_time']
                ?? ''
            )
        );

        $service_end_time = trim(
            (string) (
                $context['service_end_time']
                ?? ''
            )
        );

        $subject = trim(
            (string) (
                $notification['subject'] ?? ''
            )
        );

        if ($subject === '') {
            return [
                'success' => false,
                'code' => 'notification_subject_missing',
                'html' => null,
            ];
        }

        $language = function_exists('get_locale')
            ? (string) get_locale()
            : 'en_US';

        $booking_type = 'organized_trip';

        try {
            ob_start();

            include $this->content_template;

            $content = ob_get_clean();

            if (!is_string($content)) {
                return [
                    'success' => false,
                    'code' => 'content_render_failed',
                    'html' => null,
                ];
            }

            ob_start();

            include $this->base_template;

            $html = ob_get_clean();

            if (
                !is_string($html)
                || trim($html) === ''
            ) {
                return [
                    'success' => false,
                    'code' => 'base_render_failed',
                    'html' => null,
                ];
            }

            return [
                'success' => true,
                'code' => 'notification_rendered',
                'html' => $html,
            ];

        } catch (Throwable $throwable) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            $this->log(
                'Render exception: '
                . $throwable->getMessage()
            );

            return [
                'success' => false,
                'code' => 'render_exception',
                'html' => null,
            ];
        }
    }

    /**
     * Resolve the historical tour name regardless of active/inactive status.
     */
    private function resolve_tour_name(
        int $tour_id
    ): string {
        if (
            $tour_id <= 0
            || !($this->connection instanceof mysqli)
        ) {
            return '';
        }

        $statement =
            $this->connection->prepare(
                'SELECT name
                 FROM tours
                 WHERE tour_id = ?
                 LIMIT 1'
            );

        if (!$statement) {
            return '';
        }

        $name = '';

        try {
            if (!$statement->bind_param(
                'i',
                $tour_id
            )) {
                return '';
            }

            if (!$statement->execute()) {
                return '';
            }

            if (!$statement->bind_result($name)) {
                return '';
            }

            if (!$statement->fetch()) {
                return '';
            }

            return trim((string) $name);

        } finally {
            $statement->close();
        }
    }

    private function is_valid_email(
        string $email
    ): bool {
        if ($email === '') {
            return false;
        }

        if (function_exists('is_email')) {
            return is_email($email) !== false;
        }

        return filter_var(
            $email,
            FILTER_VALIDATE_EMAIL
        ) !== false;
    }

    /**
     * Acquire a short per-notification MariaDB advisory lock.
     *
     * Null connection is allowed only for isolated injected QA.
     */
    private function acquire_lock(
        string $lock_name
    ): bool {
        if (!($this->connection instanceof mysqli)) {
            return true;
        }

        $statement =
            $this->connection->prepare(
                'SELECT GET_LOCK(?, 0)'
            );

        if (!$statement) {
            return false;
        }

        $result = null;

        try {
            if (!$statement->bind_param(
                's',
                $lock_name
            )) {
                return false;
            }

            if (!$statement->execute()) {
                return false;
            }

            if (!$statement->bind_result($result)) {
                return false;
            }

            if (!$statement->fetch()) {
                return false;
            }

            return (int) $result === 1;

        } finally {
            $statement->close();
        }
    }

    private function release_lock(
        string $lock_name
    ): void {
        if (!($this->connection instanceof mysqli)) {
            return;
        }

        $statement =
            $this->connection->prepare(
                'SELECT RELEASE_LOCK(?)'
            );

        if (!$statement) {
            return;
        }

        try {
            if (!$statement->bind_param(
                's',
                $lock_name
            )) {
                return;
            }

            $statement->execute();

        } finally {
            $statement->close();
        }
    }

    private function success(
        string $code,
        int $notification_id,
        string $status
    ): array {
        return [
            'success' => true,
            'code' => $code,
            'notification_id' => $notification_id,
            'status' => $status,
        ];
    }

    private function failure(
        string $code,
        int $notification_id = 0,
        ?string $status = null
    ): array {
        return [
            'success' => false,
            'code' => $code,
            'notification_id' => $notification_id,
            'status' => $status,
        ];
    }

    private function log(
        string $message
    ): void {
        if (function_exists('error_log')) {
            error_log(
                'MRHBA Organized Team Notification Dispatcher: '
                . $message
            );
        }
    }
}
