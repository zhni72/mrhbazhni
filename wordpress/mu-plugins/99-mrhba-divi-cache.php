<?php
/** Candidate MU configuration. Manual release only, never a public probe. */
defined('ABSPATH') || exit;
if (defined('ET_CORE_CACHE_DIR') || defined('ET_CORE_CACHE_DIR_URL')) return;
$mrhba_uploads = wp_get_upload_dir();
$mrhba_shared_uploads = '/srv/mrhba/shared/wordpress/uploads';
$mrhba_divi_cache = $mrhba_shared_uploads . '/et-cache';
if (!empty($mrhba_uploads['error'])
    || realpath($mrhba_uploads['basedir']) !== $mrhba_shared_uploads
    || !is_dir($mrhba_divi_cache) || !is_writable($mrhba_divi_cache)) {
    error_log('[MRHBA] Divi shared cache is not ready; no unsafe fallback configured.');
    return;
}
define('ET_CORE_CACHE_DIR', $mrhba_divi_cache);
define('ET_CORE_CACHE_DIR_URL', rtrim($mrhba_uploads['baseurl'], '/') . '/et-cache');
unset($mrhba_uploads, $mrhba_shared_uploads, $mrhba_divi_cache);
