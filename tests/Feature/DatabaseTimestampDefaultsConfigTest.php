<?php

it('pins explicit timestamp defaults on every mysql-family connection session', function (string $connection) {
    $config = require base_path('config/database.php');
    $initCommand = PHP_VERSION_ID >= 80500 ? Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;

    expect($config['connections'][$connection]['options'])
        ->toHaveKey($initCommand)
        ->and($config['connections'][$connection]['options'][$initCommand])
        ->toBe('SET SESSION explicit_defaults_for_timestamp=1');
})->with(['mysql', 'mariadb']);
