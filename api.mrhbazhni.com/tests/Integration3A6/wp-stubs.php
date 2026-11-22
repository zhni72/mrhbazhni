<?php
// Test-only WordPress/Woo ports backed by real synthetic SQL, not WordPress bootstrap.
if(getenv('APP_ENV')!=='test' || getenv('QA_DB_HOST')!=='api-3a6-db' || getenv('QA_DB_NAME')!=='qa_3a6')throw new RuntimeException('WP harness isolation guard');
define('ABSPATH','/synthetic-wp-only/');define('WP_CLI',true);define('ARRAY_A','ARRAY_A');
function qa_connection():mysqli{return new mysqli(getenv('QA_DB_HOST'),getenv('MARIADB_USER'),getenv('MARIADB_PASSWORD'),getenv('QA_DB_NAME'));}
class QaCommitAckLostConnection extends mysqli {
 public $operation;
 public function commit(int $flags=0,?string $name=null):bool {
  $state=$this->execute_query('SELECT state FROM organized_provisioning_receipts WHERE operation_id=?',[$this->operation])->fetch_row()[0]??null;
  $product=$this->execute_query('SELECT product_id FROM qa_create_candidates WHERE operation_id=?',[$this->operation])->fetch_row()[0]??0;
  $owner=$this->execute_query('SELECT IS_USED_LOCK(?)',['mrhba_org_provision_product_'.$product])->fetch_row()[0]??0;
  $committed=parent::commit($flags,$name);
  if($committed && $state==='SUCCEEDED' && (int)$owner===$this->thread_id)throw new RuntimeException('synthetic_commit_ack_lost');
  return $committed;
 }
}
final class QaPreparedQuery {public $sql;public $args;public function __construct($s,$a){$this->sql=$s;$this->args=$a;}}
final class QaWpdb {
 public $posts='qa_wp_posts';public $postmeta='qa_wp_postmeta';public $terms='qa_wp_terms';public $term_taxonomy='qa_wp_term_taxonomy';public $term_relationships='qa_wp_term_relationships';public $options='qa_wp_options';private $db;
 public function __construct(mysqli $db){$this->db=$db;}
 public function prepare($sql,...$args){return new QaPreparedQuery(preg_replace('/%[sd]/','?',$sql),$args);}
 public function query($q){return $q instanceof QaPreparedQuery?$this->db->execute_query($q->sql,$q->args):$this->db->query($q);}
 public function get_results($q,$mode=null){return $this->query($q)->fetch_all(MYSQLI_ASSOC);}
 public function get_row($q,$mode=null){$r=$this->query($q)->fetch_assoc();return $r?:null;}
 public function get_var($q){return $this->query($q)->fetch_row()[0]??null;}
 public function get_col($q){return array_column($this->query($q)->fetch_all(MYSQLI_NUM),0);}
}
$wpdb=new QaWpdb(new mysqli(getenv('QA_DB_HOST'),'qa_reader',getenv('QA_READER_PASSWORD'),getenv('QA_DB_NAME')));
function get_post_meta($id,$key,$single){global $wpdb;return (string)($wpdb->get_var($wpdb->prepare("SELECT meta_value FROM qa_wp_postmeta WHERE post_id=%d AND meta_key=%s",$id,$key))??'');}
function get_woocommerce_currency(){global $wpdb;return $wpdb->get_var("SELECT option_value FROM qa_wp_options WHERE option_name='woocommerce_currency'");}
function wp_timezone_string(){global $wpdb;return $wpdb->get_var("SELECT option_value FROM qa_wp_options WHERE option_name='timezone_string'");}
function wp_using_ext_object_cache(){return false;}
class QaProduct {
 private $id;public function __construct($id){$this->id=$id;}
 public function get_type(){global $wpdb;return $wpdb->get_var($wpdb->prepare("SELECT t.slug FROM qa_wp_terms t JOIN qa_wp_term_taxonomy tt ON tt.term_id=t.term_id JOIN qa_wp_term_relationships tr ON tr.term_taxonomy_id=tt.term_taxonomy_id WHERE tr.object_id=%d AND tt.taxonomy='product_type'",$this->id));}
 public function get_status(){global $wpdb;return $wpdb->get_var($wpdb->prepare('SELECT post_status FROM qa_wp_posts WHERE ID=%d',$this->id));}
 public function get_price(){return get_post_meta($this->id,'_price',true);}
 public function get_stock_status(){return get_post_meta($this->id,'_stock_status',true);}
 public function is_purchasable(){return $this->get_status()==='publish' && (float)$this->get_price()>0;}
 public function is_in_stock(){return $this->get_stock_status()==='instock';}
}
function wc_get_product($id){global $wpdb;return $wpdb->get_var($wpdb->prepare("SELECT ID FROM qa_wp_posts WHERE ID=%d AND post_type='product'",$id))?new QaProduct($id):false;}
