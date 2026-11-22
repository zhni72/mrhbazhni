<?php
/** WP-local collector. Invoke in a fresh WP-CLI process, never inside Symfony. */
class CityToursWordPressOperationalFactsReader {
    public function capture(int $product_id): array {
        global $wpdb;
        if(!defined('WP_CLI') || !WP_CLI || !is_object($wpdb) || !function_exists('wc_get_product') || (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()))throw new RuntimeException('wp_capture_context_unavailable');
        $tables=[$wpdb->posts,$wpdb->postmeta,$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships,$wpdb->options];
        foreach($tables as $table){if(!preg_match('/\A[A-Za-z0-9_]+\z/D',$table) || strtoupper((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)))!=='INNODB')throw new RuntimeException('wp_snapshot_unavailable');}
        if((int)$wpdb->get_var('SELECT @@in_transaction')!==0)throw new RuntimeException('nested_wp_transaction');
        foreach(['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ','SET TRANSACTION READ ONLY','START TRANSACTION WITH CONSISTENT SNAPSHOT'] as $sql)if($wpdb->query($sql)===false)throw new RuntimeException('wp_snapshot_unavailable');
        try {
            $row=$wpdb->get_row($wpdb->prepare("SELECT ID,post_status FROM {$wpdb->posts} WHERE ID=%d AND post_type='product'",$product_id),ARRAY_A);
            $options=$wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ('woocommerce_currency','timezone_string')",ARRAY_A);$settings=[];foreach($options as $o){if(isset($settings[$o['option_name']]))throw new RuntimeException('ambiguous_wp_options');$settings[$o['option_name']]=$o['option_value'];}
            $currency=get_woocommerce_currency();$timezone=wp_timezone_string();
            if(($settings['woocommerce_currency']??null)!==$currency || ($settings['timezone_string']??null)!==$timezone || !in_array($timezone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))throw new RuntimeException('wp_options_cache_mismatch');
            $product=wc_get_product($product_id);
            if($row===null){if($product)throw new RuntimeException('wp_product_cache_mismatch');return ['product_exists'=>false,'wc_product_type'=>'','experience_type'=>'','currency'=>$currency,'timezone'=>$timezone,'published'=>false,'purchasable'=>false,'in_stock'=>false,'catalog_price'=>null];}
            $meta=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ('_mzh_experience_type','_price','_stock_status')",$product_id),ARRAY_A);$values=[];foreach($meta as $m){if(array_key_exists($m['meta_key'],$values))throw new RuntimeException('ambiguous_wp_meta');$values[$m['meta_key']]=$m['meta_value'];}
            $types=$wpdb->get_col($wpdb->prepare("SELECT t.slug FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id=tt.term_taxonomy_id WHERE tr.object_id=%d AND tt.taxonomy='product_type'",$product_id));
            if(count($types)!==1 || !$product || $product->get_type()!==$types[0] || $product->get_status()!==$row['post_status'] || (string)$product->get_price()!==($values['_price']??'') || (string)get_post_meta($product_id,'_mzh_experience_type',true)!==($values['_mzh_experience_type']??'') || $product->get_stock_status()!==($values['_stock_status']??''))throw new RuntimeException('wp_product_cache_mismatch');
            $price=(string)$product->get_price();
            if($price!=='' && !preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/D',$price))throw new RuntimeException('wp_price_unrepresentable');
            if($price!==''){$parts=explode('.',$price,2);$price=$parts[0].'.'.str_pad($parts[1]??'',2,'0');}
            return ['product_exists'=>true,'wc_product_type'=>$product->get_type(),'experience_type'=>(string)get_post_meta($product_id,'_mzh_experience_type',true),'currency'=>$currency,'timezone'=>$timezone,'published'=>$product->get_status()==='publish','purchasable'=>(bool)$product->is_purchasable(),'in_stock'=>(bool)$product->is_in_stock(),'catalog_price'=>$price===''?null:$price];
        }finally{$wpdb->query('ROLLBACK');}
    }
}
