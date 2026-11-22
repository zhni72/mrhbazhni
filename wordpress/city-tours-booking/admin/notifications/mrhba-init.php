<?php
/**
 * MRHBA ZHNI Notifications - Initialisation
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

// Définir les constantes
define('MRHBA_NOTIFICATIONS_DIR', plugin_dir_path(__FILE__));
define('MRHBA_NOTIFICATIONS_URL', plugin_dir_url(__FILE__));
define('MRHBA_CONFIG_DIR', MRHBA_NOTIFICATIONS_DIR . 'config/');
define('MRHBA_TEMPLATES_DIR', MRHBA_NOTIFICATIONS_DIR . 'views/templates/');

// Charger les classes dans l'ordre
require_once MRHBA_NOTIFICATIONS_DIR . 'class-email-sender.php';
require_once MRHBA_NOTIFICATIONS_DIR . 'class-customer-tour-reminder.php';
require_once MRHBA_NOTIFICATIONS_DIR . 'class-notifications-core.php';
require_once MRHBA_NOTIFICATIONS_DIR . 'class-notifications-manager.php';
require_once MRHBA_NOTIFICATIONS_DIR . 'class-mrhba-notifications.php';

// Créer la table des logs
register_activation_hook(__FILE__, 'mrhba_create_logs_table');

function mrhba_create_logs_table() {
    global $wpdb;
    
    $table = $wpdb->prefix . 'mrhba_email_logs';
    $charset = $wpdb->get_charset_collate();
    
    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id int(11) NOT NULL AUTO_INCREMENT,
        reservation_id int(11) DEFAULT NULL,
        recipient_email varchar(255) NOT NULL,
        email_type varchar(50) NOT NULL,
        status varchar(20) DEFAULT 'pending',
        error_message text,
        sent_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY recipient_email (recipient_email),
        KEY sent_at (sent_at)
    ) {$charset};";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

// Désactiver les emails WooCommerce par défaut
add_filter('woocommerce_email_enabled_new_order', '__return_false', 999);
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_false', 999);
add_filter('woocommerce_email_enabled_customer_completed_order', '__return_false', 999);

