<?php if (!defined('ABSPATH')) exit; ?>
<?php
require_once __DIR__ . '/../../../includes/class-guide-qualification-eligibility.php';
$qualification_rules = new CityToursGuideQualificationEligibility();
?>

<div class="wrap">
    <h1 class="wp-heading-inline">🧭 Gestion des Guides</h1>
    <a href="<?php echo admin_url('admin.php?page=ctb-guides&action=add'); ?>" class="page-title-action">
        ➕ Ajouter un guide
    </a>
    
    <hr class="wp-header-end">
    
    <?php if (empty($guides)): ?>
        <div class="notice notice-warning">
            <p>📝 Aucun guide trouvé dans la base de données.</p>
            <p><a href="<?php echo admin_url('admin.php?page=ctb-guides&action=add'); ?>">Ajouter le premier guide</a></p>
        </div>
    <?php else: ?>
    
    <div class="ctb-guides-grid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px; margin-top: 20px;">
        <?php foreach ($guides as $guide): 
            // ⭐ CORRECTION : Vérifier si les champs existent avant json_decode
            $languages = isset($guide['languages']) && !empty($guide['languages']) ? json_decode($guide['languages'], true) : [];
            $categories = isset($guide['categories']) && !empty($guide['categories']) ? json_decode($guide['categories'], true) : [];
            
            // S'assurer que ce sont des tableaux
            if (!is_array($languages)) $languages = [];
            if (!is_array($categories)) $categories = [];
            $certification = $qualification_rules->get_certification_status($guide);
        ?>
        <div class="ctb-guide-card" style="border: 1px solid #ddd; border-radius: 8px; padding: 20px; background: white;">
            <div style="display: flex; align-items: center; gap: 15px; margin-bottom: 15px;">
                <div style="width: 60px; height: 60px; border-radius: 50%; background: #f0f0f0; display: flex; align-items: center; justify-content: center; font-size: 24px;">
                    👤
                </div>
                <div>
                    <h3 style="margin: 0 0 5px 0;"><?php echo esc_html($guide['first_name'] . ' ' . $guide['last_name']); ?></h3>
                    <span style="color: <?php echo $guide['status'] === 'active' ? '#46b450' : '#dc3232'; ?>; font-weight: bold;">
                        <?php echo $guide['status'] === 'active' ? '✅ Actif' : '❌ Inactif'; ?>
                    </span>
                    <p style="margin:5px 0;">Certification: <?php echo esc_html(CityToursGuideQualificationEligibility::status_label($certification['code'])); ?></p>
                </div>
            </div>
            
            <div style="margin-bottom: 15px;">
                <p style="margin: 5px 0;"><strong>📧</strong> <?php echo esc_html($guide['email']); ?></p>
                <p style="margin: 5px 0;"><strong>📞</strong> <?php echo esc_html($guide['phone']); ?></p>
                <p style="margin: 5px 0;"><strong>🏙️</strong> <?php echo esc_html($guide['ville']); ?></p>
            </div>
            
            <?php if (!empty($languages)): ?>
            <div style="margin-bottom: 10px;">
                <strong>🗣️ Langues:</strong>
                <div style="margin-top: 5px;">
                    <?php foreach ($languages as $lang): ?>
                        <span style="background: #e7f3ff; padding: 2px 8px; border-radius: 12px; font-size: 12px; margin-right: 5px;"><?php echo esc_html($lang); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <?php if (!empty($categories)): ?>
            <div style="margin-bottom: 15px;">
                <strong>🎯 Spécialités:</strong>
                <div style="margin-top: 5px;">
                    <?php foreach ($categories as $category): ?>
                        <span style="background: #fff0e7; padding: 2px 8px; border-radius: 12px; font-size: 12px; margin-right: 5px; display: inline-block; margin-bottom: 5px;"><?php echo esc_html($category); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <div style="display: flex; gap: 10px;">
                <a href="<?php echo admin_url('admin.php?page=ctb-guides&action=edit&guide_id=' . $guide['guide_id']); ?>" class="button">✏️ Modifier</a>
                <button class="button button-link-delete" onclick="ctbDeleteGuide(<?php echo $guide['guide_id']; ?>)">🗑️ Supprimer</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    
    <?php endif; ?>
</div>

<script>
function ctbDeleteGuide(guideId) {
    if (confirm('Êtes-vous sûr de vouloir supprimer ce guide ?')) {
        console.log('🗑️ Suppression guide ID:', guideId);
        
        fetch('<?php echo admin_url('admin-ajax.php'); ?>', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'action=ctb_handle_guide&nonce=' + encodeURIComponent(<?php echo wp_json_encode(wp_create_nonce('ctb_guide_nonce')); ?>) + '&guide_action=delete_guide&guide_data=' + encodeURIComponent(JSON.stringify({guide_id: guideId}))
        })
        .then(r => r.text())
        .then(result => {
            console.log('📨 Réponse suppression:', result);
            const data = JSON.parse(result);
            
            if (data.success) {
                alert(data.data.message);
                location.reload();
            } else {
                alert(data.data.message);
            }
        })
        .catch(error => {
            console.error('💥 Erreur suppression:', error);
            alert('❌ Erreur technique lors de la suppression');
        });
    }
}
</script>
