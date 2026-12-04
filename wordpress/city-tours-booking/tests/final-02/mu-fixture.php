<?php
if (getenv('FINAL01_QA') !== '1' || !preg_match('/^final01-db-[a-f0-9]+$/', getenv('WORDPRESS_DB_HOST') ?: '')) exit(90);
add_filter('pre_wp_mail', static fn()=>true, 999);
add_action('wp_loaded', static function() {
    if (empty($_GET['f02_action'])) return;
    if (!WC()->session || !WC()->cart) wc_load_cart();
    WC()->session->set_customer_session_cookie(true);
    $db = CityToursExternalDB::get_connection();
    $a = $_GET['f02_action'];
    $pid = (int)$db->query('SELECT wc_product_id FROM tours WHERE tour_id=27')->fetch_assoc()['wc_product_id'];
    if ($a === 'reset') {
        WC()->cart->empty_cart();
        $db->query('DROP TRIGGER IF EXISTS final02_fail_lock');
        $db->query('DELETE FROM booking_locks'); $db->query('DELETE FROM reservations');
        $db->query('DELETE FROM tours WHERE tour_id<>27');
        $db->query("UPDATE tours SET max_capacity=12,status='active'");
        if ($db->query("SHOW TABLES LIKE 'tour_departures'")->num_rows) $db->query('DELETE FROM tour_departures');
        delete_post_meta($pid, '_mzh_experience_type');
    }
    if ($a === 'extended') $db->query('CREATE TABLE tour_departures(departure_id INT PRIMARY KEY,tour_id INT NOT NULL) ENGINE=InnoDB');
    if ($a === 'historical') $db->query('DROP TABLE IF EXISTS tour_departures');
    if ($a === 'organized') update_post_meta($pid, '_mzh_experience_type', 'organized_trip');
    if ($a === 'unknown') update_post_meta($pid, '_mzh_experience_type', 'unsupported_type');
    if ($a === 'duplicate') $db->query("INSERT INTO tours SELECT 28,name,wc_product_id,status,min_capacity,max_capacity,base_price_adult,base_price_child FROM tours WHERE tour_id=27");
    if ($a === 'departure') $db->query('INSERT INTO tour_departures VALUES (1,27)');
    if ($a === 'last_place') $db->query('UPDATE tours SET max_capacity=1');
    if ($a === 'fail_sql') $db->query("CREATE TRIGGER final02_fail_lock BEFORE INSERT ON booking_locks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic confidential value MUST_NOT_LOG'");
    if ($a === 'order') {
        $id = WC()->checkout()->create_order(['billing_first_name'=>'Synthetic','billing_last_name'=>'Customer',
            'billing_email'=>'qa@example.invalid','billing_phone'=>'+33123456789','billing_country'=>'FR']);
        if (is_wp_error($id)) wp_send_json_error(['code'=>$id->get_error_code()],409);
        $o = wc_get_order($id);
        wp_send_json_success(['order_id'=>$id,'paid'=>$o->is_paid(),'status'=>$o->get_status()]);
    }
    if ($a === 'state') WC()->cart->calculate_totals();
    $cart = [];
    foreach (WC()->cart->get_cart() as $key=>$item) $cart[]=['key'=>$key,'quantity'=>$item['quantity'],'price'=>$item['data']->get_price()];
    wp_send_json_success(['rows'=>$db->query('SELECT * FROM reservations')->fetch_all(MYSQLI_ASSOC),
        'locks'=>$db->query('SELECT * FROM booking_locks')->fetch_all(MYSQLI_ASSOC),'cart'=>$cart,
        'checkout_url'=>wc_get_checkout_url(),'nonce'=>wp_create_nonce('wc_store_api'),
        'gateways'=>array_keys(WC()->payment_gateways()->get_available_payment_gateways())]);
},99);
