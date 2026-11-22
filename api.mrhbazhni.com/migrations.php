<?php

return [
    'table_storage' => ['table_name' => 'doctrine_migration_versions'],
    'migrations_paths' => ['Mrhbazhni\\ToursApi\\Migrations' => __DIR__.'/migrations'],
    'all_or_nothing' => false,
    'check_database_platform' => true,
];
