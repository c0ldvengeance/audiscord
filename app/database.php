<?php

function account_database_read_private_config($config_file)
{
    if (!is_string($config_file) || !is_file($config_file)) {
        return [];
    }

    $buffer_level = ob_get_level();
    try {
        ob_start();
        $config = require $config_file;
        ob_end_clean();
    } catch (Throwable $error) {
        while (ob_get_level() > $buffer_level) {
            ob_end_clean();
        }
        return [];
    }

    return is_array($config) ? $config : [];
}

function account_database_source_value($environment_name, $local_config, $local_key, $environment = null)
{
    if (is_array($environment)) {
        if (array_key_exists($environment_name, $environment)) {
            return $environment[$environment_name];
        }
    } else {
        $environment_value = getenv($environment_name);
        if ($environment_value !== false) {
            return $environment_value;
        }
    }

    return array_key_exists($local_key, $local_config) ? $local_config[$local_key] : '';
}

function account_database_raw_config_from_local($local_config, $environment = null)
{
    $local_config = is_array($local_config) ? $local_config : [];

    return [
        'database_host' => account_database_source_value('ABS_POSTER_DB_HOST', $local_config, 'database_host', $environment),
        'database_port' => account_database_source_value('ABS_POSTER_DB_PORT', $local_config, 'database_port', $environment),
        'database_name' => account_database_source_value('ABS_POSTER_DB_NAME', $local_config, 'database_name', $environment),
        'database_username' => account_database_source_value('ABS_POSTER_DB_USERNAME', $local_config, 'database_username', $environment),
        'database_password' => account_database_source_value('ABS_POSTER_DB_PASSWORD', $local_config, 'database_password', $environment),
    ];
}

function account_database_raw_config($config_file = null, $environment = null)
{
    $config_file = $config_file ?? dirname(__DIR__) . '/config.local.php';
    return account_database_raw_config_from_local(
        account_database_read_private_config($config_file),
        $environment
    );
}

function account_database_value_is_placeholder($value)
{
    return is_string($value)
        && preg_match('/^(?:REPLACE(?:_|$)|PLACEHOLDER(?:_|$)|CHANGE[_-]?ME(?:_|$))/i', trim($value)) === 1;
}

function account_database_config_errors($config)
{
    $errors = [];
    $host = trim((string)($config['database_host'] ?? ''));
    $port = filter_var($config['database_port'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
    $database_name = trim((string)($config['database_name'] ?? ''));
    $database_username = trim((string)($config['database_username'] ?? ''));
    $database_password = $config['database_password'] ?? null;

    if ($host === ''
        || strlen($host) > 255
        || preg_match('/^[A-Za-z0-9._:\[\]-]+$/D', $host) !== 1
        || account_database_value_is_placeholder($host)) {
        $errors[] = 'database_host is missing or invalid.';
    }
    if ($port === false) {
        $errors[] = 'database_port is missing or invalid.';
    }
    if ($database_name === ''
        || strlen($database_name) > 64
        || preg_match('/^[A-Za-z0-9_$-]+$/D', $database_name) !== 1
        || account_database_value_is_placeholder($database_name)) {
        $errors[] = 'database_name is missing or invalid.';
    }
    if ($database_username === ''
        || strlen($database_username) > 128
        || preg_match('/[\x00-\x1F\x7F]/', $database_username)
        || account_database_value_is_placeholder($database_username)) {
        $errors[] = 'database_username is missing or invalid.';
    }
    if (!is_string($database_password)
        || $database_password === ''
        || strlen($database_password) > 1024
        || account_database_value_is_placeholder($database_password)) {
        $errors[] = 'database_password is missing.';
    }

    return $errors;
}

function account_database_config($config_file = null, $environment = null)
{
    $config = account_database_raw_config($config_file, $environment);
    $errors = account_database_config_errors($config);
    if ($errors !== []) {
        throw new RuntimeException(implode(' ', $errors));
    }

    return [
        'host' => trim((string)$config['database_host']),
        'port' => (int)$config['database_port'],
        'name' => trim((string)$config['database_name']),
        'username' => trim((string)$config['database_username']),
        'password' => (string)$config['database_password'],
    ];
}

function account_database_pdo_options()
{
    return [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_PERSISTENT => false,
    ];
}

function account_database_identity(PDO $pdo)
{
    $row = $pdo->query('SELECT DATABASE() AS database_name')->fetch();
    $database_name = is_array($row) ? ($row['database_name'] ?? null) : null;
    if (!is_string($database_name) || $database_name === '') {
        throw new RuntimeException('Account database identity is unavailable.');
    }
    return $database_name;
}

function account_database_advisory_lock_name(PDO $pdo, $purpose)
{
    $purpose = (string)$purpose;
    if (preg_match('/^[a-z0-9_]{1,24}$/D', $purpose) !== 1) {
        throw new InvalidArgumentException('Database lock purpose is invalid.');
    }

    $database_identity = account_database_identity($pdo);
    return 'abs_poster:' . substr(hash('sha256', $database_identity), 0, 24) . ':' . $purpose;
}

function create_account_database_connection($config = null)
{
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('pdo_mysql is not available.');
    }

    $config = is_array($config) ? $config : account_database_config();
    $dsn = 'mysql:host=' . $config['host']
        . ';port=' . (int)$config['port']
        . ';dbname=' . $config['name']
        . ';charset=utf8mb4';

    try {
        $pdo = new PDO(
            $dsn,
            (string)$config['username'],
            (string)$config['password'],
            account_database_pdo_options()
        );
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (Throwable $error) {
        throw new RuntimeException('Account database connection failed.');
    } finally {
        unset($config['password']);
    }

    return $pdo;
}
