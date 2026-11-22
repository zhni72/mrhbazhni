<?php
/**
 * Notification Events Configuration - Mrhbazhni
 * 
 * @package MRHBAZHNI_BOOKING
 * @version 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// Fonction helper pour obtenir le sujet selon la langue
function mrhba_get_email_subject($subjects, $reservation_id = null) {
    $locale = get_locale();
    $language = substr($locale, 0, 2);
    
    $subject = isset($subjects[$language]) ? $subjects[$language] : $subjects['en'];
    
    if ($reservation_id) {
        $subject = str_replace('{reservation_id}', $reservation_id, $subject);
    }
    
    return $subject;
}

return array(
    'guide_assigned' => array(
        'template' => 'guide-new-assignment',
        'recipients' => array('guide', 'admin'),
        'get_subject' => function($reservation_id = null) {
            $subjects = array(
                'en' => 'New Mrhbazhni tour assignment #' . $reservation_id,
                'fr' => 'Nouvelle affectation de guide Mrhbazhni #' . $reservation_id,
                'ar' => 'New Mrhbazhni tour assignment #' . $reservation_id
            );
            return mrhba_get_email_subject($subjects, $reservation_id);
        },
        'description' => __('When a guide is assigned to a tour', 'mrhbazhni-booking'),
        'priority' => 'high',
        'enabled' => true,
        'delay' => 0 // secondes
    ),
    
    'reservation_confirmed' => array(
        'template' => 'client-confirmation',
        'recipients' => array('client', 'admin'),
        'get_subject' => function($reservation_id = null) {
            $subjects = array(
                'en' => 'Your Mrhbazhni booking confirmation #' . $reservation_id,
                'fr' => 'Votre confirmation de réservation Mrhbazhni #' . $reservation_id,
                'ar' => 'Your Mrhbazhni booking confirmation #' . $reservation_id
            );
            return mrhba_get_email_subject($subjects, $reservation_id);
        },
        'description' => __('When a reservation is confirmed', 'mrhbazhni-booking'),
        'priority' => 'normal',
        'enabled' => true,
        'delay' => 0
    ),
    
    'payment_received' => array(
        'template' => 'payment-confirmation',
        'recipients' => array('client', 'admin'),
        'get_subject' => function($reservation_id = null) {
            $subjects = array(
                'en' => 'Mrhbazhni payment confirmation #' . $reservation_id,
                'fr' => 'Confirmation de paiement Mrhbazhni #' . $reservation_id,
                'ar' => 'Mrhbazhni payment confirmation #' . $reservation_id
            );
            return mrhba_get_email_subject($subjects, $reservation_id);
        },
        'description' => __('When payment verification is completed', 'mrhbazhni-booking'),
        'priority' => 'normal',
        'enabled' => true,
        'delay' => 0
    ),
    
    'admin_alert' => array(
        'template' => 'admin-alert',
        'recipients' => array('admin'),
        'get_subject' => function($reservation_id = null) {
            $subjects = array(
                'en' => 'Mrhbazhni booking #' . $reservation_id . ' requires attention',
                'fr' => 'La réservation Mrhbazhni #' . $reservation_id . ' nécessite attention',
                'ar' => 'Mrhbazhni booking #' . $reservation_id . ' requires attention'
            );
            return mrhba_get_email_subject($subjects, $reservation_id);
        },
        'description' => __('Critical alerts requiring admin attention', 'mrhbazhni-booking'),
        'priority' => 'urgent',
        'enabled' => true,
        'delay' => 0
    )
);
