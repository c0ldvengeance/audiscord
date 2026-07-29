<?php

require_once __DIR__ . '/account_test_database.php';
require_once dirname(__DIR__) . '/app/account_repository.php';

$config = account_test_database_config();
$username = $argv[1] ?? '';
$start_at = isset($argv[2]) ? (float)$argv[2] : 0.0;
if ($config === null || $username === '' || $start_at <= 0) {
    fwrite(STDOUT, "ERROR\n");
    exit(2);
}

while (microtime(true) < $start_at) {
    usleep(1000);
}

try {
    $repository = new AccountRepository(create_account_database_connection($config));
    $repository->bootstrapOwner($username, 'test-only-owner-password');
    fwrite(STDOUT, "CREATED\n");
    exit(0);
} catch (RuntimeException $error) {
    if (strpos($error->getMessage(), 'Owner account already exists') !== false) {
        fwrite(STDOUT, "REJECTED\n");
        exit(0);
    }
    fwrite(STDOUT, "ERROR\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDOUT, "ERROR\n");
    exit(2);
}
