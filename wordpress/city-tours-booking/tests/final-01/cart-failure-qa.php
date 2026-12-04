<?php
/** Focused error-boundary test: no WP bootstrap, connection or persistent state. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(90);
define('ABSPATH', __DIR__ . '/');
function add_action(...$args) {}
function add_filter(...$args) {}
function is_admin() {return false;}
function __($s,...$args) {return $s;}
function wc_add_notice($message,$type) {$GLOBALS['notices'][]=$message;}
class CityToursCityBookingTransaction {
    public static $valid=false;
    public static $calls=0;
    public static function session_id(){return 'synthetic';}
    public function validate_cart(...$args){self::$calls++;if(!self::$valid)throw new RuntimeException('private failure detail');return ['total_price'=>216];}
}
class Final01Product {
    public $price=60;
    public function set_price($price){$this->price=$price;}
}
class Final01Cart {
    public $cart_contents;
    public function __construct($item){$this->cart_contents=['synthetic'=>$item];}
    public function get_cart(){return $this->cart_contents;}
    public function remove_cart_item($key){unset($this->cart_contents[$key]);return true;}
    public function set_quantity(...$args){}
}
require dirname(__DIR__,2).'/admin/wc-integration/class-wc-booking-cart-meta.php';
$checks=0;
function check($value,$label){if(!$value)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
$item=['mrhba_custom_price'=>0.01,'mrhba_reservation_id'=>1,'mrhba_token'=>str_repeat('a',32),'product_id'=>10,'quantity'=>1,'data'=>new Final01Product()];
$cart=new Final01Cart($item);
CityTours_WC_Booking_Cart_Meta::get_instance()->apply_custom_price($cart);
check($cart->get_cart()===[],'failed revalidation removes unpayable cart item');
check(count($GLOBALS['notices'])===1 && !str_contains($GLOBALS['notices'][0],'private'),'controlled notice does not expose backend error');
CityToursCityBookingTransaction::$valid=true;
$cart=new Final01Cart($item);
CityTours_WC_Booking_Cart_Meta::get_instance()->apply_custom_price($cart);
check($item['data']->price===216.0 || $item['data']->price===216,'valid price still comes from server reservation');
$item['mrhba_booking_type']='organized_trip';$before=CityToursCityBookingTransaction::$calls;
CityTours_WC_Booking_Cart_Meta::get_instance()->apply_custom_price(new Final01Cart($item));
check(CityToursCityBookingTransaction::$calls===$before,'Organized price path never enters City revalidation');
echo "CART_FAILURE_ASSERTIONS=$checks PASS\n";
