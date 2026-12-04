<?php
if (getenv('FINAL01_QA') !== '1' || !preg_match('/^final01-db-[a-f0-9]+$/', getenv('WORDPRESS_DB_HOST') ?: '')) exit(90);
define('WP_INSTALLING', true);
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install('Final01 isolated QA', 'qa-admin', 'qa@example.invalid', false, '', 'disposable-qa-password');
update_option('woocommerce_currency', 'EUR');
update_option('woocommerce_store_address', 'QA');
update_option('woocommerce_default_country', 'FR');
update_option('timezone_string', 'Europe/Paris');
foreach (['bacs','cheque','cod'] as $gateway) update_option('woocommerce_' . $gateway . '_settings', ['enabled' => 'no']);
update_option('woocommerce_analytics_enabled', 'no');
update_option('woocommerce_allow_tracking', 'no');
update_option('active_plugins', ['woocommerce/woocommerce.php']);
echo "CORE_INSTALLED\n";
