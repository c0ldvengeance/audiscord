<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Account migrations are CLI-only.\n");
}

require_once dirname(__DIR__) . '/app/console.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/account_schema.php';

try {
    console_require_cli();
    $pdo = create_account_database_connection();
    $migrator = new AccountSchemaMigrator($pdo);
    $migrator->migrate();
    echo "Account database migrations completed.\n";
} catch (Throwable $error) {
    $message = $error instanceof AccountSchemaMigrationException
        ? $error->getMessage()
        : 'Account database migration failed.';
    fwrite(STDERR, $message . " No secret values were displayed.\n");
    exit(1);
}
