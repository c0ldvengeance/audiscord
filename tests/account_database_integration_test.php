<?php

require_once __DIR__ . '/account_test_database.php';
require_once dirname(__DIR__) . '/app/account_schema.php';
require_once dirname(__DIR__) . '/app/account_repository.php';

class AccountDatabaseTestSkipException extends RuntimeException
{
}

$require_database = in_array('--require-database', $argv, true);
$unknown_arguments = array_diff(array_slice($argv, 1), ['--require-database']);
if ($unknown_arguments !== []) {
    fwrite(STDERR, "FAIL: Unknown account integration test argument.\n");
    exit(2);
}

function account_database_test_assert($condition, $label)
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

function account_database_test_throws(callable $callback, $expected_message, $label)
{
    try {
        $callback();
    } catch (RuntimeException $error) {
        account_database_test_assert(
            strpos($error->getMessage(), $expected_message) !== false,
            $label . ' (unexpected error category)'
        );
        return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}

function account_database_test_start_owner_workers()
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('Concurrent process support is unavailable.');
    }

    $worker = __DIR__ . '/account_owner_bootstrap_worker.php';
    $start_at = microtime(true) + 0.75;
    $processes = [];
    foreach (['ConcurrentOwnerA', 'ConcurrentOwnerB'] as $username) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $worker, $username, (string)$start_at],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start concurrent Owner bootstrap worker.');
        }
        fclose($pipes[0]);
        $processes[] = [$process, $pipes];
    }

    $results = [];
    foreach ($processes as [$process, $pipes]) {
        $stdout = trim((string)stream_get_contents($pipes[1]));
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);
        $results[] = [$exit_code, $stdout];
    }
    return $results;
}

$config = account_test_database_config();
if ($config === null) {
    if ($require_database) {
        fwrite(
            STDERR,
            "FAIL: MariaDB account integration tests require an explicitly enabled disposable test database.\n"
        );
        exit(2);
    }
    echo "SKIP: MariaDB account integration tests were not executed; "
        . "an explicitly enabled disposable test database is required.\n";
    exit(0);
}

$pdo = null;
$cleanup_required = false;
$exit_status = 0;
$failure_messages = [];
$tests_completed = false;
$skip_message = null;
try {
    $pdo = create_account_database_connection($config);
    if (!account_test_database_is_empty($pdo)) {
        if ($require_database) {
            throw new RuntimeException(
                'FAIL: MariaDB account integration database is not empty; required tests were not executed.'
            );
        }
        throw new AccountDatabaseTestSkipException(
            'SKIP: MariaDB account integration tests were not executed; the configured database is not empty.'
        );
    }

    $migrator = new AccountSchemaMigrator($pdo);
    $cleanup_required = true;
    $migrator->migrate();
    $migrator->migrate();

    $delete_version = $pdo->prepare('DELETE FROM schema_migrations WHERE version = :version');
    $delete_version->execute(['version' => ACCOUNT_SINGLE_OWNER_MIGRATION]);
    $migrator->migrate();
    $version_check = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = :version');
    $version_check->execute(['version' => ACCOUNT_SINGLE_OWNER_MIGRATION]);
    account_database_test_assert(
        (int)$version_check->fetchColumn() === 1,
        'interrupted migration recovery records an already matching Owner invariant'
    );

    $timezone = $pdo->query('SELECT @@session.time_zone AS session_timezone')->fetch();
    account_database_test_assert(
        ($timezone['session_timezone'] ?? null) === '+00:00',
        'MariaDB session timezone is UTC'
    );
    $schema_lock_name = account_database_advisory_lock_name($pdo, 'account_schema');
    account_database_test_assert(
        strpos($schema_lock_name, 'abs_poster:') === 0
            && strpos($schema_lock_name, $config['name']) === false,
        'advisory lock is application- and database-qualified without exposing the database name'
    );

    $worker_results = account_database_test_start_owner_workers();
    $worker_outputs = array_column($worker_results, 1);
    sort($worker_outputs);
    account_database_test_assert(
        $worker_outputs === ['CREATED', 'REJECTED'],
        'concurrent Owner bootstrap creates exactly one Owner'
    );
    foreach ($worker_results as [$exit_code]) {
        account_database_test_assert($exit_code === 0, 'Owner bootstrap workers exit successfully');
    }

    $owner_count = (int)$pdo->query("SELECT COUNT(*) FROM accounts WHERE role = 'owner'")->fetchColumn();
    account_database_test_assert($owner_count === 1, 'exactly one Owner exists after concurrent bootstrap');

    $repository = new AccountRepository($pdo);
    $owner = $repository->findByNormalizedLoginUsername('ConcurrentOwnerA');
    if ($owner === null) {
        $owner = $repository->findByNormalizedLoginUsername('ConcurrentOwnerB');
    }
    account_database_test_assert(is_array($owner), 'concurrent Owner can be loaded');

    $direct_owner_rejected = false;
    try {
        $statement = $pdo->prepare(
            "INSERT INTO accounts (
                id, login_username, login_username_normalized, password_hash, role, status, approved_at
             ) VALUES (
                :id, 'DirectOwner', 'directowner', :password_hash, 'owner', 'active', CURRENT_TIMESTAMP(6)
             )"
        );
        $statement->execute([
            'id' => bin2hex(random_bytes(16)),
            'password_hash' => account_hash_password('test-only-direct-owner-password'),
        ]);
    } catch (PDOException $error) {
        $direct_owner_rejected = (string)$error->getCode() === '23000'
            && (int)($error->errorInfo[1] ?? 0) === 1062;
    }
    account_database_test_assert(
        $direct_owner_rejected,
        'database unique constraint rejects a direct second Owner insert'
    );

    $registered = $repository->createAccount(
        'SelfRegistrant',
        'test-only-registration-password',
        'SelfAbs'
    );
    account_database_test_assert(
        $registered['role'] === 'user'
            && $registered['status'] === 'pending'
            && $registered['approved_at'] === null
            && $registered['approving_account_id'] === null,
        'safe account creation defaults to pending User without approval metadata'
    );
    account_database_test_assert(
        !array_key_exists('password_hash', $registered),
        'created account records do not expose password hashes'
    );

    $direct_update_rejected = false;
    try {
        $statement = $pdo->prepare("UPDATE accounts SET role = 'owner' WHERE id = :id");
        $statement->execute(['id' => $registered['id']]);
    } catch (PDOException $error) {
        $direct_update_rejected = (string)$error->getCode() === '23000'
            && (int)($error->errorInfo[1] ?? 0) === 1062;
    }
    account_database_test_assert(
        $direct_update_rejected,
        'database unique constraint rejects a direct second Owner update'
    );
    $unchanged_role = $pdo->prepare('SELECT role FROM accounts WHERE id = :id');
    $unchanged_role->execute(['id' => $registered['id']]);
    account_database_test_assert(
        $unchanged_role->fetchColumn() === 'user',
        'failed direct Owner update leaves the original account role unchanged'
    );

    account_database_test_throws(function () use ($repository) {
        $repository->createAccount(
            'LegacyPrivilegedCall',
            'test-only-legacy-password',
            'admin',
            'active'
        );
    }, 'accepts only', 'safe creation rejects legacy privileged arguments');

    account_database_test_throws(function () use ($repository) {
        $repository->createAccountAs(
            'missing-actor',
            'test-only-missing-actor-password',
            'UnauthorizedAdmin',
            'test-only-unauthorized-password',
            'admin',
            'active'
        );
    }, 'not authorized', 'unauthenticated calls cannot create active Admin accounts');
    account_database_test_throws(function () use ($repository, $owner) {
        $repository->createAccountAs(
            $owner['login_username'],
            'test-only-wrong-owner-password',
            'WrongPasswordAdmin',
            'test-only-wrong-password-admin',
            'admin',
            'active'
        );
    }, 'not authorized', 'an actor username without valid credentials grants no authority');

    $super_admin = $repository->createAccountAs(
        $owner['login_username'],
        'test-only-owner-password',
        'SuperManager',
        'test-only-super-password',
        'super_admin',
        'active'
    );
    $admin = $repository->createAccountAs(
        $super_admin['login_username'],
        'test-only-super-password',
        'AdminManager',
        'test-only-admin-password',
        'admin',
        'active'
    );
    $managed_user = $repository->createAccountAs(
        $admin['login_username'],
        'test-only-admin-password',
        'ManagedUser',
        'test-only-managed-password',
        'user',
        'pending'
    );
    account_database_test_assert(
        $super_admin['approving_account_id'] === $owner['id']
            && $admin['approving_account_id'] === $super_admin['id'],
        'active account approval records are derived from authorized actors'
    );
    account_database_test_throws(function () use ($repository, $admin) {
        $repository->createAccountAs(
            $admin['login_username'],
            'test-only-admin-password',
            'PeerAdmin',
            'test-only-peer-password',
            'admin',
            'active'
        );
    }, 'not authorized', 'Admin cannot create a peer Admin');
    account_database_test_throws(function () use ($repository, $super_admin) {
        $repository->createAccountAs(
            $super_admin['login_username'],
            'test-only-super-password',
            'PeerSuper',
            'test-only-peer-super-password',
            'super_admin',
            'pending'
        );
    }, 'not authorized', 'Super Admin cannot create a peer Super Admin');
    account_database_test_throws(function () use ($repository, $owner) {
        $repository->createAccountAs(
            $owner['login_username'],
            'test-only-owner-password',
            'SecondOwnerThroughRepository',
            'test-only-second-owner-password',
            'owner',
            'active'
        );
    }, 'bootstrap command', 'Owner creation remains exclusive to bootstrap');

    account_database_test_throws(function () use ($repository) {
        $repository->createAccount('selfregistrant', 'test-only-duplicate-login');
    }, 'already in use', 'duplicate normalized login usernames are rejected');
    account_database_test_throws(function () use ($repository) {
        $repository->createAccount('DifferentLogin', 'test-only-duplicate-abs', 'selfabs');
    }, 'already in use', 'duplicate normalized linked ABS usernames are rejected');
    account_database_test_throws(function () use ($repository) {
        $insert = new ReflectionMethod($repository, 'insertAccount');
        $insert->setAccessible(true);
        $insert->invoke(
            $repository,
            'IntegrityFailure',
            'test-only-integrity-password',
            'user',
            'active',
            null,
            str_repeat('0', 32)
        );
    }, 'integrity rule', 'unrelated integrity violations are not mislabeled as duplicate accounts');

    $activated_user = $repository->changeStatus($admin['id'], $managed_user['id'], 'active');
    account_database_test_assert(
        $activated_user['status'] === 'active'
            && $activated_user['approving_account_id'] === $admin['id'],
        'authorized status activation records its approver'
    );
    account_database_test_throws(function () use ($repository, $admin, $super_admin) {
        $repository->changeStatus($admin['id'], $super_admin['id'], 'disabled');
    }, 'not authorized', 'Admin cannot change a superior account status');

    $role_candidate = $repository->createAccountAs(
        $super_admin['login_username'],
        'test-only-super-password',
        'RoleCandidate',
        'test-only-role-candidate',
        'user',
        'active'
    );
    $promoted = $repository->changeRole($super_admin['id'], $role_candidate['id'], 'admin');
    account_database_test_assert($promoted['role'] === 'admin', 'Super Admin can promote User to Admin');
    account_database_test_throws(function () use ($repository, $super_admin, $promoted) {
        $repository->changeRole($super_admin['id'], $promoted['id'], 'super_admin');
    }, 'not authorized', 'Super Admin cannot promote an Admin to peer privilege');
    account_database_test_throws(function () use ($repository, $admin, $managed_user) {
        $repository->changeRole($admin['id'], $managed_user['id'], 'admin');
    }, 'not authorized', 'Admin cannot assign roles');

    $pending = $repository->createAccount('PendingLogin', 'test-only-pending-password');
    $disabled = $repository->createAccountAs(
        $owner['login_username'],
        'test-only-owner-password',
        'DisabledLogin',
        'test-only-disabled-password',
        'user',
        'disabled'
    );
    account_database_test_assert(
        $repository->verifyCredentials('UnknownLogin', 'test-only-unknown-password') === null
            && $repository->verifyCredentials($pending['login_username'], 'test-only-pending-password') === null
            && $repository->verifyCredentials($disabled['login_username'], 'test-only-disabled-password') === null,
        'unknown, pending, and disabled credentials are rejected through the dummy-verification path'
    );
    $authenticated = $repository->verifyCredentials('AdminManager', 'test-only-admin-password');
    account_database_test_assert(
        is_array($authenticated) && !array_key_exists('password_hash', $authenticated),
        'successful authentication never returns a password hash'
    );

    $delete_version->execute(['version' => ACCOUNT_SINGLE_OWNER_MIGRATION]);
    $pdo->exec('ALTER TABLE accounts DROP INDEX uq_accounts_single_owner');
    $extra_owner_id = bin2hex(random_bytes(16));
    $extra_owner = $pdo->prepare(
        "INSERT INTO accounts (
            id, login_username, login_username_normalized, password_hash, role, status, approved_at
         ) VALUES (
            :id, 'MigrationConflictOwner', 'migrationconflictowner', :password_hash,
            'owner', 'active', CURRENT_TIMESTAMP(6)
         )"
    );
    $extra_owner->execute([
        'id' => $extra_owner_id,
        'password_hash' => account_hash_password('test-only-migration-conflict-owner'),
    ]);
    account_database_test_throws(function () use ($migrator) {
        $migrator->migrate();
    }, 'multiple Owner rows exist', 'migration fails closed when multiple Owner rows already exist');
    account_database_test_assert(
        (int)$pdo->query("SELECT COUNT(*) FROM accounts WHERE role = 'owner'")->fetchColumn() === 2,
        'multiple-Owner migration failure does not alter account roles'
    );

    $remove_extra_owner = $pdo->prepare('DELETE FROM accounts WHERE id = :id');
    $remove_extra_owner->execute(['id' => $extra_owner_id]);
    $migrator->migrate();

    $delete_version->execute(['version' => ACCOUNT_SINGLE_OWNER_MIGRATION]);
    $pdo->exec('ALTER TABLE accounts DROP INDEX uq_accounts_single_owner');
    $pdo->exec('ALTER TABLE accounts DROP COLUMN owner_singleton');
    $pdo->exec('ALTER TABLE accounts ADD COLUMN owner_singleton TINYINT NULL');
    account_database_test_throws(function () use ($migrator) {
        $migrator->migrate();
    }, 'incompatible definition', 'migration rejects an incompatible Owner singleton column');
    $version_check->execute(['version' => ACCOUNT_SINGLE_OWNER_MIGRATION]);
    account_database_test_assert(
        (int)$version_check->fetchColumn() === 0,
        'incompatible Owner schema is not recorded as migrated'
    );

    $tests_completed = true;
} catch (Throwable $error) {
    if ($error instanceof AccountDatabaseTestSkipException) {
        $skip_message = $error->getMessage();
    } else {
        $exit_status = 1;
        $message = $error->getMessage();
        if (strpos($message, 'FAIL:') !== 0
            && !($error instanceof AccountSchemaMigrationException)) {
            $message = 'FAIL: MariaDB account integration tests encountered an unexpected error.';
        } elseif ($error instanceof AccountSchemaMigrationException) {
            $message = 'FAIL: ' . $message;
        }
        $failure_messages[] = $message;
    }
} finally {
    if ($cleanup_required && $pdo instanceof PDO) {
        try {
            account_test_database_cleanup($pdo);
        } catch (Throwable $cleanup_error) {
            $exit_status = 1;
            $failure_messages[] = 'FAIL: MariaDB integration cleanup failed; disposable test tables may remain.';
        }
    }
}

foreach ($failure_messages as $failure_message) {
    fwrite(STDERR, $failure_message . PHP_EOL);
}
if ($skip_message !== null) {
    echo $skip_message . PHP_EOL;
} elseif ($exit_status === 0 && $tests_completed) {
    echo "PASS: MariaDB account integration tests passed and cleanup completed.\n";
}
exit($exit_status);
