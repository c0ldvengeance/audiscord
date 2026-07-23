<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Account migrations are CLI-only.\n");
}

require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/account_schema.php';

try {
    $pdo = create_account_database_connection();
    $migrator = new AccountSchemaMigrator($pdo);
    $migrator->migrate();
    echo "Account database migrations completed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Account database migration failed. No secret values were displayed.\n");
    exit(1);
}
