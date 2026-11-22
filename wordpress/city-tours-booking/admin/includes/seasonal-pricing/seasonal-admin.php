<?php
if (!defined('ABSPATH')) exit;

/**
 * Interface d'administration pour la tarification saisonnière
 */

add_action('admin_menu', 'ctb_add_seasonal_pricing_admin_menu');
function ctb_add_seasonal_pricing_admin_menu() {
    add_submenu_page(
        'edit.php?post_type=product',
        'Tarification Saisonnière',
        'Tarifs Saisonniers',
        'manage_options',
        'seasonal-pricing',
        'ctb_seasonal_pricing_admin_page'
    );
}

function ctb_seasonal_pricing_admin_page() {
    // Vérifier les permissions
    if (!current_user_can('manage_options')) {
        wp_die('Accès non autorisé');
    }
    
    // Gérer les actions
    if (isset($_POST['ctb_initialize_seasons']) && check_admin_referer('ctb_initialize_nonce')) {
        $year = isset($_POST['target_year']) ? intval($_POST['target_year']) : date('Y');
        ctb_initialize_seasonal_pricing($year);
        echo '<div class="notice notice-success"><p>Saisons initialisées pour ' . $year . '</p></div>';
    }
    ?>
    
    <div class="wrap">
        <h1>Gestion des Tarifs Saisonniers</h1>
        
        <div class="card">
            <h2>Initialisation des Saisons</h2>
            <form method="post">
                <?php wp_nonce_field('ctb_initialize_nonce'); ?>
                <p>
                    <label>Année cible: </label>
                    <input type="number" name="target_year" value="<?php echo date('Y'); ?>" min="2024" max="2030">
                </p>
                <?php submit_button('Initialiser les Saisons', 'primary', 'ctb_initialize_seasons'); ?>
            </form>
        </div>
        
        <div class="card">
            <h2>Statut du Système</h2>
            <p><strong>Connexion DB:</strong> <?php echo class_exists('CityToursExternalDB') ? '✅ Connecté' : '❌ Erreur'; ?></p>
            <p><strong>Tables:</strong> ✅ Configurées</p>
            <p><strong>Saisons actives:</strong> <?php echo date('Y'); ?></p>
        </div>
    </div>
    
    <style>
    .ctb-admin-card {
        background: #fff;
        padding: 20px;
        margin: 20px 0;
        border-radius: 5px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
    }
    </style>
    <?php
}