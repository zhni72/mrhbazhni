<?php
if (getenv('FINAL01_QA') !== '1') exit(90);
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if (!$db->multi_query(file_get_contents(__DIR__ . '/schema.sql.fixture'))) throw new RuntimeException('Fixture schema failed');
do { if ($r = $db->store_result()) $r->free(); } while ($db->more_results() && $db->next_result());
$product = new WC_Product_Simple();
$product->set_name('FINAL01 synthetic City tour'); $product->set_status('publish');
$product->set_regular_price('60'); $product->set_virtual(true); $product->save();
$id = $product->get_id();
$db->query("INSERT INTO tours VALUES (27,'Synthetic City tour',$id,'active',1,12,50,25)");
$db->query("INSERT INTO time_slots VALUES (9,27,'23:00:00','23:59:00','*','active')");
$db->query("INSERT INTO tour_seasonal_pricing VALUES (27,60,30,'Synthetic season','2020-01-01','2099-12-31','active')");
$db->query("INSERT INTO pricing_rules VALUES (27,'group_discount',5,8,10)");
$pages = ['cart' => '[woocommerce_cart]', 'checkout' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"></div><!-- /wp:woocommerce/checkout -->', 'myaccount' => '[woocommerce_my_account]'];
foreach ($pages as $key => $content) {
    $page = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>ucfirst($key),'post_name'=>$key,'post_content'=>$content]);
    update_option('woocommerce_' . $key . '_page_id', $page);
}
$error = activate_plugin('city-tours-booking/city-tours-booking.php');
if (is_wp_error($error)) throw new RuntimeException($error->get_error_message());
echo 'PRODUCT=' . $id . "\n";
