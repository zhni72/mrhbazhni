<?php
if (!defined('ABSPATH')) exit;

class CityToursGuideAvailabilityConfirmation {
    const ACTION = 'ctb_guide_confirm_availability';
    const STATUS_CONFIRMED = 'confirmed';

    public static function init() {
        add_action('admin_post_nopriv_' . self::ACTION, [__CLASS__, 'handle_confirmation']);
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle_confirmation']);
    }

    public static function build_confirmation_url($assignment_id, $reservation_id, $guide_id) {
        $assignment_id = intval($assignment_id);
        $reservation_id = intval($reservation_id);
        $guide_id = intval($guide_id);

        if ($assignment_id <= 0 || $reservation_id <= 0 || $guide_id <= 0) {
            return '';
        }

        return add_query_arg([
            'action' => self::ACTION,
            'assignment_id' => $assignment_id,
            'reservation_id' => $reservation_id,
            'guide_id' => $guide_id,
            'token' => self::generate_token($assignment_id, $reservation_id, $guide_id),
        ], admin_url('admin-post.php'));
    }

    public static function generate_token($assignment_id, $reservation_id, $guide_id) {
        $payload = implode('|', [
            intval($assignment_id),
            intval($reservation_id),
            intval($guide_id),
        ]);

        return hash_hmac('sha256', $payload, wp_salt('auth'));
    }

    public static function validate_token($assignment_id, $reservation_id, $guide_id, $token) {
        $expected = self::generate_token($assignment_id, $reservation_id, $guide_id);
        return is_string($token) && hash_equals($expected, $token);
    }

    public static function handle_confirmation() {
        $assignment_id = isset($_GET['assignment_id']) ? absint($_GET['assignment_id']) : 0;
        $reservation_id = isset($_GET['reservation_id']) ? absint($_GET['reservation_id']) : 0;
        $guide_id = isset($_GET['guide_id']) ? absint($_GET['guide_id']) : 0;
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';

        if (
            $assignment_id <= 0 ||
            $reservation_id <= 0 ||
            $guide_id <= 0 ||
            !self::validate_token($assignment_id, $reservation_id, $guide_id, $token)
        ) {
            self::render_result_page('invalid');
        }

        self::load_reservation_saver();
        $result = CityToursReservationSaver::confirm_guide_assignment($assignment_id, $reservation_id, $guide_id);

        if (!$result['success']) {
            self::render_result_page('invalid');
        }

        if (!empty($result['already_confirmed'])) {
            self::render_result_page('already');
        }

        self::send_admin_confirmation_notification($reservation_id);
        self::render_result_page('success');
    }

    private static function send_admin_confirmation_notification($reservation_id) {
        if (!class_exists('MRHBA_Email_Sender')) {
            $sender_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/notifications/class-email-sender.php';
            if (file_exists($sender_path)) {
                require_once $sender_path;
            }
        }

        if (class_exists('MRHBA_Email_Sender')) {
            MRHBA_Email_Sender::get_instance()->send_guide_confirmation_admin_email($reservation_id);
        }
    }

    private static function load_reservation_saver() {
        if (!class_exists('CityToursReservationSaver')) {
            require_once plugin_dir_path(__FILE__) . 'class-reservation-saver.php';
        }
    }

    private static function render_result_page($state) {
        $title = __('Guide availability confirmation', 'mrhbazhni-booking');
        $messages = [
            'success' => __('Thank you. Your availability has been confirmed.', 'mrhbazhni-booking'),
            'already' => __('Your availability was already confirmed.', 'mrhbazhni-booking'),
            'invalid' => __('This confirmation link is invalid. Please contact Mrhbazhni support.', 'mrhbazhni-booking'),
        ];
        $message = $messages[$state] ?? $messages['invalid'];
        $is_success = in_array($state, ['success', 'already'], true);

        status_header($is_success ? 200 : 403);
        nocache_headers();
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html($title); ?></title>
            <style>
                body {
                    margin: 0;
                    min-height: 100vh;
                    display: grid;
                    place-items: center;
                    background: #f8f3ea;
                    color: #162235;
                    font-family: Arial, Helvetica, sans-serif;
                }
                .mrhba-confirmation-card {
                    width: min(560px, calc(100% - 32px));
                    background: #fff;
                    border: 1px solid #eadfca;
                    border-radius: 24px;
                    box-shadow: 0 18px 42px rgba(22, 34, 53, 0.12);
                    padding: 34px 28px;
                    text-align: center;
                }
                .mrhba-confirmation-kicker {
                    color: #d8b46a;
                    font-size: 12px;
                    font-weight: 700;
                    letter-spacing: 0.12em;
                    margin: 0 0 10px;
                    text-transform: uppercase;
                }
                h1 {
                    color: #162235;
                    font-size: 28px;
                    line-height: 1.2;
                    margin: 0 0 14px;
                }
                p {
                    color: #3e4c61;
                    font-size: 16px;
                    line-height: 1.6;
                    margin: 0;
                }
            </style>
        </head>
        <body>
            <main class="mrhba-confirmation-card">
                <p class="mrhba-confirmation-kicker"><?php esc_html_e('Mrhbazhni guide team', 'mrhbazhni-booking'); ?></p>
                <h1><?php echo esc_html($title); ?></h1>
                <p><?php echo esc_html($message); ?></p>
            </main>
        </body>
        </html>
        <?php
        exit;
    }
}

CityToursGuideAvailabilityConfirmation::init();
