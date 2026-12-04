<?php
// Synthetic credentials: available only inside the explicitly named QA network.
if (getenv('FINAL01_QA') !== '1' || !preg_match('/^final01-db-[a-f0-9]+$/', getenv('WORDPRESS_DB_HOST') ?: '')) exit(90);
class CityToursDBConfig {
    public static $external_db;
}
CityToursDBConfig::$external_db = [
    'host' => getenv('WORDPRESS_DB_HOST'), 'username' => 'root',
    'password' => 'final01-disposable-only', 'database' => 'final01_qa', 'charset' => 'utf8mb4',
];
