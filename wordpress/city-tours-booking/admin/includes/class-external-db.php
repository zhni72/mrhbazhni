<?php
if (!defined('ABSPATH')) exit;

class CityToursExternalDB {
    private static $connection = null;
    private static $config_loaded = false;
    private static $external_config = null;
    
    public static function get_connection() {
        if (self::$connection === null) {
            // CHARGER LA CONFIG UNE SEULE FOIS
            if (!self::$config_loaded) {
                self::load_config();
            }
            
            if (!self::$external_config) {
                error_log('❌ Config non chargée');
                return false;
            }
            
            self::$connection = new mysqli(
                self::$external_config['host'],
                self::$external_config['username'],
                self::$external_config['password'],
                self::$external_config['database']
            );
            
            if (self::$connection->connect_error) {
                error_log('❌ Erreur connexion: ' . self::$connection->connect_error);
                self::$connection = false;
            } else {
                self::$connection->set_charset(self::$external_config['charset']);
            }
        }
        
        return self::$connection;
    }
    
    private static function load_config() {
        $config_path = plugin_dir_path(__FILE__) . '../config/database-config.php';
        
        if (!file_exists($config_path)) {
            error_log('❌ Fichier config non trouvé: ' . $config_path);
            self::$config_loaded = true;
            return;
        }
        
        require_once $config_path;
        
        if (!class_exists('CityToursDBConfig')) {
            error_log('❌ Classe CityToursDBConfig non trouvée');
            self::$config_loaded = true;
            return;
        }
        
        self::$external_config = CityToursDBConfig::$external_db;
        self::$config_loaded = true;
    }
    
    public static function insert($table, $data) {
        $db = self::get_connection();
        if (!$db) {
            error_log('❌ INSERT: Pas de connexion');
            return false;
        }
        
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        
        $sql = "INSERT INTO $table ($columns) VALUES ($placeholders)";
        
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            error_log('❌ PREPARE: ' . $db->error);
            return false;
        }
        
        // Liaison des paramètres
        $types = '';
        $values = [];
        foreach ($data as $value) {
            $types .= 's'; // Tout en string
            $values[] = $value;
        }
        
        $stmt->bind_param($types, ...$values);
        $result = $stmt->execute();
        
        if ($result) {
            $id = $stmt->insert_id;
            $stmt->close();
            return $id;
        } else {
            error_log('❌ INSERT ÉCHOUÉ: ' . $stmt->error);
            $stmt->close();
            return false;
        }
    }
    
    public static function get_results($sql) {
        $db = self::get_connection();
        if (!$db) {
            error_log('❌ GET_RESULTS: Pas de connexion');
            return [];
        }
        
        $result = $db->query($sql);
        if (!$result) {
            error_log('❌ QUERY: ' . $db->error);
            return [];
        }
        
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
        
        return $rows;
    }
    
    public static function get_row($sql) {
        $results = self::get_results($sql);
        return $results[0] ?? null;
    }
    
    // Méthode pour tester la connexion
    public static function test_connection() {
        $db = self::get_connection();
        
        if (!$db) {
            error_log('❌ Test connexion: ÉCHEC');
            return false;
        }
        
        $result = $db->query("SELECT 1 as test");
        if ($result) {
            return true;
        } else {
            error_log('❌ Test connexion: ' . $db->error);
            return false;
        }
    }
	
	public static function query($sql) {
    $db = self::get_connection();
    if (!$db) {
        error_log('❌ QUERY: Pas de connexion');
        return false;
    }
    
    $result = $db->query($sql);
    
    if ($result === false) {
        error_log('❌ QUERY ÉCHOUÉ: ' . $db->error);
        return false;
    }
    
    return $result;
	
	}
	
	public static function update($table, $data, $where) {
    $db = self::get_connection();
    if (!$db) {
        error_log('❌ UPDATE: Pas de connexion');
        return false;
    }
    
    // Construire la partie SET
    $set_parts = [];
    foreach ($data as $column => $value) {
        $set_parts[] = "$column = ?";
    }
    $set_clause = implode(', ', $set_parts);
    
    // Construire la partie WHERE
    $where_parts = [];
    $where_values = [];
    foreach ($where as $column => $value) {
        $where_parts[] = "$column = ?";
        $where_values[] = $value;
    }
    $where_clause = implode(' AND ', $where_parts);
    
    $sql = "UPDATE $table SET $set_clause WHERE $where_clause";
    
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        error_log('❌ PREPARE UPDATE: ' . $db->error);
        return false;
    }
    
    // Liaison des paramètres (SET + WHERE)
    $types = '';
    $values = [];
    
    // Types et valeurs pour SET
    foreach ($data as $value) {
        $types .= 's'; // Tout en string
        $values[] = $value;
    }
    
    // Types et valeurs pour WHERE
    foreach ($where as $value) {
        $types .= 's'; // Tout en string
        $values[] = $value;
    }
    
    $stmt->bind_param($types, ...$values);
    $result = $stmt->execute();
    
    if ($result) {
        $stmt->close();
        return true;
    } else {
        error_log('❌ UPDATE ÉCHOUÉ: ' . $stmt->error);
        $stmt->close();
        return false;
		}
	}
}
