<?php

function account_schema_migrations()
{
    return [
        '2026072301_initial_accounts' => [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS accounts (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    login_username VARCHAR(64) NOT NULL,
    login_username_normalized VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role ENUM('user', 'admin', 'super_admin', 'owner') NOT NULL,
    status ENUM('pending', 'active', 'disabled') NOT NULL,
    linked_abs_username VARCHAR(255) NULL,
    linked_abs_username_normalized VARCHAR(255) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    approved_at DATETIME(6) NULL,
    approving_account_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_login_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_accounts_login_normalized (login_username_normalized),
    UNIQUE KEY uq_accounts_linked_abs_normalized (linked_abs_username_normalized),
    KEY ix_accounts_role_status (role, status),
    KEY ix_accounts_approving_account (approving_account_id),
    CONSTRAINT fk_accounts_approving_account
        FOREIGN KEY (approving_account_id) REFERENCES accounts (id)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS account_role_guards (
    guard_name VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (guard_name),
    UNIQUE KEY uq_account_role_guards_account (account_id),
    CONSTRAINT fk_account_role_guards_account
        FOREIGN KEY (account_id) REFERENCES accounts (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
SQL,
        ],
    ];
}

class AccountSchemaMigrator
{
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function migrate()
    {
        $lock = $this->pdo->query("SELECT GET_LOCK('abs_poster_account_schema', 10) AS acquired")->fetch();
        if (!is_array($lock) || (int)($lock['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Account schema migration is already running.');
        }

        try {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                    PRIMARY KEY (version)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );

            $applied = $this->pdo->prepare('SELECT version FROM schema_migrations WHERE version = :version');
            $record = $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:version)');

            foreach (account_schema_migrations() as $version => $statements) {
                $applied->execute(['version' => $version]);
                if ($applied->fetch()) {
                    continue;
                }
                foreach ($statements as $statement) {
                    $this->pdo->exec($statement);
                }
                $record->execute(['version' => $version]);
            }
        } catch (Throwable $error) {
            throw new RuntimeException('Account schema migration failed.');
        } finally {
            try {
                $this->pdo->query("SELECT RELEASE_LOCK('abs_poster_account_schema')");
            } catch (Throwable $ignored) {
            }
        }
    }
}
