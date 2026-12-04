<?php
if (getenv('FINAL01_QA') !== '1' || !preg_match('/^final01-db-[a-f0-9]+$/', getenv('WORDPRESS_DB_HOST') ?: '')) exit(90);
define('DB_NAME', 'final01_qa');
define('DB_USER', 'root');
define('DB_PASSWORD', 'final01-disposable-only');
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HOME', getenv('FINAL01_URL'));
define('WP_SITEURL', getenv('FINAL01_URL'));
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', '/tmp/final01-wp.log');
define('WP_ENVIRONMENT_TYPE', 'local');
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key) {
    define($key, hash('sha256', 'disposable-final01-only-' . $key));
}
$table_prefix = 'qa_';
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
