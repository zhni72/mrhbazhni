<?php
/*
Plugin Name: MRHBA VPS Operational Safety
Description: Scheduled maintenance policy during commercial hold.
*/

defined('ABSPATH') || exit;

/*
 * Scheduled WooCommerce actions remain protected
 * until their commercial effects are qualified.
 */
add_filter(
    'action_scheduler_allow_async_request_runner',
    '__return_false',
    PHP_INT_MAX
);

/*
 * Allow native maintenance events without altering
 * their schedules or deleting deferred events.
 */
add_filter(
    'pre_get_ready_cron_jobs',
    static function ($pre) {
        $allowed = [
            'citytours_cleanup_locks',
            'wp_update_user_counts',
            'wp_privacy_delete_old_export_files',
            'wp_version_check',
            'wp_update_plugins',
            'wp_update_themes',
            'delete_expired_transients',
            'wp_scheduled_auto_draft_delete',
            'recovery_mode_clean_expired_keys',

            'wp_site_health_scheduled_check',
            'wpseo-reindex',
            'wpseo_permalink_structure_check',
            'wpseo_detect_default_seo_data',
            'wpseo_expiring_store_cleanup',
            'wpseo_start_cleanup_indexables'
        ];

        $cron = _get_cron_array();
        $ready = [];
        $now = microtime(true);

        if (!is_array($cron)) {
            return $ready;
        }

        foreach ($cron as $timestamp => $hooks) {
            if ((float)$timestamp > $now) {
                continue;
            }

            foreach ($hooks as $hook => $events) {
                if (in_array($hook, $allowed, true)) {
                    $ready[$timestamp][$hook] = $events;
                }
            }
        }

        return $ready;
    },
    PHP_INT_MAX
);

/*
 * Production code is maintained through
 * controlled releases, not background updates.
 */
add_filter(
    'automatic_updater_disabled',
    '__return_true',
    PHP_INT_MAX
);

/*
 * Production application files are maintained
 * through controlled administrator releases.
 */
add_filter(
    'file_mod_allowed',
    '__return_false',
    PHP_INT_MAX
);

/*
 * Temporary compatibility for the WooCommerce-bundled
 * Action Scheduler past-due notice.
 *
 * Remove after deployment of the upstream formatting fix.
 */
add_filter(
    'ngettext_woocommerce',
    static function (
        $translation,
        $single,
        $plural,
        $number,
        $domain
    ) {
        if (!is_admin()) {
            return $translation;
        }

        if (
            strpos($single, '<strong>Action Scheduler:</strong>') !== 0 ||
            strpos($single, 'past-due action</a> found') === false ||
            strpos($single, '%1$d') === false ||
            strpos($single, '%2$s') === false
        ) {
            return $translation;
        }

        $url = add_query_arg(
            [
                'page'   => 'action-scheduler',
                'status' => 'past-due',
                'order'  => 'asc',
            ],
            admin_url('tools.php')
        );

        return str_replace(
            ['%1$d', '%2$s'],
            [
                (string) absint($number),
                esc_url($url),
            ],
            $translation
        );
    },
    PHP_INT_MAX,
    5
);
