<?php
/**
 * Mrhbazhni Email Sender - Utilise les templates personnalisés
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Email_Sender {
    
    private static $instance = null;
    private $template_dir;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Chemin vers les templates
        $this->template_dir = plugin_dir_path(__FILE__) . 'views/templates/';
        
        if (false === get_option('mrhba_admin_notification_email')) {
            add_option('mrhba_admin_notification_email', 'operations@mrhbazhni.com');
        }
        
        // Désactiver les emails WooCommerce par défaut
        add_filter('woocommerce_email_enabled_new_order', '__return_false');
        add_filter('woocommerce_email_enabled_customer_processing_order', '__return_false');
        add_filter('woocommerce_email_enabled_customer_completed_order', '__return_false');
        
        // Déclencher nos emails après checkout
        add_action('woocommerce_checkout_order_processed', [$this, 'send_booking_notifications'], 20, 3);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'send_store_api_booking_notifications'], 20, 1);
        add_action('woocommerce_new_order', [$this, 'send_admin_alert_for_order'], 30, 2);
        add_action('woocommerce_thankyou', [$this, 'send_admin_alert_for_order'], 30, 1);
        add_action('woocommerce_order_status_completed', [$this, 'send_payment_notification'], 20, 2);
        add_action('woocommerce_payment_complete', [$this, 'send_payment_notification_for_paid_order'], 20, 1);
        add_action('woocommerce_order_status_processing', [$this, 'send_payment_notification_for_processing_order'], 20, 2);
        add_action('ctb_guide_assigned', [$this, 'send_guide_assignment_for_reservation'], 10, 2);
        
        // Ajouter le menu admin
        add_action('admin_menu', [$this, 'add_admin_menu']);
    }
    
    /**
     * Envoyer les notifications après checkout
     */
    public function send_booking_notifications($order_id, $posted_data, $order) {
        return $this->send_booking_notifications_for_order($order_id, $order);
    }

    public function send_store_api_booking_notifications($order) {
        return $this->send_booking_notifications_for_order($order);
    }

    private function send_booking_notifications_for_order($order_id, $order = null) {
        if (!$order && is_a($order_id, 'WC_Order')) {
            $order = $order_id;
        } elseif (!$order && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }

        if (!$order || !is_a($order, 'WC_Order')) {
            return false;
        }

        $order_id = $order->get_id();
        error_log("📧 MRHBA: Début envoi notifications pour commande #{$order_id}");
        
        // Récupérer les données via le contrat de ligne de commande quand disponible.
        $data = $this->get_order_booking_data($order);
        if (!$data) {
            error_log("❌ MRHBA: Aucune réservation trouvée");
            return;
        }

        $reservation_id = intval($data['reservation_id'] ?? 0);
        if (!$data || empty($data['client_email'])) {
            $order->add_order_note('Mrhbazhni booking confirmation not sent: missing customer email.');
            return false;
        }
        
        // Envoyer email client
        if (!$order->get_meta('_mrhba_client_booking_confirmation_sent')) {
            $client_sent = $this->send_client_email($data);
            if ($client_sent) {
                $order->update_meta_data('_mrhba_client_booking_confirmation_sent', current_time('mysql'));
                $order->add_order_note('Mrhbazhni booking confirmation sent.');
                $order->save();
            } else {
                $order->add_order_note('Mrhbazhni booking confirmation failed.');
            }
        }
        
        // Envoyer email admin
        if (!$order->get_meta('_mrhba_admin_booking_alert_sent') && !$order->get_meta('_mrhba_admin_alert_sent')) {
            $admin_sent = $this->send_admin_email($data);
            if ($admin_sent) {
                $now = current_time('mysql');
                $order->update_meta_data('_mrhba_admin_booking_alert_sent', $now);
                $order->update_meta_data('_mrhba_admin_alert_sent', $now);
                $order->add_order_note('Mrhbazhni admin booking alert sent.');
                $order->save();
            } else {
                $order->add_order_note('Mrhbazhni admin booking alert failed.');
            }
        }
        
        // Envoyer email guide si assigné
        if (!empty($data['guide_email']) && !$order->get_meta('_mrhba_guide_assignment_email_sent')) {
            $guide_sent = $this->send_guide_email($data);
            if ($guide_sent) {
                $order->update_meta_data('_mrhba_guide_assignment_email_sent', current_time('mysql'));
                $order->add_order_note('Mrhbazhni guide assignment email sent.');
                $order->save();
            } else {
                $order->add_order_note('Mrhbazhni guide assignment email failed.');
            }
        }
        
        error_log("✅ MRHBA: Notifications envoyées pour réservation #{$reservation_id}");
    }
    
    /**
     * Envoyer uniquement l'alerte admin quand le hook checkout principal ne passe pas.
     */
    public function send_admin_alert_for_order($order_id, $order = null) {
        if (!$order) {
            $order = wc_get_order($order_id);
        }
        
        if (!$order) {
            return false;
        }
        
        if ($order->get_meta('_mrhba_admin_booking_alert_sent') || $order->get_meta('_mrhba_admin_alert_sent')) {
            return false;
        }
        
        $data = $this->get_order_booking_data($order);
        if (!$data) {
            return false;
        }

        $sent = $this->send_admin_email($data);
        
        if ($sent) {
            $now = current_time('mysql');
            $order->update_meta_data('_mrhba_admin_booking_alert_sent', $now);
            $order->update_meta_data('_mrhba_admin_alert_sent', $now);
            $order->add_order_note('Mrhbazhni admin booking alert sent.');
            $order->save();
        }
        return $sent;
    }
    
    /**
     * Envoyer notification de paiement
     */
    public function send_payment_notification($order_id, $order) {
        return $this->send_paid_order_payment_confirmation($order_id, $order, true);
    }

    /**
     * Envoyer la confirmation de paiement quand Woo marque la commande payee.
     */
    public function send_payment_notification_for_paid_order($order_id) {
        return $this->send_paid_order_payment_confirmation($order_id, null, false);
    }

    /**
     * Envoyer la confirmation paiement pour les commandes PayPal capturees restees Processing.
     */
    public function send_payment_notification_for_processing_order($order_id, $order) {
        return $this->send_paid_order_payment_confirmation($order_id, $order, false);
    }

    /**
     * Envoyer la confirmation paiement avec garde anti-doublon.
     */
    private function send_paid_order_payment_confirmation($order_id, $order = null, $allow_completed_bacs = false) {
        if (!$order && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }

        if (!$order || !is_a($order, 'WC_Order')) {
            return false;
        }

        if ($order->get_meta('_mrhba_payment_confirmation_sent')) {
            return false;
        }

        if ($order->has_status(['pending', 'on-hold', 'failed', 'cancelled', 'refunded'])) {
            return false;
        }

        if (!$order->is_paid()) {
            return false;
        }

        $payment_method = strtolower((string) $order->get_payment_method());
        $transaction_id = trim((string) $order->get_transaction_id());
        $is_paypal = (
            false !== strpos($payment_method, 'paypal') ||
            false !== strpos($payment_method, 'ppcp')
        );
        $is_bacs = ($payment_method === 'bacs');
        $allow_bacs_without_transaction = (
            $is_bacs
            && (
                $order->has_status('processing') ||
                ($allow_completed_bacs && $order->has_status('completed'))
            )
        );

        if (!$is_paypal && !$allow_bacs_without_transaction && $transaction_id === '') {
            return false;
        }

        $data = $this->get_order_booking_data($order);
        if (!$data) {
            $order->add_order_note('Mrhbazhni payment confirmation not sent: missing reservation link.');
            return false;
        }

        if (!$data || empty($data['client_email'])) {
            $order->add_order_note('Mrhbazhni payment confirmation not sent: missing customer email.');
            return false;
        }

        $sent = $this->send_payment_email($data);
        if ($sent) {
            $order->update_meta_data('_mrhba_payment_confirmation_sent', current_time('mysql'));
            $order->add_order_note('Mrhbazhni payment confirmation sent.');
            $order->save();
            return true;
        }

        $order->add_order_note('Mrhbazhni payment confirmation failed.');
        return false;
    }
    
    /**
     * Envoyer l'email guide après assignation ou réassignation admin
     */
    public function send_guide_assignment_for_reservation($guide_id, $reservation_id) {
        $reservation_id = intval($reservation_id);
        $guide_id = intval($guide_id);
        
        if (!$reservation_id || !$guide_id) {
            error_log("MRHBA: Assignation guide invalide - guide_id={$guide_id}, reservation_id={$reservation_id}");
            return false;
        }
        
        $data = $this->get_booking_data($reservation_id);
        
        if (empty($data['guide_email'])) {
            error_log("MRHBA: Aucun email guide trouvé pour réservation #{$reservation_id}");
            return false;
        }
        
        $sent = $this->send_guide_email($data);
        error_log(($sent ? "✅" : "❌") . " MRHBA: Email guide assignation manuelle réservation #{$reservation_id}");
        
        return $sent;
    }
    
    /**
     * Récupérer l'ID de réservation
     */
    private function get_reservation_id($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        
        if (!$order) return null;
        
        foreach ($order->get_items() as $item) {
            $reservation_id = $item->get_meta('_mrhba_reservation_id');
            if ($reservation_id) return $reservation_id;
        }
        
        return $order->get_meta('_mrhba_reservation_id');
    }

    /**
     * Resolve order-triggered booking notifications without changing legacy manual flows.
     */
    private function get_order_booking_data($order) {
        $organized_item = $this->get_organized_order_item($order);
        if ($organized_item) {
            return $this->get_organized_booking_data($organized_item['reservation_id'], $order, $organized_item['item']);
        }

        $reservation_id = $this->get_reservation_id($order);
        if (!$reservation_id) {
            return false;
        }

        return $this->get_booking_data($reservation_id, $order);
    }

    /**
     * Find the first Organized booking line item on a WooCommerce order.
     */
    private function get_organized_order_item($order) {
        if (!$order || !is_object($order) || !method_exists($order, 'get_items')) {
            return null;
        }

        foreach ($order->get_items('line_item') as $item) {
            if (!is_object($item) || !method_exists($item, 'get_meta')) {
                continue;
            }

            if ((string) $item->get_meta('_mrhba_booking_type') !== 'organized_trip') {
                continue;
            }

            $reservation_id = intval($item->get_meta('_mrhba_organized_reservation_id'));
            if ($reservation_id <= 0) {
                continue;
            }

            return [
                'reservation_id' => $reservation_id,
                'item' => $item,
            ];
        }

        return null;
    }

    /**
     * Build Organized booking data from the external reservation and Woo order item meta.
     */
    private function get_organized_booking_data($reservation_id, $order, $item = null) {
        $reservation_id = intval($reservation_id);
        if ($reservation_id <= 0 || !$order || !is_object($order)) {
            return false;
        }

        if (!$item) {
            $organized_item = $this->get_organized_order_item($order);
            $item = $organized_item ? $organized_item['item'] : null;
        }

        if (!$item || !is_object($item) || !method_exists($item, 'get_meta')) {
            return false;
        }

        if (!class_exists('CityToursExternalDB')) {
            $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }

        $external_db = class_exists('CityToursExternalDB') ? new CityToursExternalDB() : null;
        if (!$external_db) {
            return false;
        }

        $reservation = $external_db->get_row("
            SELECT r.*, t.name as tour_name
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            WHERE r.reservation_id = {$reservation_id}
        ");

        if (!$reservation) {
            return false;
        }

        $departure_date = trim((string) $item->get_meta('_mrhba_departure_date'));
        $pickup_id = intval($item->get_meta('_mrhba_pickup_id'));
        $pickup_label = trim((string) $item->get_meta('_mrhba_pickup_label'));
        $pickup_time = trim((string) $item->get_meta('_mrhba_pickup_time'));
        $adults = intval($item->get_meta('_mrhba_adults'));
        $children = intval($item->get_meta('_mrhba_children'));
        $total_participants = intval($item->get_meta('_mrhba_total_participants'));

        if ($total_participants <= 0) {
            $total_participants = $adults + $children;
        }

        $participants_text = '';
        if ($adults > 0) $participants_text .= sprintf(_n('%d adult', '%d adults', $adults, 'mrhbazhni-booking'), $adults);
        if ($children > 0) $participants_text .= ($participants_text ? ' + ' : '') . sprintf(_n('%d child', '%d children', $children, 'mrhbazhni-booking'), $children);

        $client_name = trim((string)($reservation['customer_name'] ?? ''));
        $client_email = trim((string)($reservation['customer_email'] ?? ''));
        $client_phone = trim((string)($reservation['customer_phone'] ?? ''));
        $placeholder_name = html_entity_decode('&Agrave; compl&eacute;ter au checkout', ENT_QUOTES, 'UTF-8');
        $has_placeholder_customer = (
            $client_name === '' ||
            $client_name === $placeholder_name ||
            strcasecmp($client_email, 'temp@example.com') === 0 ||
            $client_email === ''
        );

        if ($has_placeholder_customer) {
            $billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $billing_email = trim($order->get_billing_email());
            $billing_phone = trim($order->get_billing_phone());

            if ($billing_name !== '') {
                $client_name = $billing_name;
            }

            if ($billing_email !== '') {
                $client_email = $billing_email;
            }

            if ($billing_phone !== '') {
                $client_phone = $billing_phone;
            }
        }

        return [
            'booking_type' => 'organized_trip',
            'reservation_id' => $reservation_id,
            'woocommerce_order_id' => $reservation['woocommerce_order_id'] ?? $order->get_id(),
            'tour_name' => $reservation['tour_name'] ?? __('Organized Morocco experience', 'mrhbazhni-booking'),
            'departure_date' => $this->format_date($departure_date ?: ($reservation['reservation_date'] ?? date('Y-m-d'))),
            'pickup_id' => $pickup_id,
            'pickup_label' => $pickup_label,
            'pickup_time' => $this->format_time($pickup_time),
            'participants' => $participants_text ?: $total_participants,
            'adults' => $adults,
            'children' => $children,
            'total_participants' => $total_participants,
            'total_price' => number_format($reservation['total_price'] ?? 0, 2),
            'currency' => $reservation['currency'] ?? 'EUR',
            'client_name' => $client_name ?: __('Client', 'mrhbazhni-booking'),
            'client_email' => $client_email,
            'client_phone' => $client_phone,
            'payment_method' => $order->get_payment_method_title(),
            'payment_status' => $reservation['payment_status'] ?? ($reservation['status'] ?? ''),
            'booking_status' => $reservation['status'] ?? '',
            'order_edit_url' => admin_url('admin.php?page=wc-orders&action=edit&id=' . intval($order->get_id())),
        ];
    }
    
    /**
     * Récupérer les données de réservation
     */
    private function get_booking_data($reservation_id, $order = null) {
        global $wpdb;
        $reservation_id = intval($reservation_id);
        
        if ($reservation_id <= 0) {
            return false;
        }
        
        // Connexion base externe
        if (!class_exists('CityToursExternalDB')) {
            $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $external_db = class_exists('CityToursExternalDB') ? new CityToursExternalDB() : null;
        
        if ($external_db) {
            $reservation = $external_db->get_row("
                SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time,
                       ga.assignment_id,
                       ga.guide_id,
                       ga.status as guide_assignment_status,
                       g.email as guide_email,
                       CONCAT_WS(' ', g.first_name, g.last_name) as guide_name,
                       g.phone as guide_phone
                FROM reservations r
                LEFT JOIN tours t ON r.tour_id = t.tour_id
                LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
                LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                LEFT JOIN guides g ON ga.guide_id = g.guide_id
                WHERE r.reservation_id = {$reservation_id}
            ");
        } else {
            $reservation = null;
        }
        
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        
        if (!$order && $reservation && isset($reservation['woocommerce_order_id'])) {
            $order = wc_get_order($reservation['woocommerce_order_id']);
        }
        
        $client_name = trim((string)($reservation['customer_name'] ?? ''));
        $client_email = trim((string)($reservation['customer_email'] ?? ''));
        $client_phone = trim((string)($reservation['customer_phone'] ?? ''));
        $placeholder_name = html_entity_decode('&Agrave; compl&eacute;ter au checkout', ENT_QUOTES, 'UTF-8');
        $has_placeholder_customer = (
            $client_name === '' ||
            $client_name === $placeholder_name ||
            strcasecmp($client_email, 'temp@example.com') === 0 ||
            $client_email === ''
        );
        
        if ($has_placeholder_customer && $order) {
            $billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $billing_email = trim($order->get_billing_email());
            $billing_phone = trim($order->get_billing_phone());
            
            if ($billing_name !== '') {
                $client_name = $billing_name;
            }
            
            if ($billing_email !== '') {
                $client_email = $billing_email;
            }
            
            if ($billing_phone !== '') {
                $client_phone = $billing_phone;
            }
        }
        
        $adults = intval($reservation['adults'] ?? 0);
        $children = intval($reservation['children'] ?? 0);
        $total_participants = $adults + $children;
        
        $participants_text = '';
        if ($adults > 0) $participants_text .= sprintf(_n('%d adult', '%d adults', $adults, 'mrhbazhni-booking'), $adults);
        if ($children > 0) $participants_text .= ($participants_text ? ' + ' : '') . sprintf(_n('%d child', '%d children', $children, 'mrhbazhni-booking'), $children);
        
        $guide_confirmation_url = '';
        if (
            !empty($reservation['assignment_id']) &&
            !empty($reservation['reservation_id']) &&
            !empty($reservation['guide_id']) &&
            class_exists('CityToursGuideAvailabilityConfirmation')
        ) {
            $guide_confirmation_url = CityToursGuideAvailabilityConfirmation::build_confirmation_url(
                $reservation['assignment_id'],
                $reservation['reservation_id'],
                $reservation['guide_id']
            );
        }

        return [
            'reservation_id' => $reservation_id,
            'woocommerce_order_id' => $reservation['woocommerce_order_id'] ?? '',
            'tour_name' => $reservation['tour_name'] ?? __('Medina Guided Walking Tour', 'mrhbazhni-booking'),
            'tour_date' => $this->format_date($reservation['reservation_date'] ?? date('Y-m-d')),
            'tour_time' => $reservation['start_time'] ?? '09:00',
            'participants' => $participants_text ?: $total_participants,
            'adults' => $adults,
            'children' => $children,
            'total_price' => number_format($reservation['total_price'] ?? 0, 2),
            'currency' => $reservation['currency'] ?? 'EUR',
            'client_name' => $client_name ?: __('Client', 'mrhbazhni-booking'),
            'client_email' => $client_email,
            'client_phone' => $client_phone,
            'meeting_point' => get_option('mrhba_meeting_point', __('Jemaa el-Fnaa Square main entrance', 'mrhbazhni-booking')),
            'payment_method' => $order ? $order->get_payment_method_title() : __('Bank transfer', 'mrhbazhni-booking'),
            'booking_status' => $reservation['status'] ?? '',
            'assignment_id' => $reservation['assignment_id'] ?? '',
            'guide_id' => $reservation['guide_id'] ?? '',
            'guide_assignment_status' => $reservation['guide_assignment_status'] ?? '',
            'guide_email' => $reservation['guide_email'] ?? null,
            'guide_name' => trim($reservation['guide_name'] ?? ''),
            'guide_phone' => $reservation['guide_phone'] ?? '',
            'guide_confirmation_url' => $guide_confirmation_url,
        ];
    }
    
    /**
     * Formater la date
     */
    private function format_date($date) {
        $timestamp = strtotime($date);
        return date_i18n(get_option('date_format'), $timestamp);
    }

    /**
     * Formater l'heure.
     */
    private function format_time($time) {
        $timestamp = strtotime($time);
        if (!$timestamp) {
            return $time;
        }

        return date_i18n('H:i', $timestamp);
    }
    
    /**
     * Récupérer l'email du guide
     */
    private function get_guide_email($guide_id) {
        $guide_id = intval($guide_id);
        if ($guide_id <= 0) return null;
        
        if (class_exists('CityToursExternalDB')) {
            $external_db = new CityToursExternalDB();
            $guide = $external_db->get_row("SELECT email FROM guides WHERE guide_id = {$guide_id}");
            return $guide['email'] ?? null;
        }
        return null;
    }
    
    /**
     * Envoyer email client
     */
    private function send_client_email($data) {
        $template_name = (($data['booking_type'] ?? '') === 'organized_trip') ? 'client-confirmation-organized' : 'client-confirmation';
        $template = $this->template_dir . $template_name . '.php';
        if (!file_exists($template)) {
            error_log("Template {$template_name}.php not found");
            return false;
        }
        
        $subject = sprintf(
            __('Your Mrhbazhni booking confirmation #%d', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['client_email'], $subject, $template_name, $data);
    }
    
    /**
     * Envoyer email admin
     */
    private function send_admin_email($data) {
        $subject = sprintf(
            __('Mrhbazhni booking #%d requires attention', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        $data['alert_message'] = __('A new booking has been placed and requires your attention.', 'mrhbazhni-booking');
        $data['alert_type'] = 'info';
        
        $admin_email = get_option('mrhba_admin_notification_email', get_option('admin_email'));

        $template_name = (($data['booking_type'] ?? '') === 'organized_trip') ? 'admin-alert-organized' : 'admin-alert';
        
        return $this->send_email($admin_email, $subject, $template_name, $data);
    }
    
    /**
     * Envoyer email guide
     */
    private function send_guide_email($data) {
        if (empty($data['guide_email'])) return false;
        
        $subject = sprintf(
            __('New Mrhbazhni tour assignment #%d', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['guide_email'], $subject, 'guide-new-assignment', $data);
    }
    
    /**
     * Envoyer email paiement
     */
    private function send_payment_email($data) {
        $subject = sprintf(
            __('Mrhbazhni payment confirmation #%d', 'mrhbazhni-booking'),
            $data['reservation_id']
        );

        $template_name = (($data['booking_type'] ?? '') === 'organized_trip') ? 'payment-confirmation-organized' : 'payment-confirmation';
        
        return $this->send_email($data['client_email'], $subject, $template_name, $data);
    }

    /**
     * Envoyer une notification admin quand un guide confirme sa disponibilitÃ©.
     */
    public function send_guide_confirmation_admin_email($reservation_id) {
        $reservation_id = intval($reservation_id);
        if ($reservation_id <= 0) {
            return false;
        }

        $data = $this->get_booking_data($reservation_id);
        if (!$data) {
            return false;
        }

        $subject = sprintf(
            __('Guide confirmed availability for reservation #%d', 'mrhbazhni-booking'),
            $reservation_id
        );

        $admin_email = get_option('mrhba_admin_notification_email', get_option('admin_email'));

        return $this->send_email($admin_email, $subject, 'guide-confirmation-admin', $data);
    }
    
    /**
     * Envoyer un email avec template
     */
    private function send_email($to, $subject, $template_name, $data) {
        if (!is_email($to)) {
            error_log("Invalid email: {$to}");
            return false;
        }
        
        // Charger le template de contenu
        $content_template = $this->template_dir . "{$template_name}.php";
        if (!file_exists($content_template)) {
            error_log("Template not found: {$content_template}");
            return false;
        }
        
        // Extraire les données
        extract($data, EXTR_SKIP);
        
        // Capturer le contenu
        ob_start();
        include $content_template;
        $content = ob_get_clean();
        
        // Charger le template de base
        $base_template = $this->template_dir . 'email-template-base.php';
        if (($data['booking_type'] ?? '') === 'organized_trip') {
            $organized_base_template = $this->template_dir . 'email-template-base-organized.php';
            if (file_exists($organized_base_template)) {
                $base_template = $organized_base_template;
            }
        }
        if (file_exists($base_template)) {
            ob_start();
            include $base_template;
            $html = ob_get_clean();
        } else {
            $html = $content;
        }
        
        // Headers
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: Mrhbazhni <contact@mrhbazhni.com>',
            'Reply-To: Mrhbazhni <contact@mrhbazhni.com>',
            'X-Mailer: Mrhbazhni Booking System'
        ];
        
        // Envoyer
        $sent = wp_mail($to, $subject, $html, $headers);
        
        if (!$sent) {
            error_log("❌ Email failed: {$template_name} to {$to}");
        }
        
        return $sent;
    }
    
    /**
     * Ajouter menu admin
     */
    public function add_admin_menu() {
        if (!apply_filters('mrhba_enable_email_logs_menu', false)) {
            return;
        }
        
        add_submenu_page(
            'city-tours-dashboard',
            __('Email Logs', 'mrhbazhni-booking'),
            __('📧 Email Logs', 'mrhbazhni-booking'),
            'manage_options',
            'mrhba-email-logs',
            [$this, 'render_email_logs_page']
        );
    }
    
    /**
     * Afficher les logs d'emails
     */
    public function render_email_logs_page() {
        global $wpdb;
        
        $logs = $wpdb->get_results("
            SELECT * FROM {$wpdb->prefix}mrhba_email_logs 
            ORDER BY sent_at DESC 
            LIMIT 50
        ");
        
        ?>
        <div class="wrap">
            <h1><?php _e('Email Logs - Mrhbazhni', 'mrhbazhni-booking'); ?></h1>
            
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php _e('ID', 'mrhbazhni-booking'); ?></th>
                        <th><?php _e('Recipient', 'mrhbazhni-booking'); ?></th>
                        <th><?php _e('Type', 'mrhbazhni-booking'); ?></th>
                        <th><?php _e('Status', 'mrhbazhni-booking'); ?></th>
                        <th><?php _e('Date', 'mrhbazhni-booking'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?php echo esc_html($log->id); ?></td>
                            <td><?php echo esc_html($log->recipient_email); ?></td>
                            <td><?php echo esc_html($log->email_type); ?></td>
                            <td>
                                <?php if ($log->status === 'sent'): ?>
                                    <span style="color:green;">✅ <?php _e('Sent', 'mrhbazhni-booking'); ?></span>
                                <?php else: ?>
                                    <span style="color:red;">❌ <?php _e('Failed', 'mrhbazhni-booking'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html($log->sent_at); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}

// Initialiser
MRHBA_Email_Sender::get_instance();
