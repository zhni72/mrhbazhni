<?php
if (getenv('FINAL01_QA') !== '1') exit(90);
require '/var/www/html/wp-load.php';
$db=CityToursExternalDB::get_connection();
$count=0;
function proof($ok,$label){if(!$ok)throw new RuntimeException($label);$GLOBALS['count']++;echo "PASS $label\n";}
$schema=new CityToursCityTourSchemaCompatibility($db);
proof(!$schema->table_present('tour_departures'),'1146 is the only optional absence');
$db->query('CREATE TABLE tour_departures(departure_id INT PRIMARY KEY,tour_id INT NOT NULL) ENGINE=InnoDB');
proof($schema->table_present('tour_departures'),'extended capability recognized');
$db->query('ALTER TABLE tour_departures RENAME COLUMN departure_id TO broken_id');
$failed=false;try{$schema->table_present('tour_departures');}catch(RuntimeException $e){$failed=true;}
proof($failed,'1054 is not mistaken for a historical schema');
$db->query('ALTER TABLE tour_departures RENAME COLUMN broken_id TO departure_id');
$db->query("CREATE USER 'final02_limited'@'%' IDENTIFIED BY 'synthetic-final02-only'");
$db->query("GRANT SELECT ON final01_qa.tours TO 'final02_limited'@'%'");
$limited=new mysqli(DB_HOST,'final02_limited','synthetic-final02-only',DB_NAME);
$failed=false;try{(new CityToursCityTourSchemaCompatibility($limited))->table_present('tour_departures');}catch(RuntimeException $e){$failed=true;}
proof($failed,'1142 permission denial is never treated as table absence');
$limited->close();$db->query("DROP USER 'final02_limited'@'%'");
$db->query('DROP TABLE tour_departures');
$db->query("ALTER TABLE tour_seasonal_pricing ADD season_type VARCHAR(16), ADD multiplier DECIMAL(4,2)");
$db->query('CREATE TABLE seasonal_periods(period_name VARCHAR(100),season_type VARCHAR(16),start_month INT,start_day INT,end_month INT,end_day INT,multiplier DECIMAL(4,2)) ENGINE=InnoDB');
$periods=[['Peak New Year','peak',1,1,1,7,1.5],['Low Winter','low',1,8,3,14,.85],['High Spring','high',3,15,5,31,1.2],
    ['Medium Early June','medium',6,1,6,14,1],['Summer Value','low',6,15,9,14,.9],['High Autumn','high',9,15,11,14,1.2],
    ['Medium Late Autumn','medium',11,15,12,19,1],['Peak Festive Season','peak',12,20,12,31,1.5]];
foreach($periods as $p)$schema->statement('INSERT INTO seasonal_periods VALUES (?,?,?,?,?,?,?)',$p)->close();
$p=new WC_Product_Simple();$p->set_name('Synthetic Organized');$p->set_status('publish');$p->set_regular_price('60');$p->save();
update_post_meta($p->get_id(),'_mzh_experience_type','organized_trip');
$db->query("INSERT INTO tours VALUES (28,'Synthetic Organized',".$p->get_id().",'active',1,12,50,25)");
$year=(int)date('Y')+1;
proof(ctb_initialize_future_seasons(1)===1,'historical schema generates the future year');
$rows=$schema->rows('SELECT * FROM tour_seasonal_pricing WHERE YEAR(start_date)=?',[$year]);
proof(count($rows)===8 && array_unique(array_column($rows,'tour_id'))==[27],'only eight classic periods generated; organized excluded without table');
$summer=array_values(array_filter($rows,static fn($r)=>$r['season_name']==='Summer Value'))[0];
proof($summer['adult_price']==='45.00' && $summer['child_price']==='22.50' && $summer['multiplier']==='0.90','period multiplier, standard prices and names preserved');
proof(ctb_initialize_future_seasons(1)===0,'future-year initialization stays idempotent');
$db->query('DELETE FROM tour_seasonal_pricing WHERE YEAR(start_date)='.$year);
$db->query('CREATE TABLE tour_departures(departure_id INT PRIMARY KEY,tour_id INT NOT NULL) ENGINE=InnoDB');
$db->query('INSERT INTO tour_departures VALUES (1,27)');
proof(ctb_initialize_future_seasons(1)===0,'extended inventory excluded even with empty product marker');
proof((int)$db->query('SELECT COUNT(*) n FROM tour_seasonal_pricing WHERE YEAR(start_date)='.$year)->fetch_assoc()['n']===0,'no seasons written for departure inventory');
$db->query('DELETE FROM tour_departures');
update_post_meta($p->get_id(),'_mzh_experience_type','unknown');
$failed=false;try{ctb_initialize_future_seasons(1);}catch(RuntimeException $e){$failed=true;}
proof($failed,'unknown seasonal classification fails closed before insert');
proof((int)$db->query('SELECT COUNT(*) n FROM tour_seasonal_pricing WHERE YEAR(start_date)='.$year)->fetch_assoc()['n']===0,'unknown classification leaves no partial generation');
update_post_meta($p->get_id(),'_mzh_experience_type','organized_trip');
$db->query('RENAME TABLE seasonal_periods TO final02_hidden_periods');
$failed=false;try{ctb_initialize_future_seasons(1);}catch(RuntimeException $e){$failed=true;}
proof($failed,'missing required seasonal_periods is not silently bypassed');
$db->query('RENAME TABLE final02_hidden_periods TO seasonal_periods');
$db->query('DELETE FROM tours WHERE tour_id=28');
$db->query('DELETE FROM booking_locks');$db->query('DELETE FROM reservations');
proof((int)$db->query('SELECT COUNT(*) n FROM reservations')->fetch_assoc()['n']===0,'final reservation rows=0');
proof((int)$db->query('SELECT COUNT(*) n FROM booking_locks')->fetch_assoc()['n']===0,'final hold rows=0');
proof((int)$db->query('SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetch_assoc()['n']===0,'final triggers=0');
echo "FINAL02_SCHEMA_ASSERTIONS=$count PASS\n";
