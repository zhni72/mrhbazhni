<?php
/**
 * MRHBA ZHNI Notifications - Main Interface
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Notifications {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Initialiser les composants
        add_action('init', [$this, 'init'], 20);
    }
    
    public function init() {
        // Les classes sont chargées via mrhba-init.php
    }
    
    /**
     * Envoyer notification client
     */
    public static function send_client_notification($reservation_id, $data) {
        if (class_exists('MRHBA_Email_Sender')) {
            return MRHBA_Email_Sender::get_instance()->send_client_email($data);
        }
        return false;
    }
    
    /**
     * Envoyer notification admin
     */
    public static function send_admin_notification($reservation_id, $data) {
        if (class_exists('MRHBA_Email_Sender')) {
            return MRHBA_Email_Sender::get_instance()->send_admin_email($data);
        }
        return false;
    }
    
    /**
     * Envoyer notification guide
     */
    public static function send_guide_notification($reservation_id, $data) {
        if (class_exists('MRHBA_Email_Sender')) {
            return MRHBA_Email_Sender::get_instance()->send_guide_email($data);
        }
        return false;
    }
}

// Initialiser
MRHBA_Notifications::get_instance();
