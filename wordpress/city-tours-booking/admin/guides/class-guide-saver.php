<?php
if (!defined('ABSPATH')) exit;

class CityToursGuideSaver {
    private static $table_guides = 'guides';
    
    public static function save_guide($guide_data) {
        $qualification_data = self::prepare_qualifications($guide_data);
        if (is_wp_error($qualification_data)) {
            return $qualification_data;
        }
        $email = self::normalize_guide_email($guide_data['email'] ?? '');
        if (is_wp_error($email)) {
            return $email;
        }
        // Inclure le manager DB externe
        $db_manager_path = plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        
        if (!file_exists($db_manager_path)) {
            error_log('❌ Fichier DB Manager manquant');
            return false;
        }
        
        require_once $db_manager_path;
        
        if (!class_exists('CityToursExternalDB')) {
            error_log('❌ Classe DB Manager non trouvée');
            return false;
        }
        
        $insert_data = [
            'first_name' => sanitize_text_field($guide_data['first_name']),
            'last_name' => sanitize_text_field($guide_data['last_name']),
            'email' => $email,
            'phone' => sanitize_text_field($guide_data['phone']),
            'ville' => sanitize_text_field($guide_data['ville']),
            'languages' => json_encode($guide_data['languages']),
            'categories' => json_encode($guide_data['categories']),            
            'status' => 'active',
            'experience_years' => 1,
            'avg_rating' => 4.50,
            'completion_rate' => 0.95,
            'is_active' => 1,
            'max_daily_assignments' => 3
        ];
        $insert_data = array_merge($insert_data, $qualification_data);
        
        $guide_id = CityToursExternalDB::insert(self::$table_guides, $insert_data);
        
        if (!$guide_id) {
            error_log('❌ Échec insertion guide');
        }
		
		if ($guide_id) {
        do_action('ctb_guide_created', $guide_id);
		}
        
        return $guide_id;
    }
    
    public static function get_all_guides() {
    $db_manager_path = plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
    
    if (!file_exists($db_manager_path)) {
        error_log('❌ Fichier DB Manager manquant');
        return [];
    }
    
    require_once $db_manager_path;
    
    if (!class_exists('CityToursExternalDB')) {
        error_log('❌ Classe DB Manager non trouvée');
        return [];
    }
    
    $sql = "SELECT * FROM guides ORDER BY first_name, last_name";
    
    $guides = CityToursExternalDB::get_results($sql);
    
    return $guides;
	}
    
    public static function get_guide_by_id($guide_id) {
    $db_manager_path = plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
    
    if (!file_exists($db_manager_path)) {
        error_log('❌ Fichier DB Manager manquant');
        return null;
    }
    
    require_once $db_manager_path;
    
    if (!class_exists('CityToursExternalDB')) {
        error_log('❌ Classe DB Manager non trouvée');
        return null;
    }
    
    $sql = "SELECT * FROM guides WHERE guide_id = " . intval($guide_id);
    
    $guide = CityToursExternalDB::get_row($sql);
    
    return $guide;
	}
	
	public static function delete_guide($guide_id) {
    $db_manager_path = plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
    
    if (!file_exists($db_manager_path)) {
        error_log('❌ Fichier DB Manager manquant');
        return false;
    }
    
    require_once $db_manager_path;
    
    if (!class_exists('CityToursExternalDB')) {
        error_log('❌ Classe DB Manager non trouvée');
        return false;
    }
    
    $sql = "DELETE FROM guides WHERE guide_id = " . intval($guide_id);
    
    $result = CityToursExternalDB::query($sql);
    
    if (!$result) {
        error_log('❌ Échec suppression guide ID: ' . intval($guide_id));
    }
    
    return $result;
	}
	
	public static function update_guide($guide_data) {
    $qualification_data = self::prepare_qualifications($guide_data, intval($guide_data['guide_id'] ?? 0));
    if (is_wp_error($qualification_data)) {
        return $qualification_data;
    }
    $email = self::normalize_guide_email($guide_data['email'] ?? '');
    if (is_wp_error($email)) {
        return $email;
    }
    $db_manager_path = plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
    
    if (!file_exists($db_manager_path)) {
        error_log('❌ Fichier DB Manager manquant');
        return false;
    }
    
    require_once $db_manager_path;
    
    if (!class_exists('CityToursExternalDB')) {
        error_log('❌ Classe DB Manager non trouvée');
        return false;
    }
    
    $update_data = [
        'first_name' => sanitize_text_field($guide_data['first_name']),
        'last_name' => sanitize_text_field($guide_data['last_name']),
        'email' => $email,
        'phone' => sanitize_text_field($guide_data['phone']),
        'ville' => sanitize_text_field($guide_data['ville']),
        'languages' => json_encode($guide_data['languages']),
        'categories' => json_encode($guide_data['categories']),
        'updated_at' => current_time('mysql')
    ];
    $update_data = array_merge($update_data, $qualification_data);
    
    // Utiliser la méthode update de CityToursExternalDB
    $result = CityToursExternalDB::update(
        self::$table_guides, 
        $update_data, 
        ['guide_id' => intval($guide_data['guide_id'])]
    );
    
    if (!$result) {
        error_log('❌ Échec modification guide ID: ' . intval($guide_data['guide_id']));
    }
    
    return $result;
	}

    private static function normalize_guide_email($email) {
        if ($email !== null && !is_string($email)) {
            return new WP_Error('guide_email_invalid', "L'adresse email du guide est invalide.");
        }

        $email = trim((string) $email);
        if ($email !== '' && !is_email($email)) {
            return new WP_Error('guide_email_invalid', "L'adresse email du guide est invalide.");
        }

        return sanitize_email($email);
    }

    private static function prepare_qualifications($guide_data, $guide_id = 0) {
        $nonce = $_POST['ctb_guide_nonce'] ?? ($_POST['nonce'] ?? '');
        if (!current_user_can('manage_options') || !is_string($nonce)
            || !wp_verify_nonce(wp_unslash($nonce), 'ctb_guide_nonce')) {
            return new WP_Error('guide_security', 'You do not have permission to save guide data, or the security token has expired.');
        }
        if (!is_array($guide_data)) {
            return new WP_Error('guide_input', 'Invalid guide data.');
        }
        if (($guide_data['qualifications_present'] ?? '') !== '1') {
            return [];
        }
        $existing = null;
        if ($guide_id > 0) {
            $guide = self::get_guide_by_id($guide_id);
            if (!$guide) {
                return new WP_Error('guide_missing', 'Unable to load the existing guide. No qualifications were changed.');
            }
            $existing = $guide['qualifications'] ?? null;
        }
        require_once __DIR__ . '/class-guide-qualification-sanitizer.php';
        $normalized = CityToursGuideQualificationSanitizer::normalize_submission($guide_data['qualifications'] ?? [], $existing);
        if (!$normalized['success']) {
            return new WP_Error('guide_qualifications', implode(' ', $normalized['errors']));
        }
        return ['qualifications' => $normalized['json']];
    }
}
