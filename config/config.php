<?php
// config/config.php
return [
    'app_name' => 'CISCO Kit scolaire',
    'base_url' => '', // laissé vide : url() utilise des liens relatifs
    'timezone' => 'Indian/Antananarivo',
    'database' => [
        'host'     => getenv('DB_HOST') ?: '127.0.0.1',
        'port'     => getenv('DB_PORT') ?: '3306',
        'name'     => getenv('DB_NAME') ?: 'cisco_kits',
        'user'     => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
    ],
];