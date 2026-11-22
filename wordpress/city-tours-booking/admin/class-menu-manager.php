<?php
if (!defined('ABSPATH')) exit;

class CityToursMenuManager {
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menus'));
        add_action('admin_head', array($this, 'hide_reservation_details_submenu_css'));
        
        // Initialiser le dashboard pour charger les assets
        $this->init_dashboard_assets();
    }
    
    // Ajouter cette méthode
    private function init_dashboard_assets() {
        
        // Inclure et instancier le DashboardStats
        require_once plugin_dir_path(__FILE__) . 'dashboard/class-dashboard-stats.php';
        new CityToursDashboardStats();
        
    }
    
    public function add_admin_menus() {
        
        // MENU PRINCIPAL
        add_menu_page(
            'City Tours Booking',
            'City Tours',
            'manage_options',
            'city-tours-dashboard',
            array($this, 'display_dashboard'),
            'dashicons-palmtree',
            30
        );
        
        // SOUS-MENU DASHBOARD
        add_submenu_page(
            'city-tours-dashboard',
            'Tableau de Bord',
            'Dashboard',
            'manage_options',
            'city-tours-dashboard',
            array($this, 'display_dashboard')
        );
        
        // Sous-menu Réservations
        add_submenu_page(
            'city-tours-dashboard',
            'Gestion des Réservations',
            'Réservations',
            'manage_options',
            'city-tours-reservations',
            array($this, 'display_reservations_page')
        );
        
        // SOUS-MENU GUIDES
        add_submenu_page(
            'city-tours-dashboard',
            'Gestion des Guides',
            'Guides',
            'manage_options',
            'ctb-guides',
            array($this, 'display_guides_page')
        );

        add_submenu_page(
            'city-tours-dashboard',
            'Operational Staff',
            'Operational Staff',
            'manage_options',
            'ctb-operational-staff',
            array($this, 'display_operational_staff_page')
        );

        add_submenu_page(
            'city-tours-dashboard',
            'Departure Teams',
            'Departure Teams',
            'manage_options',
            'ctb-departure-teams',
            array($this, 'display_departure_teams_page')
        );
        
        // Sous-menu caché (Détails Réservation)
        add_submenu_page(
            'city-tours-dashboard',
            'Détails Réservation',
            'Détails Réservation',
            'manage_options',
            'city-tours-reservation-details',
            array($this, 'display_reservation_details_page')
        );
 		
		add_submenu_page(
			'city-tours-reservations',
			'Assignation Guides',
			'Assignation Guides',
			'manage_options',
			'city-tours-guide-assignment',
			[$this, 'display_guide_assignment_page']
		);
        // Test : vérifier que le menu s'affiche
    }
    
    public function hide_reservation_details_submenu_css() {
        echo '<style>
            #toplevel_page_city-tours-dashboard .wp-submenu li a[href="admin.php?page=city-tours-reservation-details"] {
                display: none !important;
            }
        </style>';
    }
    
    public function display_dashboard() {
        include plugin_dir_path(__FILE__) . 'dashboard/views/dashboard-main.php';
    }
    
    public function display_reservations_page() {
        require_once plugin_dir_path(__FILE__) . 'reservations/class-reservations-controller.php';
        $controller = new CityToursReservationsController();
        $controller->display_reservations_page();
    }
    
    public function display_reservation_details_page() {
        require_once plugin_dir_path(__FILE__) . 'reservations/class-reservations-controller.php';
        $controller = new CityToursReservationsController();
        $controller->display_reservation_details_page();
    }
	
	public function display_guide_assignment_page() {
    require_once plugin_dir_path(__FILE__) . 'reservations/class-reservations-controller.php';
    $controller = new CityToursReservationsController();
     if (method_exists($controller, 'display_guide_assignment_page')) {
        $controller->display_guide_assignment_page();
		} else {
			// Inclure directement la vue
			include plugin_dir_path(__FILE__) . 'reservations/views/guide-assignment.php';
		}
	}
    
    public function display_guides_page() {
        require_once plugin_dir_path(__FILE__) . 'guides/class-guides-controller.php';
        $guides_controller = new CityToursGuidesController();
        
        $action = isset($_GET['action']) ? sanitize_text_field($_GET['action']) : 'list';
        
        switch ($action) {
            case 'add':
            case 'edit':
                $guides_controller->display_guide_form();
                break;
            default:
                $guides_controller->display_guides_list();
        }
    }

    public function display_operational_staff_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage operational staff.', 'mrhbazhni-booking'));
        }

        require_once plugin_dir_path(__FILE__) . 'includes/class-external-db.php';
        require_once plugin_dir_path(__FILE__) . 'organized-staff/class-operational-staff-admin-repository.php';
        require_once plugin_dir_path(__FILE__) . 'organized-staff/class-operational-staff-admin-controller.php';

        $connection = CityToursExternalDB::get_connection();
        if (!$connection instanceof mysqli) {
            echo '<div class="wrap"><h1>' . esc_html__('Operational Staff', 'mrhbazhni-booking') . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__('Unable to connect to the booking database.', 'mrhbazhni-booking') . '</p></div></div>';
            return;
        }

        $repository = new CityToursOperationalStaffAdminRepository($connection);
        $controller = new CityToursOperationalStaffAdminController($repository);
        $controller->display_page();
    }

    public function display_departure_teams_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view departure teams.', 'mrhbazhni-booking'));
        }

        require_once plugin_dir_path(__FILE__) . 'includes/class-external-db.php';
        require_once plugin_dir_path(__FILE__) . 'organized-departure-team/class-departure-team-admin-repository.php';
        require_once plugin_dir_path(__FILE__) . 'organized-departure-team/class-departure-team-admin-controller.php';

        $connection = CityToursExternalDB::get_connection();
        if (!$connection instanceof mysqli) {
            echo '<div class="wrap"><h1>' . esc_html__('Departure Teams', 'mrhbazhni-booking') . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__('Unable to connect to the booking database.', 'mrhbazhni-booking') . '</p></div></div>';
            return;
        }

        $repository = new CityToursDepartureTeamAdminRepository($connection);
        $controller = new CityToursDepartureTeamAdminController($repository);
        $controller->display_page();
    }
	
	public function display_notifications_page() {
		// Redirection immédiate vers le dashboard
		wp_redirect(admin_url('admin.php?page=city-tours-dashboard'));
		exit;
	}
}
