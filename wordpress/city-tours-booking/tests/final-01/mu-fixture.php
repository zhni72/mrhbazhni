<?php
if (getenv('FINAL01_QA') !== '1' || !preg_match('/^final01-db-[a-f0-9]+$/', getenv('WORDPRESS_DB_HOST') ?: '')) exit(90);
add_filter('pre_wp_mail', static function($value, $data) {
    $sent = get_option('final01_mail', []);
    $sent[] = ['to' => $data['to'], 'subject' => $data['subject']];
    update_option('final01_mail', $sent, false);
    return true;
}, 999, 2);
add_action('wp_loaded', static function() {
    if (empty($_GET['final01_action'])) return;
    if (!function_exists('WC')) wp_send_json_error('Woo unavailable', 503);
    if (!WC()->session || !WC()->cart) wc_load_cart();
    WC()->session->set_customer_session_cookie(true);
    $db = CityToursExternalDB::get_connection();
    $action = $_GET['final01_action'];
    if ($action === 'cart_state') WC()->cart->calculate_totals();
    if ($action === 'reset') {
        WC()->cart->empty_cart();
        $db->query('DROP TRIGGER IF EXISTS final01_fail_lock');
        $db->query('DELETE FROM booking_locks'); $db->query('DELETE FROM reservations');
        $db->query("UPDATE tours SET max_capacity=12,status='active'");
        $db->query("UPDATE time_slots SET status='active',week_days='*'");
        $db->query('DELETE FROM tour_departures');
        update_option('final01_mail', []);
    }
    if ($action === 'last_place') $db->query('UPDATE tours SET max_capacity=1');
    if ($action === 'expire') $db->query('UPDATE booking_locks SET expires_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE)');
    if ($action === 'invalid_slot') $db->query("UPDATE time_slots SET status='inactive'");
    if ($action === 'fail_sql') $db->query("CREATE TRIGGER final01_fail_lock BEFORE INSERT ON booking_locks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
    if ($action === 'delete_trigger') $db->query('DROP TRIGGER IF EXISTS final01_fail_lock');
    if ($action === 'organized') $db->query('INSERT INTO tour_departures VALUES (1,27)');
    if ($action === 'order') {
        $data = ['billing_first_name'=>'Synthetic','billing_last_name'=>'Customer','billing_email'=>'qa@example.invalid','billing_phone'=>'+33123456789','billing_country'=>'FR'];
        $id = WC()->checkout()->create_order($data);
        if (is_wp_error($id)) wp_send_json_error(['code' => $id->get_error_code()], 409);
        $order = wc_get_order($id);
        $order->update_status('on-hold');
        wp_send_json_success(['order_id'=>$id,'paid'=>$order->is_paid(),'status'=>$order->get_status()]);
    }
    if ($action === 'cancel') {
        $r = $db->query('SELECT woocommerce_order_id FROM reservations WHERE woocommerce_order_id IS NOT NULL LIMIT 1')->fetch_assoc();
        $order = wc_get_order($r['woocommerce_order_id']);
        $order->update_status('cancelled');
        $order->save();
    }
    $rows = $db->query('SELECT * FROM reservations')->fetch_all(MYSQLI_ASSOC);
    $locks = $db->query('SELECT * FROM booking_locks')->fetch_all(MYSQLI_ASSOC);
    $cart = [];
    foreach (WC()->cart->get_cart() as $key => $item) $cart[] = ['key'=>$key,'quantity'=>$item['quantity'],'reservation_id'=>$item['mrhba_reservation_id']??null,'price'=>$item['data']->get_price()];
    $gateways = array_keys(WC()->payment_gateways()->get_available_payment_gateways());
    wp_send_json_success(['rows'=>$rows,'locks'=>$locks,'cart'=>$cart,'cart_url'=>wc_get_cart_url(),'gateways'=>$gateways,'nonce'=>wp_create_nonce('wc_store_api'),'mail'=>get_option('final01_mail',[])]);
}, 99);
