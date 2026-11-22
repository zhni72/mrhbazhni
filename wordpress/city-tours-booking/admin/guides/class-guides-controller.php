<?php
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/../../includes/class-guide-qualification-eligibility.php';

class CityToursGuidesController {
    public function __construct() {
        add_action('wp_ajax_ctb_handle_guide', [$this, 'handle_guide_ajax']);
    }

    private function authorized_request(): bool {
        $nonce = $_POST['ctb_guide_nonce'] ?? ($_POST['nonce'] ?? '');
        return current_user_can('manage_options') && is_string($nonce)
            && (bool) wp_verify_nonce(wp_unslash($nonce), 'ctb_guide_nonce');
    }

    public function handle_guide_ajax() {
        if (!$this->authorized_request()) {
            wp_send_json_error(['message' => 'Permission denied or expired security token.'], 403);
            return;
        }
        $raw = $_POST['guide_data'] ?? '';
        $data = is_string($raw) ? json_decode(wp_unslash($raw), true) : null;
        $result = $this->save_action($_POST['guide_action'] ?? '', $data);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
            return;
        }
        wp_send_json_success(['message' => 'Guide saved successfully.']);
    }

    private function save_action($action, $data) {
        if (!is_array($data) || !is_string($action)) {
            return new WP_Error('guide_input', 'Invalid guide data.');
        }
        require_once __DIR__ . '/class-guide-saver.php';
        if ($action === 'delete_guide') {
            $id = $data['guide_id'] ?? null;
            if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) {
                return new WP_Error('guide_input', 'Invalid guide ID.');
            }
            return CityToursGuideSaver::delete_guide((int) $id) ?: new WP_Error('guide_save', 'Unable to delete the guide.');
        }
        if (!in_array($action, ['add_guide', 'update_guide'], true)) {
            return new WP_Error('guide_action', 'Unknown guide action.');
        }
        foreach (['first_name', 'last_name', 'email', 'phone', 'ville'] as $key) {
            if (isset($data[$key]) && !is_string($data[$key])) {
                return new WP_Error('guide_input', 'Guide fields must contain text.');
            }
            $data[$key] = $key === 'email' ? trim($data[$key] ?? '') : sanitize_text_field($data[$key] ?? '');
        }
        if ($data['first_name'] === '' || $data['last_name'] === '') {
            return new WP_Error('guide_input', 'First name and last name are required.');
        }
        foreach (['languages', 'categories'] as $key) {
            $data[$key] = $data[$key] ?? [];
            if (!is_array($data[$key])) {
                return new WP_Error('guide_input', 'Languages and categories must be lists.');
            }
            foreach ($data[$key] as &$value) {
                if (!is_string($value)) {
                    return new WP_Error('guide_input', 'Languages and categories must contain text.');
                }
                $value = sanitize_text_field($value);
            }
            unset($value);
        }
        if ($action === 'update_guide') {
            $id = $data['guide_id'] ?? null;
            if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) {
                return new WP_Error('guide_input', 'Invalid guide ID.');
            }
            $result = CityToursGuideSaver::update_guide($data);
        } else {
            $result = CityToursGuideSaver::save_guide($data);
        }
        return is_wp_error($result) || $result ? $result : new WP_Error('guide_save', 'Unable to save the guide.');
    }

    public function display_guides_list() {
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        require_once __DIR__ . '/class-guide-saver.php';
        $guides = CityToursGuideSaver::get_all_guides();
        include __DIR__ . '/views/guides-list.php';
    }

    public function display_guide_form() {
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        require_once __DIR__ . '/class-guide-saver.php';
        $guide_id = isset($_GET['guide_id']) && is_scalar($_GET['guide_id']) ? intval($_GET['guide_id']) : 0;
        $guide = $guide_id > 0 ? CityToursGuideSaver::get_guide_by_id($guide_id) : null;
        if ($guide_id > 0 && !$guide) {
            wp_die('Guide not found.');
        }
        $notice = '';
        $error = '';
        $submitted = null;
        if (isset($_POST['ctb_save_guide'])) {
            if (!$this->authorized_request()) {
                $error = 'Permission denied or expired security token.';
            } else {
                $submitted = wp_unslash($_POST);
                // The edit target comes from the loaded guide, not an arbitrary POST ID.
                $submitted['guide_id'] = $guide_id;
                $result = $this->save_action($guide_id > 0 ? 'update_guide' : 'add_guide', $submitted);
                if (is_wp_error($result)) {
                    $error = $result->get_error_message();
                } else {
                    $notice = 'Guide saved successfully.';
                    if ($guide_id === 0) {
                        $guide_id = (int) $result;
                    }
                    $guide = CityToursGuideSaver::get_guide_by_id($guide_id);
                    $submitted = null;
                }
            }
        }
        include __DIR__ . '/views/guide-form.php';
    }
}
