<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Owner bootstrap is CLI-only.\n");
}

require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/account_repository.php';
require_once dirname(__DIR__) . '/app/console.php';

$password = null;
$password_confirmation = null;

try {
    $username = console_read_line('Owner login username: ');
    $password = console_read_hidden_password('Owner password: ');
    $password_confirmation = console_read_hidden_password('Confirm Owner password: ');
    if (!hash_equals($password, $password_confirmation)) {
        throw new RuntimeException('Owner passwords do not match.');
    }

    $pdo = create_account_database_connection();
    $repository = new AccountRepository($pdo);
    $repository->bootstrapOwner($username, $password);
    echo "Owner account created.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Owner bootstrap failed. No password or password hash was displayed.\n");
    exit(1);
} finally {
    unset($password, $password_confirmation);
}
