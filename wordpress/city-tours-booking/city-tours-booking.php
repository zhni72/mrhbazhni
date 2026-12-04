<?php
/**
 * Plugin Name: City Tours Booking
 * Description: Système de réservation de visites guidées avec checkout direct WooCommerce
 * Version: 1.4.0
 * Author: Votre Nom
 */

defined('ABSPATH') or die('Accès interdit');

// Initialiser seulement si la classe n'existe pas
if (!function_exists('ctb_fallback_ajax_handler')) {
    add_action('wp_ajax_ctb_handle_guide', 'ctb_fallback_ajax_handler');
    add_action('wp_ajax_nopriv_ctb_handle_guide', 'ctb_fallback_ajax_handler');
    
    function ctb_fallback_ajax_handler() {
    error_log('🔄 Fallback AJAX appelé - Vérification action...');
    
    // Vérifier si c'est une action de guide
    $is_guide_action = (isset($_POST['action']) && $_POST['action'] === 'ctb_handle_guide') ||
                      (isset($_POST['guide_action']) && $_POST['guide_action'] === 'add_guide');
    
    if ($is_guide_action) {
        error_log('🎯 Action guide détectée - Redirection vers contrôleur...');
        
        $controller_path = plugin_dir_path(__FILE__) . 'admin/guides/class-guides-controller.php';
        
        if (file_exists($controller_path)) {
            require_once $controller_path;
            
            if (class_exists('CityToursGuidesController')) {
                error_log('✅ Contrôleur trouvé - Instanciation...');
                $controller = new CityToursGuidesController();
                $controller->handle_guide_ajax();
                return; // Arrêter ici
            } else {
                error_log('❌ Classe contrôleur non trouvée');
            }
        } else {
            error_log('❌ Fichier contrôleur non trouvé: ' . $controller_path);
        }
    }
    
    // Fallback normal si pas une action guide ou si erreur
    error_log('📦 Fallback normal - Données reçues');
    
    if (isset($_POST['guide_data']) || isset($_GET['guide_data'])) {
        $guide_data = isset($_POST['guide_data']) ? $_POST['guide_data'] : $_GET['guide_data'];
        $guide_data = json_decode(stripslashes($guide_data), true);
        
        error_log('📦 Données guide reçues: ' . print_r($guide_data, true));
        
        wp_send_json_success(['message' => '✅ Données reçues (erreur sauvegarde): ' . $guide_data['first_name'] . ' ' . $guide_data['last_name']]);
    } else {
        wp_send_json_success(['message' => '✅ AJAX Fallback fonctionne !']);
    }
    
    wp_die();
	}
}

define('CTB_PLUGIN_URL', plugin_dir_url(__FILE__));
define('CTB_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('CTB_BOOKING_ENGINE_PATH', ABSPATH . 'city-tours-booking/');
require_once plugin_dir_path(__FILE__) . 'admin/class-admin-manager.php';
require_once CTB_PLUGIN_PATH . 'admin/includes/class-external-db.php';
require_once CTB_PLUGIN_PATH . 'includes/class-city-booking-transaction.php';
require_once CTB_PLUGIN_PATH . 'admin/includes/seasonal-pricing/seasonal-functions.php';
require_once CTB_PLUGIN_PATH . 'admin/includes/seasonal-pricing/seasonal-core.php';
require_once CTB_PLUGIN_PATH . 'admin/includes/seasonal-pricing/seasonal-ajax.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-reservation-status-sync.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-booking-cart-meta.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-booking-cart-cleanup.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-booking-order-item-meta.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-checkout-express.php';
require_once CTB_PLUGIN_PATH . 'admin/wc-integration/class-wc-account-reservations.php';
new CityToursAdminManager();

add_filter('woocommerce_email_from_name', function($from_name) {
    return 'Mrhbazhni';
}, 20);

add_filter('woocommerce_email_from_address', function($from_address) {
    return 'contact@mrhbazhni.com';
}, 20);

add_filter('woocommerce_email_headers', function($headers, $email_id = '', $object = null, $email = null) {
    $reply_to = 'Reply-To: Mrhbazhni <contact@mrhbazhni.com>';
    
    if (is_array($headers)) {
        $headers = array_filter($headers, function($header) {
            return stripos($header, 'Reply-To:') !== 0;
        });
        $headers[] = $reply_to;
        return $headers;
    }
    
    $headers = preg_replace('/^Reply-To:.*\r?\n?/mi', '', (string) $headers);
    return rtrim($headers, "\r\n") . "\r\n" . $reply_to . "\r\n";
}, 20, 4);

// ==============================================
// NOUVEAU : Enregistrement du type de produit "tour"
// ==============================================

// Attendre que WooCommerce soit complètement chargé
add_action('woocommerce_loaded', function() {
    // Vérifier que le fichier existe
    $tour_product_class = CTB_PLUGIN_PATH . 'includes/class-wc-product-tour.php';
    if (file_exists($tour_product_class)) {
        require_once $tour_product_class;
    }
    
    // Ajouter le type "tour" dans le sélecteur WooCommerce
    add_filter('product_type_selector', function($types) {
        $types['tour'] = __('Tour (City Booking)', 'woocommerce');
        return $types;
    });
    
    // Associer la classe au type de produit
    add_filter('woocommerce_product_class', function($classname, $product_type) {
        if ($product_type === 'tour') {
            $classname = 'WC_Product_Tour';
        }
        return $classname;
    }, 10, 2);
}, 20); // Priorité 20 pour s'assurer que WooCommerce est prêt

class CityToursBooking {
    
    private $tour_products = array(
        1 => 'Découverte Culturelle de la Médina',
        2 => 'Tour du Louvre Exclusive', 
        3 => 'Balade Montmartre'
    );
	
	  
    public function __construct() {
        add_action('init', array($this, 'init'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));
        add_shortcode('booking_widget', array($this, 'booking_widget_shortcode'));
        add_action('woocommerce_product_options_general_product_data', array($this, 'render_product_tour_id_field'));
        add_action('woocommerce_admin_process_product_object', array($this, 'save_product_tour_id_field'));
		
		// Shortcodes [mrhba_account] et [mrhba_my_reservations]
		add_shortcode('mrhba_account', array($this, 'account_shortcode'));
        add_shortcode('mrhba_my_reservations', array($this, 'my_reservations_shortcode'));
        
        // WooCommerce Integration
        add_action('woocommerce_loaded', array($this, 'init_woocommerce'));
        
        // AJAX pour checkout direct
        add_action('wp_ajax_ctb_direct_checkout', array($this, 'direct_checkout'));
        add_action('wp_ajax_nopriv_ctb_direct_checkout', array($this, 'direct_checkout'));
        
                
        // ⭐ NOUVEAU : API WordPress REST
        add_action('rest_api_init', array($this, 'register_api_routes'));
        
        // Cron cleanup
        add_action('citytours_cleanup_locks', array($this, 'execute_lock_cleanup'));		
		
    }
	
	 // ==============================================
    // SHORTCODES
    // ==============================================
    
    /**
     * Shortcode Mon Compte (login)
     */
    public function account_shortcode($atts) {
        if (is_user_logged_in()) {
            wp_redirect(home_url('/my-reservations/'));
            exit;
        }
        
        ob_start();
        include CTB_PLUGIN_PATH . 'templates/account/login.php';
        return ob_get_clean();
    }
    
			/**
		 * Shortcode Mes Réservations
		 */
		public function my_reservations_shortcode($atts) {
			if (!is_user_logged_in()) {
				return '<div class="woocommerce-info" style="background:#EDF2F4;border-left:4px solid #EF233C;padding:20px;margin:20px 0;text-align:center;">
							Please <a href="' . home_url('/my-account/') . '" style="color:#EF233C;text-decoration:none;font-weight:bold;">login</a> to view your reservations.
						</div>';
			}
			
			// Vérifier que la classe existe
			if (!class_exists('CityToursExternalDB')) {
				$db_path = CTB_PLUGIN_PATH . 'admin/includes/class-external-db.php';
				if (file_exists($db_path)) {
					require_once $db_path;
				} else {
					return '<div class="error">Database connection error. Please contact administrator.</div>';
				}
			}
			
			$user_email = sanitize_email(wp_get_current_user()->user_email);
			if (!is_email($user_email)) {
				$user_email = '';
			}
			$user_email_sql = esc_sql($user_email);
			
			// Récupérer les réservations avec try/catch
			try {
				$reservations = CityToursExternalDB::get_results("
					SELECT r.*, t.name as tour_name, ts.start_time
					FROM reservations r
					LEFT JOIN tours t ON r.tour_id = t.tour_id
					LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
					WHERE r.customer_email = '{$user_email_sql}'
					ORDER BY r.reservation_date DESC
				");
			} catch (Exception $e) {
				error_log("Erreur réservations: " . $e->getMessage());
				return '<div class="error">Unable to load reservations. Please try again later.</div>';
			}
			
			ob_start();
			if (file_exists(CTB_PLUGIN_PATH . 'templates/account/my-bookings.php')) {
				include CTB_PLUGIN_PATH . 'templates/account/my-bookings.php';
			} else {
				echo '<div class="error">Template file not found.</div>';
			}
			return ob_get_clean();
		}
    
    public function init() {
        // Initialisation du plugin
    }
    
    // ⭐ NOUVELLE MÉTHODE : API WordPress REST
    public function register_api_routes() {
        register_rest_route('city-tours/v1', '/reservations', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_reservation_api'),
            'permission_callback' => '__return_true'
        ));

        $booking_init_route = array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_booking_init_api'),
            'permission_callback' => '__return_true'
        );
        register_rest_route('city-tours/v1', '/init-booking', $booking_init_route);
        // Keep the original route for clients using cached widget assets.
        register_rest_route('city-tours/v1', '/init-booking.php', $booking_init_route);
        
        // ⭐ NOUVEAU : Endpoint disponibilité
        register_rest_route('city-tours/v1', '/availability', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_availability_api'),
            'permission_callback' => '__return_true'
        ));
        
        // Route de test
        register_rest_route('city-tours/v1', '/test', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_test_api'),
            'permission_callback' => '__return_true'
        ));
    }
    
    public function handle_test_api($request) {
        return new WP_REST_Response([
            'success' => true,
            'message' => 'API City Tours fonctionne!',
            'timestamp' => current_time('mysql')
        ], 200);
    }
    
    // ⭐ NOUVELLE MÉTHODE : Gestion disponibilité
    public function handle_availability_api($request) {
        try {
            $params = $request->get_json_params();
            
            $tour_id = intval($params['tour_id'] ?? 0);
            $date = sanitize_text_field($params['date'] ?? '');
            $participants = intval($params['participants'] ?? 0);
            
            error_log("📊 API Disponibilité - Tour: $tour_id, Date: $date, Participants: $participants");
            
            // Validation
            if ($tour_id <= 0 || !$date || $participants < 1) {
                return new WP_REST_Response([
                    'success' => false,
                    'error' => 'Paramètres manquants: tour_id, date, participants requis'
                ], 400);
            }
            
            // Validation date
            $parsed_date = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$parsed_date || $parsed_date->format('Y-m-d') !== $date) {
                return new WP_REST_Response([
                    'success' => false,
                    'error' => 'Format de date invalide. Utilisez YYYY-MM-DD'
                ], 400);
            }
            
            // Vérifier si la date est dans le futur
            $selected_date = DateTime::createFromFormat('!Y-m-d', $date);
            $today = DateTime::createFromFormat('!Y-m-d', current_time('Y-m-d'));
            if ($selected_date < $today) {
                return new WP_REST_Response([
                    'success' => true,
                    'data' => [
                        'available' => false,
                        'message' => 'La date doit être dans le futur',
                        'remaining_spots' => 0
                    ]
                ], 200);
            }
            
            // Opening weekdays belong to the selected time slot, not a global Monday rule.
            
            // ⭐ UTILISATION DU CAPACITY SERVICE
            $capacity_service = $this->get_capacity_service();
            
            if (!$capacity_service) {
                error_log("❌ CapacityService non disponible");
                return new WP_REST_Response([
                    'success' => false,
                    'error' => 'Availability unavailable'
                ], 503);
            }
            
            // Vérifier la capacité temps réel
            $available_slots = $capacity_service->checkRealTimeAvailability(
                $tour_id, 
                $date, 
                $participants
            );
            
            $is_available = $participants <= $available_slots;
            
            error_log("📊 Capacité calculée - Disponible: $available_slots, Demandé: $participants, OK: " . ($is_available ? 'OUI' : 'NON'));
            
            return new WP_REST_Response([
                'success' => true,
                'data' => [
                    'available' => $is_available,
                    'remaining_spots' => $available_slots,
                    'message' => $is_available ? 
                        'Disponible' : 
                        "Plus que {$available_slots} place(s) disponible(s)"
                ]
            ], 200);
            
        } catch (Throwable $e) {
            error_log("💥 Erreur API disponibilité: " . $e->getMessage());
            return new WP_REST_Response([
                'success' => false,
                'error' => 'Availability unavailable'
            ], 500);
        }
    }
    
    // ⭐ NOUVELLE MÉTHODE : Initialisation CapacityService
    private function get_capacity_service() {
        return new CityToursCityBookingTransaction();
    }
    
    public function handle_booking_init_api($request) {
        try {
            $params = $request->get_json_params();

            $tour_id = intval($params['tour_id'] ?? 0);
            $date = sanitize_text_field($params['date'] ?? '');
            $slot_id = intval($params['slot_id'] ?? 0);
            $adults = intval($params['adults'] ?? 0);
            $children = intval($params['children'] ?? 0);
            $currency = sanitize_text_field($params['currency'] ?? 'EUR');
            $total_participants = $adults + $children;

            foreach (['tour_id', 'slot_id', 'adults', 'children'] as $key) {
                if (!isset($params[$key]) || !is_scalar($params[$key]) || !preg_match('/\A\d+\z/D', (string) $params[$key])) {
                    return $this->booking_init_error('Invalid booking quantities', 400);
                }
            }
            if ($currency !== 'EUR' || get_woocommerce_currency() !== 'EUR') {
                return $this->booking_init_error('Booking currency unavailable', 400);
            }

            if ($tour_id <= 0 || empty($date)) {
                return $this->booking_init_error('Missing required booking data', 400);
            }

            $participant_validation = $this->validate_tour_participant_limits($tour_id, $adults, $children);
            if (!$participant_validation['valid']) {
                return $this->booking_init_error($participant_validation['message'], 400, [
                    'min_capacity' => $participant_validation['min_capacity'],
                    'max_capacity' => $participant_validation['max_capacity'],
                ]);
            }

            $date_check = DateTime::createFromFormat('Y-m-d', $date);
            if (!$date_check || $date_check->format('Y-m-d') !== $date) {
                return $this->booking_init_error('Invalid date format', 400);
            }
            if ($date < current_time('Y-m-d')) {
                return $this->booking_init_error('Please choose a future tour date', 400);
            }

            $wc_product_id = $this->get_wc_product_id_for_tour($tour_id);
            if ($wc_product_id <= 0) {
                return $this->booking_init_error('No WooCommerce product is mapped to this tour', 400);
            }

            $time_slot = $this->get_valid_time_slot($tour_id, $slot_id, $date);
            if (!$time_slot) {
                return $this->booking_init_error('Please choose an available time slot for this tour date', 400);
            }

            if (function_exists('wc_load_cart') && (!WC()->session || !WC()->cart)) {
                wc_load_cart();
            }
            $session_id = CityToursCityBookingTransaction::session_id();
            WC()->session->set_customer_session_cookie(true);
            $request_id = $params['request_id'] ?? hash('sha256', implode('|', [$tour_id, $date, $slot_id, $adults, $children]));
            if (!is_string($request_id) || !preg_match('/\A[a-f0-9]{32,64}\z/D', $request_id)) {
                return $this->booking_init_error('Invalid booking request', 400);
            }
            $reservation_token = substr(hash_hmac('sha256', $session_id . '|' . $request_id, wp_salt('auth')), 0, 32);
            $capacity_service = $this->get_capacity_service();
            $reservation = $capacity_service->reserve([
                'tour_id' => $tour_id,
                'slot_id' => $slot_id,
                'date' => $date,
                'adults' => $adults,
                'children' => $children,
                'session_id' => $session_id,
                'reservation_token' => $reservation_token,
            ], function($tour) use ($tour_id, $slot_id, $date, $adults, $children, $wc_product_id) {
                $limits = $this->validate_tour_participant_limits($tour_id, $adults, $children);
                if (!$limits['valid'] || !$this->get_valid_time_slot($tour_id, $slot_id, $date)
                    || (int) $tour['wc_product_id'] !== $wc_product_id) {
                    throw new RuntimeException('Invalid booking');
                }
            }, function() use ($tour_id, $date, $adults, $children) {
                return $this->calculate_server_booking_total($tour_id, $date, $adults, $children);
            });
            $reservation_id = (int) $reservation['reservation_id'];
            $subtotal = round($adults * (float) $reservation['base_price_adult'] + $children * (float) $reservation['base_price_child'], 2);
            $discount = round($subtotal - (float) $reservation['total_price'], 2);
            $pricing = [
                'adult_price' => (float) $reservation['base_price_adult'],
                'child_price' => (float) $reservation['base_price_child'],
                'subtotal' => $subtotal, 'discount_amount' => $discount,
                'discount_rate' => $subtotal > 0 ? round(100 * $discount / $subtotal, 2) : 0,
                'total_price' => (float) $reservation['total_price'],
            ];

            return new WP_REST_Response([
                'success' => true,
                'booking_id' => 'CTB' . date('Ymd') . '_' . $reservation_id,
                'message' => 'Temporary booking reservation created',
                'data' => [
                    'reservation_id' => $reservation_id,
                    'reservation_token' => $reservation_token,
                    'product_id' => $wc_product_id,
                    'wc_product_id' => $wc_product_id,
                    'tour_id' => $tour_id,
                    'slot_id' => $slot_id,
                    'time_slot' => $this->format_api_time_slot($time_slot['start_time'] ?? '', $time_slot['end_time'] ?? ''),
                    'date' => $date,
                    'adults' => $adults,
                    'children' => $children,
                    'adult_price' => $pricing['adult_price'],
                    'child_price' => $pricing['child_price'],
                    'subtotal' => $pricing['subtotal'],
                    'discount_rate' => $pricing['discount_rate'],
                    'discount_amount' => $pricing['discount_amount'],
                    'total_price' => $pricing['total_price'],
                    'currency' => $currency,
                ],
            ], 200);
        } catch (Throwable $e) {
            error_log('City Tours Booking init endpoint error: ' . $e->getMessage());
            if (in_array($e->getMessage(), ['Insufficient availability', 'Booking token conflict', 'Invalid booking', 'Tour unavailable'], true)) {
                return $this->booking_init_error($e->getMessage(), 409);
            }
            return $this->booking_init_error('Server error while creating reservation', 500);
        }
    }

    private function booking_init_error($message, $status = 400, $extra = []) {
        return new WP_REST_Response(array_merge([
            'success' => false,
            'error' => $message,
            'message' => $message,
        ], $extra), $status);
    }

    private function get_tour_capacity_limits($tour_id) {
        $fallback = [
            'min_capacity' => 1,
            'max_capacity' => 12,
        ];

        if (!class_exists('CityToursExternalDB')) {
            return $fallback;
        }

        $query = $GLOBALS['wpdb']->prepare("
            SELECT min_capacity, max_capacity
            FROM tours
            WHERE tour_id = %d
              AND status = 'active'
            LIMIT 1
        ", intval($tour_id));

        $tour = CityToursExternalDB::get_row($query);
        if (!$tour) {
            return $fallback;
        }

        $min_capacity = intval($tour['min_capacity'] ?? 0);
        $max_capacity = intval($tour['max_capacity'] ?? 0);

        if ($min_capacity < 1) {
            $min_capacity = $fallback['min_capacity'];
        }

        if ($max_capacity < $min_capacity) {
            $max_capacity = $fallback['max_capacity'];
        }

        return [
            'min_capacity' => $min_capacity,
            'max_capacity' => $max_capacity,
        ];
    }

    private function validate_tour_participant_limits($tour_id, $adults, $children) {
        $adults = intval($adults);
        $children = intval($children);
        $limits = $this->get_tour_capacity_limits($tour_id);
        $total_participants = $adults + $children;

        $result = [
            'valid' => true,
            'message' => '',
            'min_capacity' => $limits['min_capacity'],
            'max_capacity' => $limits['max_capacity'],
            'total_participants' => $total_participants,
        ];

        if ($adults < 1) {
            $result['valid'] = false;
            $result['message'] = 'Bookings require at least one adult.';
            return $result;
        }

        if ($children < 0) {
            $result['valid'] = false;
            $result['message'] = 'Invalid child participant count.';
            return $result;
        }

        if ($total_participants < $limits['min_capacity']) {
            $result['valid'] = false;
            $result['message'] = sprintf('This tour requires a minimum of %d participants.', $limits['min_capacity']);
            return $result;
        }

        if ($total_participants > $limits['max_capacity']) {
            $result['valid'] = false;
            $result['message'] = sprintf('This tour accepts a maximum of %d participants.', $limits['max_capacity']);
            return $result;
        }

        return $result;
    }

    private function get_valid_time_slot($tour_id, $slot_id, $date) {
        if (!class_exists('CityToursExternalDB') || $slot_id <= 0) {
            return null;
        }

        $query = $GLOBALS['wpdb']->prepare("
            SELECT slot_id, tour_id, start_time, end_time, week_days, status
            FROM time_slots
            WHERE slot_id = %d
              AND tour_id = %d
              AND status = 'active'
            LIMIT 1
        ", intval($slot_id), intval($tour_id));

        $slot = CityToursExternalDB::get_row($query);
        if (!$slot) {
            return null;
        }

        if (!$this->time_slot_matches_date($slot['week_days'] ?? '', $date)) {
            return null;
        }
        if ($date === current_time('Y-m-d') && (string) $slot['start_time'] <= current_time('H:i:s')) {
            return null;
        }

        return $slot;
    }

    private function time_slot_matches_date($week_days, $date) {
        $week_days = trim((string) $week_days);
        if ($week_days === '' || $week_days === '*' || strtolower($week_days) === 'all') {
            return true;
        }

        $date_object = DateTime::createFromFormat('Y-m-d', $date);
        if (!$date_object) {
            return false;
        }

        $iso_day = intval($date_object->format('N'));
        $php_day = intval($date_object->format('w'));
        $decoded = json_decode($week_days, true);

        if (is_array($decoded)) {
            $tokens = $decoded;
        } else {
            $tokens = preg_split('/[\s,|]+/', strtolower($week_days), -1, PREG_SPLIT_NO_EMPTY);
        }

        if (empty($tokens)) {
            return true;
        }

        $day_names = [
            'monday' => 1,
            'mon' => 1,
            'tuesday' => 2,
            'tue' => 2,
            'wednesday' => 3,
            'wed' => 3,
            'thursday' => 4,
            'thu' => 4,
            'friday' => 5,
            'fri' => 5,
            'saturday' => 6,
            'sat' => 6,
            'sunday' => 7,
            'sun' => 7,
        ];

        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token, " \t\n\r\0\x0B\"'[]"));
            if ($token === '') {
                continue;
            }

            if (is_numeric($token)) {
                $day = intval($token);
                if (($day === 0 && $php_day === 0) || ($day >= 1 && $day <= 7 && $day === $iso_day)) {
                    return true;
                }
                continue;
            }

            if (isset($day_names[$token]) && $day_names[$token] === $iso_day) {
                return true;
            }
        }

        return false;
    }

    private function calculate_server_booking_total($tour_id, $date, $adults, $children) {
        $pricing = $this->get_booking_base_pricing($tour_id, $date);
        if (!$pricing) {
            return null;
        }

        $adult_price = floatval($pricing['adult_price']);
        $child_price = floatval($pricing['child_price']);
        $participants = intval($adults) + intval($children);
        $subtotal = round((intval($adults) * $adult_price) + (intval($children) * $child_price), 2);
        $discount_rate = $this->get_group_discount_rate($tour_id, $participants, $date);
        $discount_amount = round($subtotal * ($discount_rate / 100), 2);
        $total_price = max(0, round($subtotal - $discount_amount, 2));

        return [
            'adult_price' => $adult_price,
            'child_price' => $child_price,
            'subtotal' => $subtotal,
            'discount_rate' => $discount_rate,
            'discount_amount' => $discount_amount,
            'total_price' => $total_price,
        ];
    }

    private function get_booking_base_pricing($tour_id, $date) {
        if (!class_exists('CityToursExternalDB')) {
            return null;
        }

        $seasonal_query = $GLOBALS['wpdb']->prepare("
            SELECT adult_price, child_price
            FROM tour_seasonal_pricing
            WHERE tour_id = %d
              AND status = 'active'
              AND start_date <= %s
              AND end_date >= %s
            ORDER BY start_date DESC
            LIMIT 1
        ", intval($tour_id), $date, $date);

        $seasonal = CityToursExternalDB::get_row($seasonal_query);
        if ($seasonal && floatval($seasonal['adult_price'] ?? 0) > 0) {
            return $seasonal;
        }

        $tour_query = $GLOBALS['wpdb']->prepare("
            SELECT base_price_adult AS adult_price, base_price_child AS child_price
            FROM tours
            WHERE tour_id = %d
              AND status = 'active'
            LIMIT 1
        ", intval($tour_id));

        $fallback = CityToursExternalDB::get_row($tour_query);
        if ($fallback && floatval($fallback['adult_price'] ?? 0) > 0) {
            return $fallback;
        }

        return null;
    }

    private function get_group_discount_rate($tour_id, $participants, $date) {
        if (!class_exists('CityToursExternalDB') || $participants < 1) {
            return 0.0;
        }

        $query = $GLOBALS['wpdb']->prepare("
            SELECT *
            FROM pricing_rules
            WHERE tour_id = %d
              AND rule_type = 'group_discount'              
              AND min_people <= %d
              AND max_people >= %d
            ORDER BY min_people DESC
            LIMIT 1
        ", intval($tour_id), intval($participants), intval($participants));

        $rule = CityToursExternalDB::get_row($query);
        if (!$rule) {
            return 0.0;
        }

        foreach (['adjustment_value', 'discount_value', 'discount_percentage', 'percentage', 'value', 'amount', 'rule_value'] as $key) {
            if (isset($rule[$key]) && $rule[$key] !== '') {
                $discount = abs(floatval($rule[$key]));
                return $discount <= 1 ? min($discount * 100, 100) : min($discount, 100);
            }
        }

        return 0.0;
    }

    private function format_api_time_slot($start_time, $end_time) {
        $format_time = function($time) {
            if (empty($time)) {
                return '';
            }

            $timestamp = strtotime($time);
            return $timestamp ? date('H:i', $timestamp) : $time;
        };

        return trim($format_time($start_time) . ' - ' . $format_time($end_time), ' -');
    }

    private function create_checkout_reservation($data) {
        if (!class_exists('CityToursExternalDB')) {
            return 0;
        }

        $now = current_time('mysql');
        $adults = intval($data['adults']);
        $children = intval($data['children']);
        $total_participants = $adults + $children;
        $reservation_data = [
            'tour_id' => intval($data['tour_id']),
            'slot_id' => intval($data['slot_id']),
            'reservation_date' => sanitize_text_field($data['date']),
            'customer_name' => 'À compléter au checkout',
            'customer_email' => 'temp@example.com',
            'customer_phone' => '',
            'adults' => $adults,
            'children' => $children,
            'total_participants' => $total_participants,
            'total_price' => floatval($data['total_price']),
            'currency' => sanitize_text_field($data['currency']),
            'status' => 'pending',
            'reservation_token' => sanitize_text_field($data['reservation_token']),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $reservation_id = CityToursExternalDB::insert('reservations', $reservation_data);

        return $reservation_id ? intval($reservation_id) : 0;
    }

    private function get_default_time_slot_id($tour_id) {
        if (!class_exists('CityToursExternalDB')) {
            return 0;
        }

        $tour_id = intval($tour_id);
        $row = CityToursExternalDB::get_row("
            SELECT slot_id
            FROM time_slots
            WHERE tour_id = {$tour_id}
            ORDER BY start_time ASC, slot_id ASC
            LIMIT 1
        ");

        return intval($row['slot_id'] ?? 0);
    }

    private function get_wc_product_id_for_tour($tour_id) {
        if (!class_exists('CityToursExternalDB')) {
            return 0;
        }

        $tour_id = intval($tour_id);
        $row = CityToursExternalDB::get_row("
            SELECT wc_product_id
            FROM tours
            WHERE tour_id = {$tour_id}
              AND status = 'active'
            LIMIT 1
        ");

        $product_id = intval($row['wc_product_id'] ?? 0);
        if ($product_id > 0 && get_post_status($product_id) === 'publish') {
            return $product_id;
        }

        return intval($this->get_tour_product_id($tour_id));
    }

    public function handle_reservation_api($request) {
        // Preserve the route, but never claim a confirmed booking outside checkout.
        return $this->handle_booking_init_api($request);
        global $wpdb;
        
        try {
            $params = $request->get_json_params();
            
            // Validation des données
            $tour_id = intval($params['tour_id'] ?? 0);
            $date = sanitize_text_field($params['date'] ?? '');
            $adults = intval($params['adults'] ?? 0);
            $children = intval($params['children'] ?? 0);
            $total_price = floatval($params['total_price'] ?? 0);
            
            error_log("🎯 API Réservation - Tour: $tour_id, Date: $date, Participants: " . ($adults + $children));
            
            if ($tour_id === 0 || empty($date)) {
                return new WP_REST_Response([
                    'success' => false,
                    'message' => 'Données incomplètes'
                ], 400);
            }
            
            if (!DateTime::createFromFormat('Y-m-d', $date)) {
                return new WP_REST_Response([
                    'success' => false, 
                    'message' => 'Format de date invalide'
                ], 400);
            }
            
            // ⭐ VÉRIFICATION CAPACITÉ AVANT RÉSERVATION
            $capacity_service = $this->get_capacity_service();
            if ($capacity_service) {
                $available_slots = $capacity_service->checkRealTimeAvailability(
                    $tour_id, 
                    $date, 
                    $date . ' 00:00:00'
                );
                
                $total_participants = $adults + $children;
                if ($total_participants > $available_slots) {
                    return new WP_REST_Response([
                        'success' => false,
                        'error' => "Plus que {$available_slots} place(s) disponible(s)",
                        'remaining_spots' => $available_slots
                    ], 400);
                }
            }
            
            $participant_validation = $this->validate_tour_participant_limits($tour_id, $adults, $children);
            if (!$participant_validation['valid']) {
                return new WP_REST_Response([
                    'success' => false,
                    'error' => $participant_validation['message'],
                    'message' => $participant_validation['message'],
                    'min_capacity' => $participant_validation['min_capacity'],
                    'max_capacity' => $participant_validation['max_capacity'],
                ], 400);
            }

            // Assigner un guide
            $assigned_guide = $this->assign_guide_to_booking($tour_id, $date, $adults + $children);
            
            // Préparer la réponse
            $response = [
                'success' => true,
                'booking_id' => 'CTB' . date('Ymd') . '_' . rand(1000, 9999),
                'message' => 'Réservation confirmée!',
                'data' => [
                    'tour_id' => $tour_id,
                    'date' => $date,
                    'adults' => $adults,
                    'children' => $children,
                    'total_price' => $total_price
                ]
            ];
            
            // Ajouter le guide si assigné
            if ($assigned_guide) {
                $response['guide'] = [
                    'id' => $assigned_guide->guide_id,
                    'name' => $assigned_guide->first_name . ' ' . $assigned_guide->last_name,
                    'email' => $assigned_guide->email,
                    'languages' => json_decode($assigned_guide->languages, true),
                    'bio' => $assigned_guide->bio
                ];
                $response['message'] .= ' | Guide: ' . $assigned_guide->first_name;
                
                // Enregistrer l'assignation
                $wpdb->insert('wp_assignments', [
                    'guide_id' => $assigned_guide->guide_id,
                    'assignment_date' => $date,
                    'status' => 'assigned',
                    'created_at' => current_time('mysql')
                ]);
                
                error_log("✅ Guide assigné: " . $assigned_guide->first_name . " pour le " . $date);
            } else {
                error_log("⚠️ Aucun guide disponible pour le " . $date);
            }
            
            return new WP_REST_Response($response, 200);
            
        } catch (Exception $e) {
            error_log("💥 Erreur API: " . $e->getMessage());
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Erreur serveur: ' . $e->getMessage()
            ], 500);
        }
    }
    
    // Méthode pour assigner un guide
    private function assign_guide_to_booking($tour_id, $date, $participants) {
        global $wpdb;
        
        // Vérifier si la table existe
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE 'wp_guides'");
        if (!$table_exists) {
            error_log("❌ Table wp_guides n'existe pas");
            return null;
        }
        
        return $wpdb->get_row($wpdb->prepare("
            SELECT g.* 
            FROM wp_guides g
            WHERE g.status = 'active' 
            AND g.guide_id NOT IN (
                SELECT guide_id 
                FROM wp_assignments 
                WHERE assignment_date = %s
                AND status = 'assigned'
            )
            ORDER BY RAND() 
            LIMIT 1
        ", $date));
    }
    
    public function init_woocommerce() {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', array($this, 'woocommerce_missing_notice'));
            return;
        }
        
        // Vérifier et créer les produits si nécessaire
        // Legacy demo products are intentionally not created during WooCommerce boot.
        
        // Checkout direct
        add_action('woocommerce_checkout_process', array($this, 'validate_tour_booking'));
        add_action('woocommerce_checkout_create_order_line_item', array($this, 'add_booking_data_to_order'), 10, 4);
        add_action('woocommerce_thankyou', array($this, 'thankyou_booking_details'));
        
        // Modifier le prix dans le panier
        add_action('woocommerce_before_calculate_totals', array($this, 'update_cart_item_price'), 20, 1);
    }
    
    // Modifier le prix du produit dans le panier
    public function update_cart_item_price($cart_object) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }
        
        foreach ($cart_object->cart_contents as $key => $value) {
            if (isset($value['tour_data']) && isset($value['tour_data']['total_price'])) {
                $calculated_price = floatval($value['tour_data']['total_price']);
                
                if ($calculated_price > 0) {
                    $value['data']->set_price($calculated_price);
                    error_log("💰 Prix modifié dans panier: {$calculated_price}€");
                }
            }
        }
    }
    
   
            
    public function enqueue_assets() {
        $widget_css = CTB_PLUGIN_PATH . 'assets/booking-widget.css';
        $widget_js = CTB_PLUGIN_PATH . 'assets/booking-widget.js';

        wp_enqueue_style(
            'ctb-booking-widget', 
            CTB_PLUGIN_URL . 'assets/booking-widget.css',
            array(),
            file_exists($widget_css) ? filemtime($widget_css) : '1.4.0'
        );
        
        wp_enqueue_script(
            'ctb-booking-widget',
            CTB_PLUGIN_URL . 'assets/booking-widget.js',
            array('jquery'),
            file_exists($widget_js) ? filemtime($widget_js) : '1.4.1',
            true
        );
        
        // Localisation pour AJAX
        wp_localize_script('ctb-booking-widget', 'ctb_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'checkout_url' => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '',
            'api_base' => rest_url('city-tours/v1/'),
            'booking_init_url' => rest_url('city-tours/v1/init-booking'),
            'availability_url' => rest_url('city-tours/v1/availability'),
            'booking_cart_url' => class_exists('WC_AJAX') ? WC_AJAX::get_endpoint('ctb_booking_cart') : ''
        ));
    }
    
    public function booking_widget_shortcode($atts) {
        $raw_atts = is_array($atts) ? $atts : array();

        $atts = shortcode_atts(array(
            'tour_id' => ''
        ), $raw_atts, 'booking_widget');

        $tour_id = $this->resolve_booking_widget_tour_id($atts, $raw_atts);

        if ($tour_id <= 0) {
            if ($this->is_woocommerce_product_context()) {
                $product_id = $this->get_current_product_id();
                error_log('City Tours Booking: missing or duplicate tour mapping for product ID ' . intval($product_id));

                if (current_user_can('manage_options')) {
                    return '<div class="ctb-booking-widget ctb-booking-widget--missing-mapping"><p>' . esc_html__('Booking widget not shown: missing or duplicate tour mapping for this product.', 'city-tours-booking') . '</p></div>';
                }

                return '';
            }

            $tour_id = 1;
        }

        $atts['tour_id'] = $tour_id;
        
        ob_start();
        include CTB_PLUGIN_PATH . 'templates/booking-form.php';
        return ob_get_clean();
    }

    private function resolve_booking_widget_tour_id($atts, $raw_atts = array()) {
        if (isset($raw_atts['tour_id']) && '' !== trim((string) $raw_atts['tour_id'])) {
            return absint($raw_atts['tour_id']);
        }

        if (isset($atts['tour_id']) && '' !== trim((string) $atts['tour_id'])) {
            return absint($atts['tour_id']);
        }

        $product_id = $this->get_current_product_id();

        if ($product_id > 0) {
            $external_tour_id = $this->get_external_tour_id_for_product($product_id);

            if ($external_tour_id > 0) {
                return $external_tour_id;
            }

            if (-1 === $external_tour_id) {
                return 0;
            }

            foreach (array('_ctb_tour_id', '_tour_id') as $meta_key) {
                $mapped_tour_id = absint(get_post_meta($product_id, $meta_key, true));

                if ($mapped_tour_id > 0) {
                    return $mapped_tour_id;
                }
            }
        }

        if ($this->is_woocommerce_product_context()) {
            return 0;
        }

        return 1;
    }

    private function get_current_product_id() {
        global $product, $post;

        if ($product instanceof WC_Product) {
            return absint($product->get_id());
        }

        $queried_id = absint(get_queried_object_id());
        if ($queried_id > 0 && 'product' === get_post_type($queried_id)) {
            return $queried_id;
        }

        if ($post instanceof WP_Post && 'product' === $post->post_type) {
            return absint($post->ID);
        }

        return 0;
    }

    private function is_woocommerce_product_context() {
        if (function_exists('is_product') && is_product()) {
            return true;
        }

        $product_id = $this->get_current_product_id();

        return $product_id > 0;
    }

    private function get_external_tour_id_for_product($product_id) {
        if (!class_exists('CityToursExternalDB')) {
            return 0;
        }

        $db = CityToursExternalDB::get_connection();

        if (!$db instanceof mysqli) {
            return 0;
        }

        $stmt = $db->prepare("SELECT tour_id FROM tours WHERE wc_product_id = ? AND status = 'active' LIMIT 2");

        if (!$stmt) {
            error_log('City Tours Booking: unable to prepare tour mapping lookup: ' . $db->error);
            return 0;
        }

        $product_id = absint($product_id);
        $stmt->bind_param('i', $product_id);
        $stmt->execute();
        $stmt->bind_result($tour_id);

        $tour_ids = array();
        while ($stmt->fetch()) {
            $tour_ids[] = absint($tour_id);
        }

        $stmt->close();

        if (1 === count($tour_ids)) {
            return $tour_ids[0];
        }

        if (count($tour_ids) > 1) {
            error_log('City Tours Booking: duplicate active tour mapping for product ID ' . intval($product_id));
            return -1;
        }

        return 0;
    }

    public function render_product_tour_id_field() {
        if (!function_exists('woocommerce_wp_text_input')) {
            return;
        }

        woocommerce_wp_text_input(array(
            'id' => '_ctb_tour_id',
            'label' => __('City Tours tour ID', 'city-tours-booking'),
            'desc_tip' => true,
            'description' => __('External City Tours Booking tour_id used by the booking widget.', 'city-tours-booking'),
            'type' => 'number',
            'custom_attributes' => array(
                'min' => '1',
                'step' => '1',
            ),
        ));
    }

    public function save_product_tour_id_field($product) {
        if (!$product instanceof WC_Product) {
            return;
        }

        if (!isset($_POST['_ctb_tour_id'])) {
            return;
        }

        $tour_id = absint(wp_unslash($_POST['_ctb_tour_id']));

        if ($tour_id > 0) {
            $product->update_meta_data('_ctb_tour_id', $tour_id);
        } else {
            $product->delete_meta_data('_ctb_tour_id');
        }
    }
    
    private function create_missing_tour_products() {
        if ( ! apply_filters( 'ctb_enable_legacy_demo_product_creation', false ) ) {
            return;
        }

        foreach ($this->tour_products as $tour_id => $product_name) {
            if (!$this->get_tour_product_id($tour_id)) {
                $this->create_tour_product($tour_id, $product_name);
            }
        }
    }
    
    private function create_tour_product($tour_id, $product_name) {
        if ( ! apply_filters( 'ctb_enable_legacy_demo_product_creation', false ) ) {
            return 0;
        }

        $prices = array(1 => 60, 2 => 65, 3 => 40);
        
        $product = new WC_Product_Simple();
        $product->set_name($product_name);
        $product->set_description('Visite guidée exclusive - Réservation en ligne');
        $product->set_regular_price($prices[$tour_id]);
        $product->set_virtual(true);
        $product->set_downloadable(false);
        $product->set_sold_individually(true);
        $product->set_manage_stock(false);
        $product->set_stock_status('instock');
        $product->set_catalog_visibility('visible');
        
        $product_id = $product->save();
        
        update_option('ctb_tour_product_' . $tour_id, $product_id);
        
        error_log("🆕 Produit tour créé: $product_name (ID: $product_id)");
        
        return $product_id;
    }
    
    private function get_tour_product_id($tour_id) {
        $product_id = get_option('ctb_tour_product_' . $tour_id, false);
        if ($product_id && get_post_status($product_id) === 'publish') {
            return $product_id;
        }
        
        if (isset($this->tour_products[$tour_id])) {
            $product = get_page_by_title($this->tour_products[$tour_id], OBJECT, 'product');
            if ($product && $product->post_status === 'publish') {
                update_option('ctb_tour_product_' . $tour_id, $product->ID);
                return $product->ID;
            }
        }
        
        return false;
    }
    
    public function direct_checkout() {
        // Old clients must use the validated reservation/token path, never a client price.
        wp_send_json_error('Please reload the tour page before booking.', 409);
        return;
        try {
            if (!class_exists('WooCommerce') || !function_exists('wc_get_checkout_url')) {
                wp_send_json_error('WooCommerce non disponible');
            }
            
            $tour_id = intval($_POST['tour_id'] ?? 0);
            $date = sanitize_text_field($_POST['date'] ?? '');
            $adults = intval($_POST['adults'] ?? 0);
            $children = intval($_POST['children'] ?? 0);
            $total_price = floatval($_POST['total_price'] ?? 0);
            
            // Récupérer les infos guide si envoyées
            $guide_info = null;
            if (isset($_POST['guide_info']) && !empty($_POST['guide_info'])) {
                $guide_info = json_decode(stripslashes($_POST['guide_info']), true);
                error_log("👨‍🏫 Guide reçu dans checkout: " . ($guide_info['name'] ?? 'Inconnu'));
            }
            
            // Validation
            if (!$tour_id || !$date) {
                wp_send_json_error('Données de réservation invalides');
            }
            
            $participant_validation = $this->validate_tour_participant_limits($tour_id, $adults, $children);
            if (!$participant_validation['valid']) {
                wp_send_json_error($participant_validation['message']);
            }

            if ($total_price <= 0) {
                wp_send_json_error('Prix calculé invalide: ' . $total_price);
            }
            
            $product_id = $this->get_tour_product_id($tour_id);
            
            if (!$product_id) {
                wp_send_json_error('Produit tour non trouvé. Tour ID: ' . $tour_id);
            }
            
            // Vider le panier existant
            WC()->cart->empty_cart();
            
            // Ajouter le produit au panier AVEC INFOS GUIDE
            $cart_item_data = array(
                'tour_data' => array(
                    'tour_id' => $tour_id,
                    'date' => $date,
                    'adults' => $adults,
                    'children' => $children,
                    'total_price' => $total_price
                )
            );
            
            // Ajouter les infos guide si disponibles
            if ($guide_info && is_array($guide_info)) {
                $cart_item_data['tour_data']['guide_info'] = $guide_info;
                error_log("✅ Guide transmis au panier: " . $guide_info['name']);
            }
            
            $added = WC()->cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data);
            
            if ($added) {
                error_log("✅ Produit ajouté au panier. Prix: {$total_price}€, Guide: " . ($guide_info['name'] ?? 'Aucun'));
                wp_send_json_success(array(
                    'checkout_url' => wc_get_checkout_url()
                ));
            } else {
                wp_send_json_error('Erreur lors de l\'ajout au panier');
            }
            
        } catch (Exception $e) {
            wp_send_json_error('Erreur serveur: ' . $e->getMessage());
        }
    }
    
    public function validate_tour_booking() {
        if (!WC()->cart) return;
        
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (isset($cart_item['tour_data'])) {
                $tour_data = $cart_item['tour_data'];
                
                if (empty($tour_data['date'])) {
                    wc_add_notice('Veuillez sélectionner une date de visite.', 'error');
                }
                
                $participant_validation = $this->validate_tour_participant_limits(
                    intval($tour_data['tour_id'] ?? 0),
                    intval($tour_data['adults'] ?? 0),
                    intval($tour_data['children'] ?? 0)
                );

                if (!$participant_validation['valid']) {
                    wc_add_notice($participant_validation['message'], 'error');
                }
            }
        }
    }
    
    public function add_booking_data_to_order($item, $cart_item_key, $values, $order) {
        if (isset($values['tour_data'])) {
            $tour_data = $values['tour_data'];
            
            $item->add_meta_data('Date de la visite', $tour_data['date']);
            $item->add_meta_data('Participants', $tour_data['adults'] . ' adultes, ' . $tour_data['children'] . ' enfants');
            $item->add_meta_data('Tour ID', $tour_data['tour_id']);
            $item->add_meta_data('Prix total', $tour_data['total_price'] . ' €');
            
            if (isset($tour_data['guide_info'])) {
                $item->add_meta_data('Guide assigné', $tour_data['guide_info']['name']);
                $item->add_meta_data('Spécialité guide', $tour_data['guide_info']['bio'] ?? 'Guide certifié');
                error_log("📝 Guide enregistré dans commande: " . $tour_data['guide_info']['name']);
            }
            
            $order->update_meta_data('_ctb_booking_data', $tour_data);
        }
    }
    
    public function thankyou_booking_details($order_id) {
        $order = wc_get_order($order_id);
        $booking_data = $order->get_meta('_ctb_booking_data');
        
        if ($booking_data) {
            $guide_name = '';
            foreach ($order->get_items() as $item) {
                $guide_meta = $item->get_meta('Guide assigné');
                if ($guide_meta) {
                    $guide_name = $guide_meta;
                    break;
                }
            }
            
            echo '<div class="ctb-booking-confirmation" style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">';
            echo '<h3>📅 Détails de votre réservation</h3>';
            echo '<p><strong>Date:</strong> ' . esc_html($booking_data['date']) . '</p>';
            echo '<p><strong>Participants:</strong> ' . esc_html($booking_data['adults']) . ' adultes, ' . esc_html($booking_data['children']) . ' enfants</p>';
            echo '<p><strong>Tour:</strong> ' . esc_html($this->tour_products[$booking_data['tour_id']] ?? 'Inconnu') . '</p>';
            if ($guide_name) {
                echo '<p><strong>Guide assigné:</strong> ' . esc_html($guide_name) . '</p>';
            }
            echo '<p><strong>Montant payé:</strong> ' . esc_html($booking_data['total_price']) . ' €</p>';
            echo '</div>';
        }
    }
    
    public function woocommerce_missing_notice() {
        ?>
        <div class="error">
            <p><?php _e('City Tours Booking nécessite WooCommerce pour fonctionner correctement.', 'city-tours-booking'); ?></p>
        </div>
        <?php
    }
    
    // ⭐ NOUVELLE MÉTHODE : Cleanup des verrous
    public function execute_lock_cleanup() {
        try {
            $capacity_service = $this->get_capacity_service();
            if ($capacity_service) {
                $deleted_count = $capacity_service->cleanupExpiredLocks();
                error_log("🔄 WP-Cron Cleanup: {$deleted_count} verrou(x) supprimé(s)");
            }
        } catch (Exception $e) {
            error_log("❌ Erreur cleanup verrous: " . $e->getMessage());
        }
    }
}


// Fichier : includes/reservation-sync.php

/**
 * Synchronise les réservations depuis la DB externe vers WordPress
 */
function ctb_sync_reservations_to_wp() {
    if (!class_exists('CityToursExternalDB')) {
        error_log("❌ DB externe non disponible pour synchronisation");
        return false;
    }
    
    // Récupérer les nouvelles réservations depuis DB externe
    $sql = "SELECT r.*, t.name as tour_name 
            FROM reservations r 
            LEFT JOIN tours t ON r.tour_id = t.tour_id 
            WHERE r.reservation_date >= CURDATE() - INTERVAL 30 DAY
            ORDER BY r.reservation_date DESC";
    
    $external_reservations = CityToursExternalDB::get_results($sql);
    
    if (!$external_reservations) {
        error_log("✅ Aucune nouvelle réservation à synchroniser");
        return true;
    }
    
    $synced_count = 0;
    
    foreach ($external_reservations as $reservation) {
        // Vérifier si la réservation existe déjà dans WordPress
        $existing_post = get_posts([
            'post_type' => 'ctb_reservation',
            'meta_query' => [
                [
                    'key' => '_reservation_id',
                    'value' => $reservation['reservation_id'],
                    'compare' => '='
                ]
            ]
        ]);
        
        if (empty($existing_post)) {
            // Créer un nouveau post WordPress pour la réservation
            $post_id = wp_insert_post([
                'post_type' => 'ctb_reservation',
                'post_title' => 'Réservation #' . $reservation['reservation_id'],
                'post_status' => 'publish',
                'post_content' => ''
            ]);
            
            if ($post_id) {
                // Sauvegarder les métadonnées
                update_post_meta($post_id, '_reservation_id', $reservation['reservation_id']);
                update_post_meta($post_id, '_customer_name', $reservation['customer_name']);
                update_post_meta($post_id, '_customer_email', $reservation['customer_email']);
                update_post_meta($post_id, '_tour_id', $reservation['tour_id']);
                update_post_meta($post_id, '_tour_name', $reservation['tour_name']);
                update_post_meta($post_id, '_reservation_date', $reservation['reservation_date']);
                update_post_meta($post_id, '_adults', $reservation['adults']);
                update_post_meta($post_id, '_children', $reservation['children']);
                update_post_meta($post_id, '_total_price', $reservation['total_price']);
                update_post_meta($post_id, '_status', $reservation['status']);
                
                $synced_count++;
                error_log("✅ Réservation synchronisée: #" . $reservation['reservation_id']);
            }
        }
    }
    
    error_log("🎯 Synchronisation terminée: $synced_count nouvelles réservations");
    return $synced_count;
}

/**
 * Synchroniser les assignations de guides
 */
function ctb_sync_assignments_to_wp() {
    if (!class_exists('CityToursExternalDB')) {
        return false;
    }
    
    $sql = "SELECT ga.*, g.first_name, g.last_name, r.customer_name, t.name as tour_name
            FROM guide_assignments ga
            LEFT JOIN guides g ON ga.guide_id = g.guide_id
            LEFT JOIN reservations r ON ga.reservation_id = r.reservation_id
            LEFT JOIN tours t ON ga.tour_id = t.tour_id
            WHERE ga.assignment_date >= CURDATE() - INTERVAL 30 DAY";
    
    $external_assignments = CityToursExternalDB::get_results($sql);
    
    if (!$external_assignments) {
        error_log("✅ Aucune nouvelle assignation à synchroniser");
        return true;
    }
    
    $synced_count = 0;
    
    foreach ($external_assignments as $assignment) {
        $existing_post = get_posts([
            'post_type' => 'ctb_assignment',
            'meta_query' => [
                [
                    'key' => '_assignment_id',
                    'value' => $assignment['assignment_id'],
                    'compare' => '='
                ]
            ]
        ]);
        
        if (empty($existing_post)) {
            $post_id = wp_insert_post([
                'post_type' => 'ctb_assignment',
                'post_title' => 'Assignation #' . $assignment['assignment_id'],
                'post_status' => 'publish'
            ]);
            
            if ($post_id) {
                update_post_meta($post_id, '_assignment_id', $assignment['assignment_id']);
                update_post_meta($post_id, '_guide_name', $assignment['first_name'] . ' ' . $assignment['last_name']);
                update_post_meta($post_id, '_customer_name', $assignment['customer_name']);
                update_post_meta($post_id, '_tour_name', $assignment['tour_name']);
                update_post_meta($post_id, '_assignment_date', $assignment['assignment_date']);
                update_post_meta($post_id, '_status', $assignment['status']);
                
                $synced_count++;
            }
        }
    }
    
    error_log("🎯 Assignations synchronisées: $synced_count nouvelles");
    return $synced_count;
}

// Exécuter la synchronisation
add_action('wp_ajax_ctb_manual_sync', 'ctb_manual_sync_handler');
function ctb_manual_sync_handler() {
    if (!current_user_can('manage_options')) {
        wp_die('Non autorisé');
    }
    
    $reservations_synced = ctb_sync_reservations_to_wp();
    $assignments_synced = ctb_sync_assignments_to_wp();
    
    wp_send_json_success([
        'reservations' => $reservations_synced,
        'assignments' => $assignments_synced,
        'message' => "Synchronisation réussie: $reservations_synced réservations, $assignments_synced assignations"
    ]);
}

// Synchronisation automatique quotidienne
add_action('ctb_daily_sync', 'ctb_daily_sync_handler');
function ctb_daily_sync_handler() {
    ctb_sync_reservations_to_wp();
    ctb_sync_assignments_to_wp();
}

// ⭐ FONCTIONS CRON EN DEHORS DE LA CLASSE
register_activation_hook(__FILE__, 'citytours_activate_cron');
function citytours_activate_cron() {
    if (!wp_next_scheduled('citytours_cleanup_locks')) {
        wp_schedule_event(time(), 'every_5_minutes', 'citytours_cleanup_locks');
    }
}

register_deactivation_hook(__FILE__, 'citytours_deactivate_cron');
function citytours_deactivate_cron() {
    wp_clear_scheduled_hook('citytours_cleanup_locks');
}

add_filter('cron_schedules', 'citytours_add_cron_interval');
function citytours_add_cron_interval($schedules) {
    $schedules['every_5_minutes'] = array(
        'interval' => 5 * 60, // 5 minutes
        'display' => __('Toutes les 5 minutes')
    );
    return $schedules;
}

new CityToursBooking();
