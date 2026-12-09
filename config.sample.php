<?php
declare(strict_types=1);

// Template only. The installer writes the real config.php in this same
// shape. If you copy this file to config.php by hand, replace every
// placeholder below and keep the file out of version control.

if (basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
    http_response_code(403);
    exit;
}

return [
    'db' => [
        'host' => 'localhost',
        'port' => null,
        'name' => 'your_database_name',
        'user' => 'your_database_user',
        'pass' => 'CHANGE_ME',
        'password' => 'CHANGE_ME',
    ],
    'db_host' => 'localhost',
    'db_port' => null,
    'db_name' => 'your_database_name',
    'db_user' => 'your_database_user',
    'db_pass' => 'CHANGE_ME',
    'app_secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_SECRET',
    'secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_SECRET',
];
