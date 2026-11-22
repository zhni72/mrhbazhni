<?php
if (!defined('ABSPATH')) exit;

$tour_categories = [
    'adventure' => 'Adventure & Outdoor Tours',
    'city' => 'City & Sightseeing Tours', 
    'cultural' => 'Cultural & Heritage Tours',
    'desert' => 'Desert & Mountain Experiences',
    'food' => 'Food & Culinary Tours',
    'luxury' => 'Luxury & Premium Tours',
    'nature' => 'Nature & Ecotourism Tours',
    'night' => 'Night Experiences',
    'rural' => 'Rural & Community Tours',
    'shopping' => 'Shopping Tours',
    'thematic' => 'Thematic & Special Interest Tours',
    'wellness' => 'Wellness & Relaxation Tours'
];

$languages_list = ['fr' => 'Français', 'ar' => 'Arabe', 'en' => 'Anglais', 'es' => 'Espagnol', 'de' => 'Allemand', 'it' => 'Italien'];

$is_edit = ($guide !== null);
$title = $is_edit ? 'Modifier le guide' : 'Ajouter un guide';

require_once __DIR__ . '/../../../includes/class-guide-qualification-eligibility.php';
$qualification_rules = new CityToursGuideQualificationEligibility();
$qualification_state = $qualification_rules->get_certification_status($guide ?? ['status' => 'active', 'is_active' => 1]);
$qualification_storage = $qualification_rules->parse_qualifications($guide['qualifications'] ?? null);
$qualification_rows = [];
foreach ($qualification_storage['records'] as $record) {
    if ($record['valid'] && $record['supported']) {
        $qualification_rows[] = $record['entry'] + ['existing_index' => (string) $record['index']];
    }
}
if (is_array($submitted ?? null) && $qualification_storage['valid']) {
    $posted_rows = $submitted['qualifications'] ?? [];
    if (is_array($posted_rows)) {
        $submitted_indexes = [];
        $redisplay = [];
        foreach ($posted_rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach (['existing_index', 'label', 'issuer', 'reference', 'issued_date', 'expiry_date', 'verification_status', 'notes'] as $key) {
                $clean[$key] = isset($row[$key]) && is_scalar($row[$key]) ? (string) $row[$key] : '';
            }
            $clean['verified_at'] = null;
            foreach ($qualification_rows as $saved_row) {
                if ($clean['existing_index'] === $saved_row['existing_index']) {
                    $clean['verified_at'] = $saved_row['verified_at'];
                }
            }
            $submitted_indexes[] = $clean['existing_index'];
            $redisplay[] = $clean;
        }
        foreach ($qualification_rows as $saved_row) {
            if (!in_array($saved_row['existing_index'], $submitted_indexes, true)) $redisplay[] = $saved_row;
        }
        $qualification_rows = $redisplay;
    }
}
$render_qualification_row = static function ($row, $key) {
    $prefix = 'qualifications[' . $key . ']';
    $persisted = ($row['existing_index'] ?? '') !== '';
    ?>
    <fieldset data-guide-qualification style="border:1px solid #c3c4c7;padding:16px;margin:12px 0;">
        <legend><strong>Guide Certification</strong></legend>
        <input type="hidden" name="<?php echo esc_attr($prefix); ?>[type]" value="guide_certification">
        <input type="hidden" name="<?php echo esc_attr($prefix); ?>[existing_index]" value="<?php echo esc_attr($row['existing_index'] ?? ''); ?>">
        <table class="form-table">
            <?php foreach (['label' => 'Label', 'issuer' => 'Issuer', 'reference' => 'Reference', 'issued_date' => 'Issued Date', 'expiry_date' => 'Expiry Date'] as $field => $label): ?>
                <tr><th><label for="qualification-<?php echo esc_attr($key . '-' . $field); ?>"><?php echo esc_html($label); ?></label></th>
                <td><input id="qualification-<?php echo esc_attr($key . '-' . $field); ?>" name="<?php echo esc_attr($prefix . '[' . $field . ']'); ?>" type="<?php echo in_array($field, ['issued_date', 'expiry_date'], true) ? 'date' : 'text'; ?>" value="<?php echo esc_attr($row[$field] ?? ''); ?>" class="regular-text"></td></tr>
            <?php endforeach; ?>
            <tr><th><label for="qualification-<?php echo esc_attr($key); ?>-status">Verification Status</label></th><td>
                <select id="qualification-<?php echo esc_attr($key); ?>-status" name="<?php echo esc_attr($prefix); ?>[verification_status]">
                    <?php foreach (['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected'] as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($row['verification_status'] ?? 'pending', $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="description">No expiry date recorded does not imply permanent legal validity.</p>
            </td></tr>
            <tr><th>Verified At (UTC)</th><td><?php echo esc_html($row['verified_at'] ?? 'Not recorded'); ?></td></tr>
            <tr><th><label for="qualification-<?php echo esc_attr($key); ?>-notes">Internal Notes</label></th><td>
                <textarea id="qualification-<?php echo esc_attr($key); ?>-notes" name="<?php echo esc_attr($prefix); ?>[notes]" rows="3" class="large-text"><?php echo esc_textarea($row['notes'] ?? ''); ?></textarea>
            </td></tr>
        </table>
        <?php if (!$persisted): ?><button type="button" class="button" data-remove-qualification>Remove unsaved qualification</button>
        <?php else: ?><p class="description">Saved history is retained. Use Pending or Rejected instead of deleting a record.</p><?php endif; ?>
    </fieldset>
    <?php
};

// Extraire les données en toute sécurité
$first_name = $is_edit && isset($guide['first_name']) ? $guide['first_name'] : '';
$last_name = $is_edit && isset($guide['last_name']) ? $guide['last_name'] : '';
$email = $is_edit && isset($guide['email']) ? $guide['email'] : '';
$phone = $is_edit && isset($guide['phone']) ? $guide['phone'] : '';
$ville = $is_edit && isset($guide['ville']) ? $guide['ville'] : '';
if (is_array($submitted ?? null)) {
    foreach (['first_name', 'last_name', 'email', 'phone', 'ville'] as $field) {
        if (isset($submitted[$field]) && is_string($submitted[$field])) ${$field} = $submitted[$field];
    }
}

// Gérer les tableaux JSON - CORRECTION ICI
$languages = [];
$categories = []; // ⭐ VARIABLE CORRECTE : $categories PAS $specialties
if ($is_edit) {
    $languages = isset($guide['languages']) && !empty($guide['languages']) ? json_decode($guide['languages'], true) : [];
    $categories = isset($guide['categories']) && !empty($guide['categories']) ? json_decode($guide['categories'], true) : [];
    
    // S'assurer que ce sont des tableaux
    if (!is_array($languages)) $languages = [];
    if (!is_array($categories)) $categories = [];
}
if (is_array($submitted ?? null)) {
    if (isset($submitted['languages']) && is_array($submitted['languages'])) $languages = array_filter($submitted['languages'], 'is_string');
    if (isset($submitted['categories']) && is_array($submitted['categories'])) $categories = array_filter($submitted['categories'], 'is_string');
}

?>

<div class="wrap">
    <h1>🧭 <?php echo $title; ?></h1>
    
    <?php if (!empty($error)): ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
    <form method="post" id="ctb-guide-form" action="<?php echo esc_url(admin_url('admin.php?page=ctb-guides&action=' . ($is_edit ? 'edit&guide_id=' . (int) $guide['guide_id'] : 'add'))); ?>">
        <?php wp_nonce_field('ctb_guide_nonce', 'ctb_guide_nonce'); ?>
        <input type="hidden" name="ctb_save_guide" value="1">
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px;">
            
            <!-- Colonne gauche -->
            <div>
                <h2>Informations personnelles</h2>
                
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="first_name">Prénom *</label></th>
                        <td><input type="text" id="first_name" name="first_name" value="<?php echo esc_attr($first_name); ?>" class="regular-text" required></td>
                    </tr>
                    
                    <tr>
                        <th scope="row"><label for="last_name">Nom *</label></th>
                        <td><input type="text" id="last_name" name="last_name" value="<?php echo esc_attr($last_name); ?>" class="regular-text" required></td>
                    </tr>
                    
                    <tr>
                        <th scope="row"><label for="email">Email</label></th>
                        <td><input type="email" id="email" name="email" value="<?php echo esc_attr($email); ?>" class="regular-text"></td>
                    </tr>
                    
                    <tr>
                        <th scope="row"><label for="phone">Téléphone</label></th>
                        <td><input type="text" id="phone" name="phone" value="<?php echo esc_attr($phone); ?>" class="regular-text"></td>
                    </tr>
                    
                    <tr>
                        <th scope="row"><label for="ville">🏙️ Ville</label></th>
                        <td><input type="text" id="ville" name="ville" value="<?php echo esc_attr($ville); ?>" class="regular-text" placeholder="Ex: Marrakech, Casablanca..."></td>
                    </tr>
                </table>
            </div>
            
            <!-- Colonne droite -->
            <div>
                <h2>Compétences & Spécialités</h2>
                
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="languages">Langues parlées</label></th>
                        <td>
                            <select id="languages" name="languages[]" multiple style="height: 120px; width: 100%;">
                                <?php foreach ($languages_list as $code => $name): ?>
                                    <option value="<?php echo esc_attr($code); ?>" 
                                            <?php echo in_array($code, $languages) ? 'selected' : ''; ?>>
                                        <?php echo esc_html($name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Maintenez Ctrl pour sélectionner plusieurs langues</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row"><label for="categories">Spécialités de tours</label></th>
                        <td>
                            <select id="categories" name="categories[]" multiple style="height: 150px; width: 100%;">
                                <?php foreach ($tour_categories as $code => $name): ?>
                                    <option value="<?php echo esc_attr($name); ?>" 
                                            <?php echo in_array($name, $categories) ? 'selected' : ''; ?>>
                                        <?php echo esc_html($name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Maintenez Ctrl pour sélectionner plusieurs spécialités</p>
                        </td>
                    </tr>
                </table>
            </div>
        </div>
        
        <section aria-labelledby="guide-qualifications-title">
            <h2 id="guide-qualifications-title">Guide Certification / Qualifications</h2>
            <p><strong>Certified Guide:</strong> <?php echo esc_html(CityToursGuideQualificationEligibility::status_label($qualification_state['code'])); ?></p>
            <?php if (!$qualification_storage['valid']): ?>
                <p class="notice notice-warning">Qualification storage is invalid. It is preserved unchanged; qualification editing requires a separate reviewed repair.</p>
            <?php else: ?>
                <?php if (!empty($qualification_storage['records']) || !empty($qualification_rows)): ?>
                    <input type="hidden" id="guide-qualifications-present" name="qualifications_present" value="1">
                <?php endif; ?>
                <div id="guide-qualification-rows">
                    <?php foreach ($qualification_rows as $key => $row) $render_qualification_row($row, $key); ?>
                </div>
                <?php foreach ($qualification_storage['records'] as $record): ?>
                    <?php if (!$record['valid'] || !$record['supported']): ?>
                        <p class="description">History record <?php echo (int) $record['index'] + 1; ?>: <?php echo $record['valid'] ? 'unrecognized type' : 'invalid entry'; ?>. Preserved read-only.</p>
                    <?php endif; ?>
                <?php endforeach; ?>
                <button type="button" class="button" id="add-guide-qualification">Add qualification</button>
            <?php endif; ?>
        </section>
        <p class="submit">
            <?php if ($is_edit): ?>
                <!-- BOUTON MODIFICATION -->
                <button type="submit" class="button button-primary">
                    💾 Mettre à jour le guide
                </button>
                <input type="hidden" name="guide_id" value="<?php echo $guide['guide_id']; ?>">
            <?php else: ?>
                <!-- BOUTON AJOUT -->
                <button type="submit" class="button button-primary">
                    ➕ Ajouter le guide
                </button>
            <?php endif; ?>
            
            <a href="<?php echo admin_url('admin.php?page=ctb-guides'); ?>" class="button">↩️ Retour à la liste</a>
        </p>
    </form>
</div>

<?php
// Keep new-row controls out of the initial form DOM and POST payload.
$new_qualification_markup = '';
if ($qualification_storage['valid']) {
    ob_start();
    $render_qualification_row(['label' => 'Certified Tourist Guide', 'verification_status' => 'pending'], '__ROW__');
    $new_qualification_markup = ob_get_clean();
}
?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const rows = document.getElementById('guide-qualification-rows');
    const add = document.getElementById('add-guide-qualification');
    if (!rows || !add) return;
    const rowMarkup = <?php echo wp_json_encode($new_qualification_markup, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const hasPersistedHistory = <?php echo !empty($qualification_storage['records']) ? 'true' : 'false'; ?>;
    let nextRow = rows.querySelectorAll('[data-guide-qualification]').length;
    function syncMutationMarker() {
        let marker = document.getElementById('guide-qualifications-present');
        const participates = hasPersistedHistory || rows.querySelector('[data-guide-qualification]') !== null;
        if (participates && !marker) {
            marker = document.createElement('input');
            marker.type = 'hidden';
            marker.id = 'guide-qualifications-present';
            marker.name = 'qualifications_present';
            marker.value = '1';
            rows.before(marker);
        } else if (!participates && marker) {
            marker.remove();
        }
    }
    add.addEventListener('click', function() {
        const wrapper = document.createElement('div');
        wrapper.innerHTML = rowMarkup.replace(/__ROW__/g, String(nextRow++));
        rows.appendChild(wrapper.firstElementChild);
        syncMutationMarker();
    });
    rows.addEventListener('click', function(event) {
        const remove = event.target.closest('[data-remove-qualification]');
        if (!remove || !rows.contains(remove)) return;
        const row = remove.closest('[data-guide-qualification]');
        const index = row.querySelector('input[name$="[existing_index]"]');
        if (index && index.value === '') {
            row.remove();
            syncMutationMarker();
        }
    });
});
</script>
