<?php

require_once __DIR__ . '/account_model.php';
require_once __DIR__ . '/database.php';

class AccountBootstrapException extends RuntimeException
{
}

class AccountRepository
{
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function createAccount(
        $login_username,
        $password,
        $linked_abs_username = null
    ) {
        if (func_num_args() > 3) {
            throw new InvalidArgumentException(
                'Safe account creation accepts only login, password, and an optional linked ABS username.'
            );
        }
        return $this->insertAccount(
            $login_username,
            $password,
            'user',
            'pending',
            $linked_abs_username,
            null
        );
    }

    public function createAccountAs(
        $actor_login_username,
        $actor_password,
        $login_username,
        $password,
        $role = 'user',
        $status = 'pending',
        $linked_abs_username = null
    ) {
        $role = account_validate_role($role);
        $status = account_validate_status($status);
        if ($role === 'owner') {
            throw new RuntimeException('Owner accounts require the private bootstrap command.');
        }

        $this->pdo->beginTransaction();
        try {
            try {
                $actor = $this->findAuthenticationRecord($actor_login_username, true);
            } catch (InvalidArgumentException $error) {
                account_verify_password($actor_password, account_dummy_password_hash());
                throw new RuntimeException('Account creation is not authorized.');
            }
            $actor_is_active = is_array($actor)
                && account_status_can_authenticate($actor['status'] ?? '');
            $verification_hash = $actor_is_active
                ? ($actor['password_hash'] ?? '')
                : account_dummy_password_hash();
            $actor_authenticated = account_verify_password($actor_password, $verification_hash);
            if (is_array($actor)) {
                unset($actor['password_hash']);
            }
            unset($verification_hash);
            if (!$actor_is_active
                || !$actor_authenticated
                || !account_role_can_manage($actor['role'] ?? '', $role)) {
                throw new RuntimeException('Account creation is not authorized.');
            }

            $approving_account_id = $status === 'active' ? $actor['id'] : null;
            $account = $this->insertAccount(
                $login_username,
                $password,
                $role,
                $status,
                $linked_abs_username,
                $approving_account_id
            );
            $this->pdo->commit();
            return $account;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof RuntimeException) {
                throw $error;
            }
            throw new RuntimeException('Account creation failed.');
        } finally {
            unset($actor_password, $password, $verification_hash);
        }
    }

    private function insertAccount(
        $login_username,
        $password,
        $role,
        $status,
        $linked_abs_username,
        $approving_account_id
    ) {
        $id = bin2hex(random_bytes(16));
        $login_normalized = account_normalize_login_username($login_username);
        $abs_normalized = account_normalize_abs_username($linked_abs_username);
        $password_hash = account_hash_password($password);
        $approved_at = $status === 'active' ? gmdate('Y-m-d H:i:s.u') : null;

        $sql = 'INSERT INTO accounts (
                    id, login_username, login_username_normalized, password_hash,
                    role, status, linked_abs_username, linked_abs_username_normalized,
                    approved_at, approving_account_id
                ) VALUES (
                    :id, :login_username, :login_normalized, :password_hash,
                    :role, :status, :linked_abs_username, :linked_abs_normalized,
                    :approved_at, :approving_account_id
                )';

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'id' => $id,
                'login_username' => trim((string)$login_username),
                'login_normalized' => $login_normalized,
                'password_hash' => $password_hash,
                'role' => $role,
                'status' => $status,
                'linked_abs_username' => $linked_abs_username === null ? null : trim((string)$linked_abs_username),
                'linked_abs_normalized' => $abs_normalized,
                'approved_at' => $approved_at,
                'approving_account_id' => $approving_account_id,
            ]);
        } catch (PDOException $error) {
            $constraint = $this->integrityConstraint($error);
            if (in_array($constraint, [
                'uq_accounts_login_normalized',
                'uq_accounts_linked_abs_normalized',
            ], true)) {
                throw new RuntimeException('login_username or linked_abs_username is already in use.');
            }
            if ($this->isIntegrityError($error)) {
                throw new RuntimeException('Account creation violated a database integrity rule.');
            }
            throw new RuntimeException('Account creation failed.');
        } finally {
            unset($password, $password_hash);
        }

        return $this->findById($id);
    }

    public function bootstrapOwner($login_username, $password)
    {
        $id = bin2hex(random_bytes(16));
        $login_normalized = account_normalize_login_username($login_username);
        $password_hash = account_hash_password($password);
        $lock_name = account_database_advisory_lock_name($this->pdo, 'owner_bootstrap');
        $lock_acquired = false;

        try {
            $lock_statement = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 10) AS acquired');
            $lock_statement->execute(['lock_name' => $lock_name]);
            $lock = $lock_statement->fetch();
            if (!is_array($lock) || (int)($lock['acquired'] ?? 0) !== 1) {
                throw new RuntimeException('Owner bootstrap is already running.');
            }
            $lock_acquired = true;

            $this->pdo->beginTransaction();
            $guard = $this->pdo->prepare(
                "SELECT account_id FROM account_role_guards WHERE guard_name = 'owner' FOR UPDATE"
            );
            $guard->execute();
            if ($guard->fetch()) {
                throw new AccountBootstrapException('Owner account already exists.');
            }

            $existing = $this->pdo->query("SELECT id FROM accounts WHERE role = 'owner' FOR UPDATE")->fetch();
            if ($existing) {
                throw new AccountBootstrapException('Owner account already exists.');
            }

            $account = $this->pdo->prepare(
                "INSERT INTO accounts (
                    id, login_username, login_username_normalized, password_hash,
                    role, status, approved_at
                ) VALUES (
                    :id, :login_username, :login_normalized, :password_hash,
                    'owner', 'active', CURRENT_TIMESTAMP(6)
                )"
            );
            try {
                $account->execute([
                    'id' => $id,
                    'login_username' => trim((string)$login_username),
                    'login_normalized' => $login_normalized,
                    'password_hash' => $password_hash,
                ]);
            } catch (PDOException $error) {
                $constraint = $this->integrityConstraint($error);
                if ($constraint === 'uq_accounts_single_owner') {
                    throw new AccountBootstrapException('Owner account already exists.');
                }
                if ($constraint === 'uq_accounts_login_normalized') {
                    throw new AccountBootstrapException('login_username is already in use.');
                }
                if ($this->isIntegrityError($error)) {
                    throw new AccountBootstrapException(
                        'Owner bootstrap failed due to an account integrity rule.'
                    );
                }
                throw $error;
            }

            $owner_guard = $this->pdo->prepare(
                "INSERT INTO account_role_guards (guard_name, account_id) VALUES ('owner', :account_id)"
            );
            try {
                $owner_guard->execute(['account_id' => $id]);
            } catch (PDOException $error) {
                $constraint = $this->integrityConstraint($error);
                if (in_array($constraint, [
                    'PRIMARY',
                    'uq_account_role_guards_account',
                ], true)) {
                    throw new AccountBootstrapException('Owner account already exists.');
                }
                if ($this->isIntegrityError($error)) {
                    throw new AccountBootstrapException(
                        'Owner bootstrap failed due to an Owner-guard integrity rule.'
                    );
                }
                throw $error;
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof AccountBootstrapException) {
                throw $error;
            }
            throw new RuntimeException('Owner bootstrap failed.');
        } finally {
            if ($lock_acquired) {
                try {
                    $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                    $release->execute(['lock_name' => $lock_name]);
                } catch (Throwable $ignored) {
                }
            }
            unset($password, $password_hash);
        }

        return $this->findById($id);
    }

    public function findById($id)
    {
        $statement = $this->pdo->prepare('SELECT * FROM accounts WHERE id = :id');
        $statement->execute(['id' => (string)$id]);
        $account = $statement->fetch();
        return account_public_record($account);
    }

    public function findByNormalizedLoginUsername($username)
    {
        $normalized = account_normalize_login_username($username);
        $statement = $this->pdo->prepare(
            'SELECT * FROM accounts WHERE login_username_normalized = :login_username_normalized'
        );
        $statement->execute(['login_username_normalized' => $normalized]);
        $account = $statement->fetch();
        return account_public_record($account);
    }

    public function verifyCredentials($username, $password)
    {
        try {
            $account = $this->findAuthenticationRecord($username);
        } catch (InvalidArgumentException $error) {
            account_verify_password($password, account_dummy_password_hash());
            return null;
        }

        $active = is_array($account)
            && account_status_can_authenticate($account['status'] ?? '');
        $verification_hash = $active
            ? ($account['password_hash'] ?? '')
            : account_dummy_password_hash();
        $password_matches = account_verify_password($password, $verification_hash);
        if (!$active || !$password_matches) {
            unset($account, $verification_hash);
            return null;
        }
        $public_account = account_public_record($account);
        unset($account, $verification_hash);
        return $public_account;
    }

    public function changeRole($actor_id, $target_id, $new_role)
    {
        $new_role = account_validate_role($new_role);
        return $this->mutateAccount($actor_id, $target_id, function ($actor, $target) use ($new_role) {
            if (!account_role_transition_allowed(
                $actor['role'],
                $target['role'],
                $new_role,
                hash_equals((string)$actor['id'], (string)$target['id'])
            )) {
                throw new RuntimeException('Role transition is not authorized.');
            }

            $statement = $this->pdo->prepare(
                'UPDATE accounts
                 SET role = :role, auth_version = auth_version + 1
                 WHERE id = :id'
            );
            $statement->execute(['role' => $new_role, 'id' => $target['id']]);
        });
    }

    public function changeStatus($actor_id, $target_id, $new_status)
    {
        $new_status = account_validate_status($new_status);
        return $this->mutateAccount($actor_id, $target_id, function ($actor, $target) use ($new_status) {
            $is_self = hash_equals((string)$actor['id'], (string)$target['id']);
            if ($is_self
                || $target['role'] === 'owner'
                || !account_role_can_manage($actor['role'], $target['role'])
                || $target['status'] === $new_status) {
                throw new RuntimeException('Status transition is not authorized.');
            }

            $approved_at = $new_status === 'active' ? gmdate('Y-m-d H:i:s.u') : null;
            $approving_id = $new_status === 'active' ? $actor['id'] : null;
            $statement = $this->pdo->prepare(
                'UPDATE accounts
                 SET status = :status,
                     approved_at = :approved_at,
                     approving_account_id = :approving_account_id,
                     auth_version = auth_version + 1
                 WHERE id = :id'
            );
            $statement->execute([
                'status' => $new_status,
                'approved_at' => $approved_at,
                'approving_account_id' => $approving_id,
                'id' => $target['id'],
            ]);
        });
    }

    private function mutateAccount($actor_id, $target_id, callable $mutation)
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'SELECT * FROM accounts WHERE id IN (:actor_id, :target_id) FOR UPDATE'
            );
            $statement->execute([
                'actor_id' => (string)$actor_id,
                'target_id' => (string)$target_id,
            ]);
            $accounts = [];
            foreach ($statement->fetchAll() as $account) {
                $accounts[$account['id']] = $account;
            }
            if (!isset($accounts[$actor_id], $accounts[$target_id])) {
                throw new RuntimeException('Account was not found.');
            }
            if (!account_status_can_authenticate($accounts[$actor_id]['status'] ?? '')) {
                throw new RuntimeException('Account update is not authorized.');
            }

            $mutation($accounts[$actor_id], $accounts[$target_id]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof RuntimeException) {
                throw $error;
            }
            throw new RuntimeException('Account update failed.');
        }

        return $this->findById($target_id);
    }

    private function findAuthenticationRecord($username, $for_update = false)
    {
        $normalized = account_normalize_login_username($username);
        $statement = $this->pdo->prepare(
            'SELECT * FROM accounts
             WHERE login_username_normalized = :login_username_normalized'
            . ($for_update ? ' FOR UPDATE' : '')
        );
        $statement->execute(['login_username_normalized' => $normalized]);
        $account = $statement->fetch();
        return is_array($account) ? $account : null;
    }

    private function isIntegrityError(PDOException $error)
    {
        $error_info = $error->errorInfo;
        return (string)$error->getCode() === '23000'
            || (is_array($error_info) && (string)($error_info[0] ?? '') === '23000');
    }

    private function integrityConstraint(PDOException $error)
    {
        if (!$this->isIntegrityError($error)) {
            return null;
        }

        $error_info = $error->errorInfo;
        if (!is_array($error_info) || (int)($error_info[1] ?? 0) !== 1062) {
            return null;
        }

        $message = (string)($error_info[2] ?? '');
        if (preg_match("/for key ['`](?:[^'`]+\\.)?([^'`]+)['`]/i", $message, $matches) !== 1) {
            return null;
        }
        return $matches[1];
    }
}
