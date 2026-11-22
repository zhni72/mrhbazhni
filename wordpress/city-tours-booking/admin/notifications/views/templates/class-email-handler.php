<?php
/**
 * Email handler class for Mrhbazhni notifications
 * 
 * @package MRHBAZHNI_BOOKING
 */

class MRHBA_Email_Handler {
    
    /**
     * Send email using template
     * 
     * @param string $to       Recipient email
     * @param string $subject  Email subject
     * @param string $template Template name (client-confirmation, guide-new-assignment, etc.)
     * @param array  $data     Template data
     * @return bool
     */
    public static function send($to, $subject, $template, $data = []) {
        if (!is_email($to)) {
            error_log("Invalid email address: {$to}");
            return false;
        }
        
        // Load base template
        $base_template = WP_PLUGIN_DIR . '/city-tours-booking/admin/notifications/views/templates/email-template-base.php';
        $content_template = WP_PLUGIN_DIR . '/city-tours-booking/admin/notifications/views/templates/' . $template . '.php';
        
        if (!file_exists($content_template)) {
            error_log("Template not found: {$content_template}");
            return false;
        }
        
        // Extract data for template
        extract($data, EXTR_SKIP);
        
        // Capture content
        ob_start();
        include $content_template;
        $content = ob_get_clean();
        
        // Capture full email
        ob_start();
        include $base_template;
        $html = ob_get_clean();
        
        // Headers
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . get_bloginfo('name') . ' <' . get_option('admin_email') . '>'
        ];
        
        // Send email
        return wp_mail($to, $subject, $html, $headers);
    }
    
    /**
     * Send client confirmation
     */
    public static function send_client_confirmation($reservation_id, $data) {
        $subject = __('Your Mrhbazhni booking confirmation', 'mrhbazhni-booking');
        return self::send($data['client_email'], $subject, 'client-confirmation', $data);
    }
    
    /**
     * Send guide assignment
     */
    public static function send_guide_assignment($guide_email, $data) {
        $subject = __('New Mrhbazhni tour assignment', 'mrhbazhni-booking');
        return self::send($guide_email, $subject, 'guide-new-assignment', $data);
    }
    
    /**
     * Send admin alert
     */
    public static function send_admin_alert($data) {
        $admin_email = get_option('admin_email');
        $subject = __('Mrhbazhni booking requires attention', 'mrhbazhni-booking');
        return self::send($admin_email, $subject, 'admin-alert', $data);
    }
    
    /**
     * Send payment confirmation
     */
    public static function send_payment_confirmation($reservation_id, $data) {
        $subject = __('Mrhbazhni payment confirmation', 'mrhbazhni-booking');
        return self::send($data['client_email'], $subject, 'payment-confirmation', $data);
    }
}
