<?php
if (!defined('ABSPATH')) exit;

class CityToursReservationsController {
    
    public function __construct() {
        require_once plugin_dir_path(__FILE__) . 'class-reservation-saver.php';
    }
    
    public function display_reservations_page() {
        if (isset($_POST['update_reservation_status'])) {
            $reservation_id = intval($_POST['reservation_id']);
            $new_status = sanitize_text_field($_POST['new_status']);
            
            $result = CityToursReservationSaver::update_reservation_status([
                'reservation_id' => $reservation_id,
                'status' => $new_status
            ]);
            
            if ($result) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Status updated successfully!', 'mrhbazhni-booking') . '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Error updating status', 'mrhbazhni-booking') . '</p></div>';
            }
        }
        
        include plugin_dir_path(__FILE__) . 'views/reservations-list.php';
    }
    
    public function display_reservation_details_page() {
        $reservation_id = isset($_GET['reservation_id']) ? absint($_GET['reservation_id']) : 0;
        
        if ($reservation_id <= 0) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('No reservation selected.', 'mrhbazhni-booking') . '</p></div>';
            return;
        }

        if (isset($_POST['assign_guide']) && isset($_POST['assign_guide_nonce']) && wp_verify_nonce($_POST['assign_guide_nonce'], 'assign_guide_action')) {
            $result = CityToursReservationSaver::assign_guide_to_reservation([
                'reservation_id' => $reservation_id,
                'guide_id' => isset($_POST['guide_id']) ? intval($_POST['guide_id']) : 0
            ]);

            if ($result) {
                echo '<div class="notice notice-success"><p>' . esc_html__('Guide assigned successfully!', 'mrhbazhni-booking') . '</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>' . esc_html__('Error assigning guide', 'mrhbazhni-booking') . '</p></div>';
            }
        }
        
        $reservation = CityToursReservationSaver::get_reservation_by_id($reservation_id);
        
        if (!$reservation) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Reservation not found.', 'mrhbazhni-booking') . '</p></div>';
            return;
        }
        
        $assignment = CityToursReservationSaver::get_assignment_by_reservation($reservation_id);
        $guides = CityToursReservationSaver::get_all_guides_for_assign();
        
        include plugin_dir_path(__FILE__) . 'views/reservation-details.php';
    }
	
	public function display_guide_assignment_page() {
        if (isset($_POST['assign_guide']) && isset($_POST['assign_guide_nonce']) && wp_verify_nonce($_POST['assign_guide_nonce'], 'assign_guide_action')) {
            $result = CityToursReservationSaver::assign_guide_to_reservation([
                'reservation_id' => intval($_POST['reservation_id']),
                'guide_id' => intval($_POST['guide_id'])
            ]);

            if ($result) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Guide assigned successfully!', 'mrhbazhni-booking') . '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Error assigning guide', 'mrhbazhni-booking') . '</p></div>';
            }
        }

        if (isset($_POST['reassign_guide']) && isset($_POST['reassign_guide_nonce']) && wp_verify_nonce($_POST['reassign_guide_nonce'], 'reassign_guide_action')) {
            $result = CityToursReservationSaver::assign_guide_to_reservation([
                'reservation_id' => intval($_POST['reservation_id']),
                'guide_id' => intval($_POST['new_guide_id'])
            ]);

            if ($result) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Guide reassigned successfully!', 'mrhbazhni-booking') . '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Error reassigning guide', 'mrhbazhni-booking') . '</p></div>';
            }
        }

        if (isset($_POST['remove_assignment']) && isset($_POST['remove_assignment_nonce']) && wp_verify_nonce($_POST['remove_assignment_nonce'], 'remove_assignment_action')) {
            $result = CityToursReservationSaver::remove_assignment(intval($_POST['assignment_id']));

            if ($result) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Assignment removed successfully!', 'mrhbazhni-booking') . '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Error removing assignment', 'mrhbazhni-booking') . '</p></div>';
            }
        }

        include plugin_dir_path(__FILE__) . 'views/guide-assignment.php';
	}
}
