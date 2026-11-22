<?php
/**
 * Customer tour reminder scheduler and sender.
 *
 * Sends a single premium reminder around 24 hours before a confirmed tour.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Customer_Tour_Reminder {
    const HOOK = 'mrhba_customer_tour_reminder_hourly';
    const NOTIFICATION_TYPE = 'customer-tour-reminder';
    const CHANNEL = 'email';
    const RECIPIENT_TYPE = 'client';

    private static $instance = null;
    private $template_dir;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        $this->template_dir = plugin_dir_path(__FILE__) . 'views/templates/';

        add_action(self::HOOK, [$this, 'send_due_reminders']);

        if ($this->cron_enabled() && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
        }
    }

    /**
     * Return due reminders without sending.
     *
     * @param int $window_minutes Minutes around the 24h target.
     * @return array
     */
    public function dry_run($window_minutes = 60) {
        return $this->get_due_reservations($window_minutes);
    }

    /**
     * Send all due reminders. Intended for WP-Cron.
     *
     * @return array
     */
    public function send_due_reminders() {
        if (!$this->cron_enabled()) {
            return [
                $this->result(false, 'cron_disabled'),
            ];
        }

        $results = [];

        foreach ($this->get_due_reservations() as $reservation) {
            $results[] = $this->send_one_reservation((int) $reservation['reservation_id']);
        }

        return $results;
    }

    /**
     * Send a reminder for one controlled reservation.
     *
     * @param int $reservation_id Reservation ID.
     * @return array
     */
    public function send_one_reservation($reservation_id) {
        $reservation_id = absint($reservation_id);

        if ($reservation_id <= 0) {
            return $this->result(false, 'invalid_reservation_id');
        }

        $reservation = $this->get_reservation($reservation_id);
        if (!$reservation) {
            return $this->result(false, 'reservation_not_found', ['reservation_id' => $reservation_id]);
        }

        $eligibility = $this->validate_reservation($reservation, false);
        if (!$eligibility['eligible']) {
            return $this->result(false, $eligibility['reason'], ['reservation_id' => $reservation_id]);
        }

        $dedupe_key = $this->get_dedupe_key($reservation_id);
        if ($this->has_sent_notification($dedupe_key)) {
            return $this->result(false, 'already_sent', [
                'reservation_id' => $reservation_id,
                'dedupe_key' => $dedupe_key,
            ]);
        }

        $data = $this->build_template_data($reservation);
        $subject = sprintf(
            __('Your Mrhbazhni tour is tomorrow - Reservation #%d', 'mrhbazhni-booking'),
            $reservation_id
        );

        $sent = $this->send_email($data['client_email'], $subject, 'customer-tour-reminder', $data);

        if ($sent) {
            $this->log_notification($dedupe_key, $reservation, $subject, 'sent', null, $data);
            return $this->result(true, 'sent', [
                'reservation_id' => $reservation_id,
                'recipient_email' => $data['client_email'],
                'dedupe_key' => $dedupe_key,
            ]);
        }

        $this->log_notification($dedupe_key, $reservation, $subject, 'failed', 'wp_mail returned false', $data);
        return $this->result(false, 'send_failed', [
            'reservation_id' => $reservation_id,
            'recipient_email' => $data['client_email'],
            'dedupe_key' => $dedupe_key,
        ]);
    }

    private function get_due_reservations($window_minutes = 60) {
        if (!$this->load_external_db()) {
            return [];
        }

        $timezone = $this->get_timezone();
        $now = new DateTimeImmutable('now', $timezone);
        $target = $now->modify('+24 hours');
        $start = $target->modify('-' . absint($window_minutes) . ' minutes');
        $end = $target->modify('+' . absint($window_minutes) . ' minutes');

        $date_start = $start->format('Y-m-d');
        $date_end = $end->format('Y-m-d');

        $sql = "
            SELECT r.*, t.name AS tour_name, ts.start_time, ts.end_time,
                   ga.assignment_id,
                   ga.guide_id,
                   ga.status AS guide_assignment_status,
                   CONCAT_WS(' ', g.first_name, g.last_name) AS guide_name,
                   g.email AS guide_email,
                   g.phone AS guide_phone
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                AND ga.status IN ('assigned', 'confirmed')
            LEFT JOIN guides g ON ga.guide_id = g.guide_id
            WHERE r.status IN ('confirmed', 'completed')
              AND r.reservation_date BETWEEN '{$date_start}' AND '{$date_end}'
              AND r.customer_email IS NOT NULL
              AND r.customer_email != ''
              AND r.customer_email != 'temp@example.com'
              AND r.customer_name NOT LIKE '%checkout%'
            ORDER BY r.reservation_date ASC, ts.start_time ASC, r.reservation_id ASC
        ";

        $reservations = CityToursExternalDB::get_results($sql);
        $eligible = [];

        foreach ($reservations as $reservation) {
            $validation = $this->validate_reservation($reservation, true, $start, $end);
            if ($validation['eligible']) {
                $reservation['dedupe_key'] = $this->get_dedupe_key((int) $reservation['reservation_id']);
                $reservation['scheduled_for'] = $this->get_reminder_scheduled_for($reservation)->format('Y-m-d H:i:s');
                $eligible[] = $reservation;
            }
        }

        return $eligible;
    }

    private function get_reservation($reservation_id) {
        if (!$this->load_external_db()) {
            return null;
        }

        $reservation_id = absint($reservation_id);

        return CityToursExternalDB::get_row("
            SELECT r.*, t.name AS tour_name, ts.start_time, ts.end_time,
                   ga.assignment_id,
                   ga.guide_id,
                   ga.status AS guide_assignment_status,
                   CONCAT_WS(' ', g.first_name, g.last_name) AS guide_name,
                   g.email AS guide_email,
                   g.phone AS guide_phone
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                AND ga.status IN ('assigned', 'confirmed')
            LEFT JOIN guides g ON ga.guide_id = g.guide_id
            WHERE r.reservation_id = {$reservation_id}
        ");
    }

    private function validate_reservation($reservation, $require_due_window = true, $window_start = null, $window_end = null) {
        $status = strtolower(trim((string) ($reservation['status'] ?? '')));
        if (!in_array($status, ['confirmed', 'completed'], true)) {
            return ['eligible' => false, 'reason' => 'invalid_status'];
        }

        $email = trim((string) ($reservation['customer_email'] ?? ''));
        if (!is_email($email) || strcasecmp($email, 'temp@example.com') === 0) {
            return ['eligible' => false, 'reason' => 'invalid_customer_email'];
        }

        $name = trim((string) ($reservation['customer_name'] ?? ''));
        if ($name === '' || stripos($name, 'checkout') !== false) {
            return ['eligible' => false, 'reason' => 'incomplete_checkout_customer'];
        }

        $tour_datetime = $this->get_tour_datetime($reservation);
        $now = new DateTimeImmutable('now', $this->get_timezone());
        if ($tour_datetime <= $now) {
            return ['eligible' => false, 'reason' => 'past_tour'];
        }

        if ($require_due_window) {
            if (!$window_start || !$window_end) {
                return ['eligible' => false, 'reason' => 'missing_due_window'];
            }

            if ($tour_datetime < $window_start || $tour_datetime > $window_end) {
                return ['eligible' => false, 'reason' => 'not_due'];
            }
        }

        if ($this->has_sent_notification($this->get_dedupe_key((int) $reservation['reservation_id']))) {
            return ['eligible' => false, 'reason' => 'already_sent'];
        }

        return ['eligible' => true, 'reason' => 'eligible'];
    }

    private function build_template_data($reservation) {
        $order = null;
        $order_id = absint($reservation['woocommerce_order_id'] ?? 0);
        if ($order_id > 0 && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }

        $start_time = $this->format_time($reservation['start_time'] ?? '');
        $end_time = $this->format_time($reservation['end_time'] ?? '');
        $time_slot = trim($start_time . ($end_time ? ' - ' . $end_time : ''));
        if ($time_slot === '') {
            $time_slot = __('Time to be confirmed', 'mrhbazhni-booking');
        }

        $customer_name = trim((string) ($reservation['customer_name'] ?? ''));
        $customer_email = trim((string) ($reservation['customer_email'] ?? ''));

        if ($order) {
            $billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            if ($billing_name !== '') {
                $customer_name = $billing_name;
            }
            if ($order->get_billing_email()) {
                $customer_email = $order->get_billing_email();
            }
        }

        return [
            'reservation_id' => absint($reservation['reservation_id'] ?? 0),
            'woocommerce_order_id' => $order_id,
            'client_name' => $customer_name ?: __('Guest', 'mrhbazhni-booking'),
            'client_email' => $customer_email,
            'tour_name' => $reservation['tour_name'] ?: __('Private Morocco tour', 'mrhbazhni-booking'),
            'tour_date' => $this->format_date($reservation['reservation_date'] ?? ''),
            'tour_time' => $time_slot,
            'adults' => absint($reservation['adults'] ?? 0),
            'children' => absint($reservation['children'] ?? 0),
            'meeting_point' => get_option('mrhba_meeting_point', __('Confirmed meeting point will be shared by our local team.', 'mrhbazhni-booking')),
            'guide_name' => trim((string) ($reservation['guide_name'] ?? '')),
            'guide_assignment_status' => $reservation['guide_assignment_status'] ?? '',
            'support_email' => apply_filters('mrhba_contact_email', 'contact@mrhbazhni.com'),
            'support_phone' => apply_filters('mrhba_contact_phone', '+212 664 906 790'),
        ];
    }

    private function send_email($to, $subject, $template_name, $data) {
        if (!is_email($to)) {
            return false;
        }

        $content_template = $this->template_dir . "{$template_name}.php";
        $base_template = $this->template_dir . 'email-template-base.php';

        if (!file_exists($content_template) || !file_exists($base_template)) {
            error_log("MRHBA reminder template missing: {$template_name}");
            return false;
        }

        extract($data, EXTR_SKIP);

        ob_start();
        include $content_template;
        $content = ob_get_clean();

        ob_start();
        include $base_template;
        $html = ob_get_clean();

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: Mrhbazhni <contact@mrhbazhni.com>',
            'Reply-To: Mrhbazhni <contact@mrhbazhni.com>',
            'X-Mailer: Mrhbazhni Booking System',
        ];

        return wp_mail($to, $subject, $html, $headers);
    }

    private function has_sent_notification($dedupe_key) {
        if (!$this->load_external_db()) {
            return false;
        }

        $dedupe_key_sql = $this->escape($dedupe_key);
        $row = CityToursExternalDB::get_row("
            SELECT id
            FROM notifications
            WHERE dedupe_key = '{$dedupe_key_sql}'
              AND email_status = 'sent'
            LIMIT 1
        ");

        return !empty($row);
    }

    private function log_notification($dedupe_key, $reservation, $subject, $status, $error, $context) {
        if (!$this->load_external_db()) {
            return false;
        }

        $now = current_time('mysql');
        $reservation_id = absint($reservation['reservation_id'] ?? 0);
        $order_id = absint($reservation['woocommerce_order_id'] ?? 0);
        $recipient_email = sanitize_email($context['client_email'] ?? $reservation['customer_email'] ?? '');
        $recipient_name = sanitize_text_field($context['client_name'] ?? $reservation['customer_name'] ?? '');
        $scheduled_for = $this->get_reminder_scheduled_for($reservation)->format('Y-m-d H:i:s');
        $existing = $this->get_notification_by_dedupe_key($dedupe_key);

        $data = [
            'channel' => self::CHANNEL,
            'notification_type' => self::NOTIFICATION_TYPE,
            'dedupe_key' => $dedupe_key,
            'recipient_type' => self::RECIPIENT_TYPE,
            'recipient_id' => null,
            'recipient_email' => $recipient_email,
            'recipient_name' => $recipient_name,
            'from_email' => 'contact@mrhbazhni.com',
            'from_name' => 'Mrhbazhni',
            'reply_to_email' => 'contact@mrhbazhni.com',
            'reservation_id' => $reservation_id,
            'woocommerce_order_id' => $order_id ?: null,
            'subject' => $subject,
            'template' => 'customer-tour-reminder.php',
            'scheduled_for' => $scheduled_for,
            'message' => '',
            'email_status' => $status,
            'attempt_count' => $existing ? ((int) ($existing['attempt_count'] ?? 0) + 1) : 1,
            'sent_at' => $status === 'sent' ? $now : null,
            'last_error' => $error,
            'context_json' => wp_json_encode($context),
            'updated_at' => $now,
        ];

        if ($existing) {
            return CityToursExternalDB::update('notifications', $data, ['id' => $existing['id']]);
        }

        $data['created_at'] = $now;
        return CityToursExternalDB::insert('notifications', $data);
    }

    private function get_notification_by_dedupe_key($dedupe_key) {
        if (!$this->load_external_db()) {
            return null;
        }

        $dedupe_key_sql = $this->escape($dedupe_key);
        return CityToursExternalDB::get_row("
            SELECT *
            FROM notifications
            WHERE dedupe_key = '{$dedupe_key_sql}'
            LIMIT 1
        ");
    }

    private function get_dedupe_key($reservation_id) {
        return 'customer-tour-reminder:reservation:' . absint($reservation_id) . ':24h';
    }

    private function get_tour_datetime($reservation) {
        $date = $reservation['reservation_date'] ?? date('Y-m-d');
        $time = $reservation['start_time'] ?? '00:00:00';

        return new DateTimeImmutable(trim($date . ' ' . $time), $this->get_timezone());
    }

    private function get_reminder_scheduled_for($reservation) {
        return $this->get_tour_datetime($reservation)->modify('-24 hours');
    }

    private function get_timezone() {
        if (function_exists('wp_timezone')) {
            return wp_timezone();
        }

        return new DateTimeZone(get_option('timezone_string') ?: 'Africa/Casablanca');
    }

    private function format_date($date) {
        $timestamp = strtotime($date);
        return $timestamp ? date_i18n(get_option('date_format'), $timestamp) : __('Date to be confirmed', 'mrhbazhni-booking');
    }

    private function format_time($time) {
        if (!$time) {
            return '';
        }

        $timestamp = strtotime($time);
        return $timestamp ? date('H:i', $timestamp) : $time;
    }

    private function load_external_db() {
        if (!class_exists('CityToursExternalDB')) {
            $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
            if (file_exists($db_path)) {
                require_once $db_path;
            }
        }

        return class_exists('CityToursExternalDB') && CityToursExternalDB::get_connection();
    }

    private function cron_enabled() {
        $enabled = get_option('mrhba_customer_tour_reminder_cron_enabled', 'no') === 'yes';

        return (bool) apply_filters('mrhba_customer_tour_reminder_cron_enabled', $enabled);
    }

    private function escape($value) {
        $connection = CityToursExternalDB::get_connection();
        if ($connection && method_exists($connection, 'real_escape_string')) {
            return $connection->real_escape_string((string) $value);
        }

        return addslashes((string) $value);
    }

    private function result($success, $code, $data = []) {
        return array_merge([
            'success' => (bool) $success,
            'code' => $code,
        ], $data);
    }
}

MRHBA_Customer_Tour_Reminder::get_instance();
