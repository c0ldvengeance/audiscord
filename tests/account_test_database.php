<?php

require_once dirname(__DIR__) . '/app/database.php';

function account_test_database_config()
{
    if (getenv('ABS_POSTER_TEST_DB_ENABLED') !== '1'
        || getenv('ABS_POSTER_TEST_DB_DISPOSABLE') !== 'YES') {
        return null;
    }

    $mapping = [
        'host' => 'ABS_POSTER_TEST_DB_HOST',
        'port' => 'ABS_POSTER_TEST_DB_PORT',
        'name' => 'ABS_POSTER_TEST_DB_NAME',
        'username' => 'ABS_POSTER_TEST_DB_USERNAME',
        'password' => 'ABS_POSTER_TEST_DB_PASSWORD',
    ];
    $config = [];
    foreach ($mapping as $key => $environment_name) {
        $value = getenv($environment_name);
        if ($value === false || $value === '') {
            return null;
        }
        $config[$key] = $key === 'port' ? (int)$value : (string)$value;
    }

    if (preg_match('/(?:^|[_-])test(?:[_-]|$)/i', $config['name']) !== 1) {
        return null;
    }
    return $config;
}

function account_test_database_is_empty(PDO $pdo)
{
    $statement = $pdo->query(
        "SELECT TABLE_NAME
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('accounts', 'account_role_guards', 'schema_migrations')"
    );
    return $statement->fetch() === false;
}

function account_test_database_cleanup(PDO $pdo)
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $pdo->exec('DROP TABLE IF EXISTS account_role_guards');
        $pdo->exec('DROP TABLE IF EXISTS accounts');
        $pdo->exec('DROP TABLE IF EXISTS schema_migrations');
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}
