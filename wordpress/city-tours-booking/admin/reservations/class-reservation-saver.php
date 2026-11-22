<?php
if (!defined('ABSPATH')) exit;

class CityToursReservationSaver {
    
    public static function update_reservation_status($data) {
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        
        $result = CityToursExternalDB::update(
            'reservations',
            [
                'status' => $data['status'],
                'updated_at' => current_time('mysql')
            ],
            ['reservation_id' => $data['reservation_id']]
        );
        
        if (!$result) {
            error_log('❌ Échec mise à jour réservation ID: ' . intval($data['reservation_id']));
        }
		
		 if ($result && isset($data['status']) && $data['status'] === 'confirmed') {
            do_action('ctb_reservation_confirmed', $data['reservation_id']);
        }
				
        return $result;
    }
    
    public static function get_all_reservations($filters = [], $limit = 25, $offset = 0) {
        global $wpdb;
        
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        
        $sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time,
                       ga.assignment_id, ga.guide_id, ga.status as guide_assignment_status,
                       g.first_name as guide_first_name, g.last_name as guide_last_name
                FROM reservations r 
                LEFT JOIN tours t ON r.tour_id = t.tour_id 
                LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
                LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                LEFT JOIN guides g ON ga.guide_id = g.guide_id
                WHERE r.customer_name != 'À compléter au checkout'";
        
        $sql .= " AND r.customer_name NOT LIKE '%checkout%' AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')";

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $status = sanitize_text_field($filters['status']);
            $allowed_statuses = ['pending', 'confirmed', 'completed', 'cancelled', 'failed', 'refunded'];
            
            if (in_array($status, $allowed_statuses, true)) {
                $status = esc_sql($status);
                $sql .= " AND r.status = '{$status}'";
            }
        }
        
        if (!empty($filters['date'])) {
            $date = sanitize_text_field($filters['date']);
            $date_obj = DateTime::createFromFormat('Y-m-d', $date);
            
            if ($date_obj && $date_obj->format('Y-m-d') === $date) {
                $date = esc_sql($date);
                $sql .= " AND r.reservation_date = '{$date}'";
            }
        }
        
        if (!empty($filters['search'])) {
            $raw_search = is_array($filters['search']) ? implode(',', $filters['search']) : (string) $filters['search'];
            $search_terms = preg_split('/\s*,\s*/', $raw_search, -1, PREG_SPLIT_NO_EMPTY);
            
            if (!empty($search_terms)) {
                $search_clauses = [];
                
                foreach ($search_terms as $term) {
                    $search = sanitize_text_field(trim($term));
                    
                    if ($search === '') {
                        continue;
                    }
                    
                    $escaped_term = esc_sql($wpdb->esc_like($search));
                    $search_like = '%' . $escaped_term . '%';
                    $search_clauses[] = "(r.customer_name LIKE '{$search_like}' OR r.customer_email LIKE '{$search_like}')";
                }
                
                if (!empty($search_clauses)) {
                    $sql .= " AND (" . implode(' AND ', $search_clauses) . ")";
                }
            }
        }
        
        $limit = intval($limit);
        $offset = max(0, intval($offset));
        $pagination = $limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : "";

        $sql .= " ORDER BY r.created_at DESC{$pagination}";
        
        $reservations = CityToursExternalDB::get_results($sql);
        return is_array($reservations) ? $reservations : [];
    }

    public static function get_all_reservations_count($filters = []) {
        global $wpdb;

        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';

        $sql = "SELECT COUNT(*) as count
                FROM reservations r
                WHERE r.customer_name != 'Ã€ complÃ©ter au checkout'";

        $sql .= " AND r.customer_name NOT LIKE '%checkout%' AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')";

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $status = sanitize_text_field($filters['status']);
            $allowed_statuses = ['pending', 'confirmed', 'completed', 'cancelled', 'failed', 'refunded'];

            if (in_array($status, $allowed_statuses, true)) {
                $status = esc_sql($status);
                $sql .= " AND r.status = '{$status}'";
            }
        }

        if (!empty($filters['date'])) {
            $date = sanitize_text_field($filters['date']);
            $date_obj = DateTime::createFromFormat('Y-m-d', $date);

            if ($date_obj && $date_obj->format('Y-m-d') === $date) {
                $date = esc_sql($date);
                $sql .= " AND r.reservation_date = '{$date}'";
            }
        }

        if (!empty($filters['search'])) {
            $raw_search = is_array($filters['search']) ? implode(',', $filters['search']) : (string) $filters['search'];
            $search_terms = preg_split('/\s*,\s*/', $raw_search, -1, PREG_SPLIT_NO_EMPTY);

            if (!empty($search_terms)) {
                $search_clauses = [];

                foreach ($search_terms as $term) {
                    $search = sanitize_text_field(trim($term));

                    if ($search === '') {
                        continue;
                    }

                    $escaped_term = esc_sql($wpdb->esc_like($search));
                    $search_like = '%' . $escaped_term . '%';
                    $search_clauses[] = "(r.customer_name LIKE '{$search_like}' OR r.customer_email LIKE '{$search_like}')";
                }

                if (!empty($search_clauses)) {
                    $sql .= " AND (" . implode(' AND ', $search_clauses) . ")";
                }
            }
        }

        $rows = CityToursExternalDB::get_results($sql);
        return intval($rows[0]['count'] ?? 0);
    }
    
		public static function get_reservation_by_id($reservation_id) {
		$sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time, ts.week_days
				FROM reservations r 
				LEFT JOIN tours t ON r.tour_id = t.tour_id 
				LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id 
				WHERE r.reservation_id = " . intval($reservation_id);
		
		require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
		$reservation = CityToursExternalDB::get_row($sql);
		
		if ($reservation && function_exists('ctb_get_seasonal_pricing')) {
			$adult_price = floatval($reservation['base_price_adult'] ?? 0);
			$child_price = floatval($reservation['base_price_child'] ?? 0);
			
			if ($adult_price <= 0 || $child_price <= 0) {
				$pricing = ctb_get_seasonal_pricing(
					intval($reservation['tour_id'] ?? 0),
					$reservation['reservation_date'] ?? null
				);
				
				if ($pricing) {
					if ($adult_price <= 0 && isset($pricing->adult_price)) {
						$reservation['base_price_adult'] = $pricing->adult_price;
					}
					
					if ($child_price <= 0 && isset($pricing->child_price)) {
						$reservation['base_price_child'] = $pricing->child_price;
					}
				}
			}
		}
		
		// Corriger l'affichage des créneaux
			if ($reservation && !empty($reservation['start_time']) && !empty($reservation['end_time'])) {
			$start = date('H:i', strtotime($reservation['start_time']));
			$end = date('H:i', strtotime($reservation['end_time']));
			$reservation['time_display'] = $start . ' - ' . $end;
		} else {
			$reservation['time_display'] = 'Non spécifié';
		}
		
		return $reservation;
	}
    
    public static function get_reservation_stats() {
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        
        $stats = ['total' => 0, 'pending' => 0, 'confirmed' => 0, 'cancelled' => 0, 'completed' => 0];
        
        $total = CityToursExternalDB::get_results(
            "SELECT COUNT(*) as count FROM reservations WHERE customer_name != 'À compléter au checkout'"
        );
        $stats['total'] = $total[0]['count'] ?? 0;
        
        $by_status = CityToursExternalDB::get_results(
            "SELECT status, COUNT(*) as count FROM reservations WHERE customer_name != 'À compléter au checkout' GROUP BY status"
        );
        
        if (is_array($by_status)) {
            foreach ($by_status as $status) {
                $stats[$status['status']] = $status['count'];
            }
        }
        
        return $stats;
    }
    
    public static function get_all_guides_for_assign() {
        $sql = "SELECT guide_id, first_name, last_name, ville FROM guides WHERE status = 'active'";
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        $guides = CityToursExternalDB::get_results($sql);
        return is_array($guides) ? $guides : [];
    }
    
    public static function get_assignment_by_reservation($reservation_id) {
        $sql = "SELECT ga.*, g.first_name, g.last_name, g.email as email, g.phone as phone, g.ville as ville 
                FROM guide_assignments ga 
                LEFT JOIN guides g ON ga.guide_id = g.guide_id 
                WHERE ga.reservation_id = " . intval($reservation_id);
        
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        return CityToursExternalDB::get_row($sql);
    }

    public static function get_assignment_by_id($assignment_id) {
        $sql = "SELECT ga.*, g.first_name, g.last_name, g.email as email, g.phone as phone, g.ville as ville
                FROM guide_assignments ga
                LEFT JOIN guides g ON ga.guide_id = g.guide_id
                WHERE ga.assignment_id = " . intval($assignment_id);

        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        return CityToursExternalDB::get_row($sql);
    }

    public static function confirm_guide_assignment($assignment_id, $reservation_id, $guide_id) {
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';

        $assignment_id = intval($assignment_id);
        $reservation_id = intval($reservation_id);
        $guide_id = intval($guide_id);

        if ($assignment_id <= 0 || $reservation_id <= 0 || $guide_id <= 0) {
            return ['success' => false, 'reason' => 'invalid_input'];
        }

        $assignment = self::get_assignment_by_id($assignment_id);
        if (!$assignment) {
            return ['success' => false, 'reason' => 'assignment_not_found'];
        }

        if (
            intval($assignment['reservation_id'] ?? 0) !== $reservation_id ||
            intval($assignment['guide_id'] ?? 0) !== $guide_id
        ) {
            return ['success' => false, 'reason' => 'assignment_mismatch'];
        }

        $current_status = strtolower(trim((string)($assignment['status'] ?? '')));
        if (in_array($current_status, ['cancelled', 'canceled', 'deleted'], true)) {
            return ['success' => false, 'reason' => 'assignment_not_confirmable'];
        }

        if ($current_status === 'confirmed') {
            return ['success' => true, 'already_confirmed' => true, 'assignment' => $assignment];
        }

        $updated = CityToursExternalDB::update(
            'guide_assignments',
            ['status' => 'confirmed'],
            ['assignment_id' => $assignment_id]
        );

        if (!$updated) {
            return ['success' => false, 'reason' => 'update_failed'];
        }

        $assignment['status'] = 'confirmed';

        return ['success' => true, 'already_confirmed' => false, 'assignment' => $assignment];
    }
    
    public static function assign_guide_to_reservation($data) {
		require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';

		$reservation_id = isset($data['reservation_id']) ? intval($data['reservation_id']) : 0;
		$guide_id = isset($data['guide_id']) ? intval($data['guide_id']) : 0;
		
		if ($reservation_id <= 0 || $guide_id <= 0) {
			return false;
		}
		
		$reservation = self::get_reservation_by_id($reservation_id);
		if (!$reservation) return false;

		$assignment_data = [
			'guide_id' => $guide_id,
			'tour_id' => $reservation['tour_id'],
			'time_slot_id' => $reservation['slot_id'] ?? null,
			'assignment_date' => $reservation['reservation_date'],
			'status' => 'assigned'
		];
		
		$existing = self::get_assignment_by_reservation($reservation_id);
		
		if ($existing) {
			$result = CityToursExternalDB::update(
				'guide_assignments',
				$assignment_data,
				['reservation_id' => $reservation_id]
			);
		} else {
			$insert_data = $assignment_data + [
				'reservation_id' => $reservation_id,
				'created_at' => current_time('mysql')
			];
			$result = CityToursExternalDB::insert('guide_assignments', $insert_data);
		}
		
		// ✅ CE CODE S'EXÉCUTE MAINTENANT
		if ($result) {
			$guide_id = isset($data['guide_id']) ? intval($data['guide_id']) : 0;
			$reservation_id = isset($data['reservation_id']) ? intval($data['reservation_id']) : 0;
			
			do_action('ctb_guide_assigned', $guide_id, $reservation_id);
		}
		
		return $result;
	}
    
    public static function get_all_tours() {
        $sql = "SELECT tour_id, name FROM tours WHERE status = 'active'";
        require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        $tours = CityToursExternalDB::get_results($sql);
        return is_array($tours) ? $tours : [];
    }
	
	// AJOUTER CES MÉTHODES À LA FIN DE class-reservation-saver.php

	/**
	 * Récupérer les assignations du jour
	 */
	public static function get_todays_assignments() {
		$sql = "SELECT ga.*, g.first_name, g.last_name, g.email, g.phone,
					   r.customer_name, r.customer_email, t.name as tour_name,
					   ts.start_time, ts.end_time
				FROM guide_assignments ga 
				LEFT JOIN guides g ON ga.guide_id = g.guide_id 
				LEFT JOIN reservations r ON ga.reservation_id = r.reservation_id 
				LEFT JOIN tours t ON ga.tour_id = t.tour_id 
				LEFT JOIN time_slots ts ON ga.time_slot_id = ts.slot_id 
				WHERE DATE(ga.assignment_date) = CURDATE() 
				AND ga.status = 'assigned' 
				ORDER BY ts.start_time ASC";
		
		require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
		$assignments = CityToursExternalDB::get_results($sql);
		return is_array($assignments) ? $assignments : [];
	}

	/**
	 * Récupérer les réservations non assignées du jour
	 */
	public static function get_unassigned_reservations_today() {
		$sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time
				FROM reservations r 
				LEFT JOIN tours t ON r.tour_id = t.tour_id 
				LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id 
				LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id 
				WHERE DATE(r.reservation_date) = CURDATE() 
				AND r.customer_name != 'À compléter au checkout'
				AND ga.assignment_id IS NULL
				AND r.status IN ('confirmed', 'pending')
				ORDER BY ts.start_time ASC";
		
		require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
		$reservations = CityToursExternalDB::get_results($sql);
		return is_array($reservations) ? $reservations : [];
	}

	/**
	 * Retirer une assignation
	 */
	public static function remove_assignment($assignment_id) {
		$sql = "DELETE FROM guide_assignments WHERE assignment_id = " . intval($assignment_id);
		
		require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
		return CityToursExternalDB::get_connection()->query($sql);
	}
}
