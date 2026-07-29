<?php

require_once __DIR__ . '/database.php';

const ACCOUNT_SINGLE_OWNER_MIGRATION = '2026072901_single_owner_invariant';

class AccountSchemaMigrationException extends RuntimeException
{
}

function account_single_owner_column_sql()
{
    return <<<'SQL'
ALTER TABLE accounts
    ADD COLUMN owner_singleton TINYINT
        GENERATED ALWAYS AS (CASE WHEN role = 'owner' THEN 1 ELSE NULL END) STORED
SQL;
}

function account_single_owner_index_sql()
{
    return <<<'SQL'
ALTER TABLE accounts
    ADD UNIQUE KEY uq_accounts_single_owner (owner_singleton)
SQL;
}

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
        ACCOUNT_SINGLE_OWNER_MIGRATION => [],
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
        $lock_name = account_database_advisory_lock_name($this->pdo, 'account_schema');
        $lock_statement = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 10) AS acquired');
        $lock_statement->execute(['lock_name' => $lock_name]);
        $lock = $lock_statement->fetch();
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
                $is_applied = $applied->fetch() !== false;

                if ($version === ACCOUNT_SINGLE_OWNER_MIGRATION) {
                    $this->ensureSingleOwnerInvariant();
                    if (!$is_applied) {
                        $record->execute(['version' => $version]);
                    }
                    continue;
                }

                if ($is_applied) {
                    continue;
                }
                foreach ($statements as $statement) {
                    $this->pdo->exec($statement);
                }
                $record->execute(['version' => $version]);
            }
        } catch (Throwable $error) {
            if ($error instanceof AccountSchemaMigrationException) {
                throw $error;
            }
            throw new RuntimeException('Account schema migration failed.');
        } finally {
            try {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute(['lock_name' => $lock_name]);
            } catch (Throwable $ignored) {
            }
        }
    }

    private function ensureSingleOwnerInvariant()
    {
        $this->assertSingleOwnerPreflight();

        $column_state = $this->singleOwnerColumnState();
        $index_state = $this->singleOwnerIndexState();
        if ($column_state === 'incompatible') {
            throw new AccountSchemaMigrationException(
                'Account schema migration recovery required: owner_singleton exists with an incompatible definition; '
                . 'inspect and correct that column manually before retrying.'
            );
        }
        if ($index_state === 'incompatible') {
            throw new AccountSchemaMigrationException(
                'Account schema migration recovery required: uq_accounts_single_owner exists with an incompatible '
                . 'definition; inspect and correct that index manually before retrying.'
            );
        }
        if ($column_state === 'missing' && $index_state !== 'missing') {
            throw new AccountSchemaMigrationException(
                'Account schema migration recovery required: the Owner index exists without its expected generated '
                . 'column; inspect and correct the schema manually before retrying.'
            );
        }

        if ($column_state === 'missing') {
            $this->pdo->exec(account_single_owner_column_sql());
        }

        if ($index_state === 'missing') {
            $this->assertSingleOwnerPreflight();
            try {
                $this->pdo->exec(account_single_owner_index_sql());
            } catch (PDOException $error) {
                $this->assertSingleOwnerPreflight();
                throw $error;
            }
        }

        if ($this->singleOwnerColumnState() !== 'matching'
            || $this->singleOwnerIndexState() !== 'matching') {
            throw new AccountSchemaMigrationException(
                'Account schema migration recovery required: the single-Owner schema objects could not be verified '
                . 'after migration; inspect the schema manually before retrying.'
            );
        }
    }

    private function assertSingleOwnerPreflight()
    {
        $owner_count = (int)$this->pdo
            ->query("SELECT COUNT(*) FROM accounts WHERE role = 'owner'")
            ->fetchColumn();
        if ($owner_count > 1) {
            throw new AccountSchemaMigrationException(
                'Account schema migration blocked: multiple Owner rows exist. Manually determine the single '
                . 'legitimate Owner and resolve the other rows under an approved recovery procedure, then retry; '
                . 'the migration did not change any account roles.'
            );
        }
    }

    private function singleOwnerColumnState()
    {
        $statement = $this->pdo->prepare(
            "SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, EXTRA, GENERATION_EXPRESSION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'accounts'
               AND COLUMN_NAME = 'owner_singleton'"
        );
        $statement->execute();
        $column = $statement->fetch();
        if (!is_array($column)) {
            return 'missing';
        }

        $extra = strtolower(trim(preg_replace('/\s+/', ' ', (string)($column['EXTRA'] ?? ''))));
        $generated_storage_matches = strpos($extra, 'stored generated') !== false
            || strpos($extra, 'persistent generated') !== false;
        $expression = $this->normalizeGenerationExpression(
            (string)($column['GENERATION_EXPRESSION'] ?? '')
        );
        $expected_expression = "case when role = 'owner' then 1 else null end";
        $column_type = strtolower((string)($column['COLUMN_TYPE'] ?? ''));

        return strtolower((string)($column['DATA_TYPE'] ?? '')) === 'tinyint'
            && preg_match('/^tinyint(?:\(\d+\))?$/D', $column_type) === 1
            && strtoupper((string)($column['IS_NULLABLE'] ?? '')) === 'YES'
            && $generated_storage_matches
            && in_array($extra, ['stored generated', 'persistent generated'], true)
            && $expression === $expected_expression
            ? 'matching'
            : 'incompatible';
    }

    private function singleOwnerIndexState()
    {
        $statement = $this->pdo->prepare(
            "SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'accounts'
               AND INDEX_NAME = 'uq_accounts_single_owner'
             ORDER BY SEQ_IN_INDEX"
        );
        $statement->execute();
        $rows = $statement->fetchAll();
        if ($rows === []) {
            return 'missing';
        }
        if (count($rows) !== 1) {
            return 'incompatible';
        }

        $index = $rows[0];
        return (int)($index['NON_UNIQUE'] ?? 1) === 0
            && (int)($index['SEQ_IN_INDEX'] ?? 0) === 1
            && (string)($index['COLUMN_NAME'] ?? '') === 'owner_singleton'
            && ($index['SUB_PART'] ?? null) === null
            && strtoupper((string)($index['INDEX_TYPE'] ?? '')) === 'BTREE'
            ? 'matching'
            : 'incompatible';
    }

    private function normalizeGenerationExpression($expression)
    {
        $expression = strtolower(str_replace('`', '', trim((string)$expression)));
        $expression = preg_replace('/\s+/', ' ', $expression);
        while (strlen($expression) >= 2
            && $expression[0] === '('
            && substr($expression, -1) === ')') {
            $expression = trim(substr($expression, 1, -1));
        }
        $expression = preg_replace(
            "/\\(\\s*role\\s*=\\s*'owner'\\s*\\)/",
            "role = 'owner'",
            $expression
        );
        return trim($expression);
    }
}
