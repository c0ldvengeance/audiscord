<?php

require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/account_model.php';
require_once dirname(__DIR__) . '/app/account_schema.php';
require_once dirname(__DIR__) . '/app/console.php';

function account_foundation_assert($condition, $label)
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
}

function account_foundation_throws($callback, $label)
{
    try {
        $callback();
    } catch (Throwable $error) {
        return;
    }
    fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
    exit(1);
}

account_foundation_assert(
    account_normalize_login_username('  Example.User  ') === 'example.user',
    'login usernames normalize case-insensitively'
);
account_foundation_throws(function () {
    account_normalize_login_username('invalid user');
}, 'invalid login usernames are rejected');

$password = 'test-only-long-password';
$hash = account_hash_password($password);
account_foundation_assert($hash !== $password, 'passwords are hashed');
account_foundation_assert(account_verify_password($password, $hash), 'valid passwords verify');
account_foundation_assert(!account_verify_password('wrong-password', $hash), 'invalid passwords do not verify');

foreach (ACCOUNT_ROLES as $role) {
    account_foundation_assert(account_validate_role($role) === $role, 'valid role ' . $role);
}
foreach (ACCOUNT_STATUSES as $status) {
    account_foundation_assert(account_validate_status($status) === $status, 'valid status ' . $status);
}
account_foundation_throws(function () {
    account_validate_role('root');
}, 'invalid roles are rejected');
account_foundation_throws(function () {
    account_validate_status('locked');
}, 'invalid statuses are rejected');

account_foundation_assert(account_status_can_authenticate('active'), 'active accounts can authenticate');
account_foundation_assert(!account_status_can_authenticate('pending'), 'pending accounts cannot authenticate');
account_foundation_assert(!account_status_can_authenticate('disabled'), 'disabled accounts cannot authenticate');

account_foundation_assert(
    account_role_transition_allowed('super_admin', 'user', 'admin'),
    'Super Admin can promote User to Admin'
);
account_foundation_assert(
    !account_role_transition_allowed('admin', 'user', 'admin'),
    'Admin cannot assign roles'
);
account_foundation_assert(
    account_role_transition_allowed('owner', 'admin', 'super_admin'),
    'Owner can assign Super Admin'
);
account_foundation_assert(
    !account_role_transition_allowed('owner', 'owner', 'super_admin'),
    'Owner cannot be demoted'
);
account_foundation_assert(
    !account_role_transition_allowed('owner', 'super_admin', 'owner'),
    'a second Owner cannot be assigned'
);

$migrations = account_schema_migrations();
$migration_sql = implode("\n", array_merge(...array_values($migrations)))
    . "\n" . account_single_owner_column_sql()
    . "\n" . account_single_owner_index_sql();
account_foundation_assert(strpos($migration_sql, 'CREATE TABLE IF NOT EXISTS accounts') !== false, 'accounts migration is idempotent');
account_foundation_assert(strpos($migration_sql, 'uq_accounts_login_normalized') !== false, 'normalized login has a unique constraint');
account_foundation_assert(strpos($migration_sql, 'uq_accounts_linked_abs_normalized') !== false, 'linked ABS username has a unique constraint');
account_foundation_assert(strpos($migration_sql, 'account_role_guards') !== false, 'single-Owner guard table exists');
account_foundation_assert(
    strpos($migration_sql, 'GENERATED ALWAYS AS') !== false
        && strpos($migration_sql, 'uq_accounts_single_owner') !== false,
    'single-Owner generated-column unique constraint is declared'
);
account_foundation_assert(strpos($migration_sql, 'Audiobookshelf') === false, 'schema stores no Audiobookshelf password');

$invalid_config = [
    'database_host' => '',
    'database_port' => 0,
    'database_name' => '',
    'database_username' => '',
    'database_password' => '',
];
$config_errors = implode(' ', account_database_config_errors($invalid_config));
account_foundation_assert(strpos($config_errors, 'database_host') !== false, 'configuration errors name missing settings');
account_foundation_assert(strpos($config_errors, 'test-only-secret') === false, 'configuration errors contain no secret value');

$placeholder_config = [
    'database_host' => 'REPLACE_WITH_DATABASE_HOST',
    'database_port' => 3306,
    'database_name' => 'REPLACE_WITH_DATABASE_NAME',
    'database_username' => 'REPLACE_WITH_DATABASE_USERNAME',
    'database_password' => 'REPLACE_WITH_DATABASE_PASSWORD',
];
account_foundation_assert(
    count(account_database_config_errors($placeholder_config)) === 4,
    'example database placeholders are rejected'
);

$dsn_injection_config = [
    'database_host' => 'localhost;unix_socket=/tmp/mysql.sock',
    'database_port' => 3306,
    'database_name' => 'abs_poster_accounts',
    'database_username' => 'abs_poster',
    'database_password' => 'test-only-secret',
];
account_foundation_assert(
    in_array('database_host is missing or invalid.', account_database_config_errors($dsn_injection_config), true),
    'database host rejects DSN delimiters'
);

$valid_database_config = account_database_config('/file/does/not/exist', [
    'ABS_POSTER_DB_HOST' => '127.0.0.1',
    'ABS_POSTER_DB_PORT' => '3306',
    'ABS_POSTER_DB_NAME' => 'abs_poster_accounts',
    'ABS_POSTER_DB_USERNAME' => 'abs_poster',
    'ABS_POSTER_DB_PASSWORD' => 'test-only-secret',
]);
account_foundation_assert($valid_database_config['host'] === '127.0.0.1', 'environment database host is accepted');
account_foundation_assert($valid_database_config['port'] === 3306, 'environment database port is normalized');
account_foundation_assert(
    account_database_raw_config_from_local(
        ['database_host' => 'local.example'],
        ['ABS_POSTER_DB_HOST' => 'environment.example']
    )['database_host'] === 'environment.example',
    'environment database settings override local configuration'
);

$pdo_options = account_database_pdo_options();
account_foundation_assert($pdo_options[PDO::ATTR_ERRMODE] === PDO::ERRMODE_EXCEPTION, 'PDO exceptions are enabled');
account_foundation_assert($pdo_options[PDO::ATTR_EMULATE_PREPARES] === false, 'emulated prepares are disabled');
account_foundation_assert($pdo_options[PDO::ATTR_DEFAULT_FETCH_MODE] === PDO::FETCH_ASSOC, 'associative fetch mode is enabled');
account_foundation_assert($pdo_options[PDO::ATTR_PERSISTENT] === false, 'persistent connections are disabled');

$public_account = account_public_record([
    'id' => 'test-id',
    'password_hash' => $hash,
    'owner_singleton' => null,
]);
account_foundation_assert(
    !array_key_exists('password_hash', $public_account)
        && !array_key_exists('owner_singleton', $public_account),
    'public account records remove authentication and schema-only fields'
);
account_foundation_assert(
    account_verify_password('not-the-dummy-password', account_dummy_password_hash()) === false,
    'dummy password hash performs normal password verification'
);

account_foundation_throws(function () {
    console_require_cli('fpm-fcgi');
}, 'web execution is refused by the shared CLI guard');
console_require_cli('cli');

$test_owner_password = 'test-only-owner-password';
putenv('ABS_POSTER_OWNER_PASSWORD=' . $test_owner_password);
[$environment_password, $environment_confirmation] = console_read_owner_password_pair();
account_foundation_assert(
    hash_equals($test_owner_password, $environment_password)
        && hash_equals($environment_password, $environment_confirmation),
    'non-interactive Owner password is consumed once without a second read'
);
account_foundation_assert(
    getenv('ABS_POSTER_OWNER_PASSWORD') === false,
    'non-interactive Owner password is removed from the process environment after consumption'
);
unset($test_owner_password, $environment_password, $environment_confirmation);

echo "Account foundation unit tests passed without a database connection.\n";
