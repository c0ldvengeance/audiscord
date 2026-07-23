<?php

require_once __DIR__ . '/account_model.php';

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
        $role = 'user',
        $status = 'pending',
        $linked_abs_username = null,
        $approving_account_id = null
    ) {
        $role = account_validate_role($role);
        $status = account_validate_status($status);
        if ($role === 'owner') {
            throw new RuntimeException('Owner accounts require the private bootstrap command.');
        }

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
            if ((string)$error->getCode() === '23000') {
                throw new RuntimeException('login_username or linked_abs_username is already in use.');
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

        $this->pdo->beginTransaction();
        try {
            $guard = $this->pdo->prepare(
                "SELECT account_id FROM account_role_guards WHERE guard_name = 'owner' FOR UPDATE"
            );
            $guard->execute();
            if ($guard->fetch()) {
                throw new RuntimeException('Owner account already exists.');
            }

            $existing = $this->pdo->query("SELECT id FROM accounts WHERE role = 'owner' FOR UPDATE")->fetch();
            if ($existing) {
                throw new RuntimeException('Owner account already exists.');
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
            $account->execute([
                'id' => $id,
                'login_username' => trim((string)$login_username),
                'login_normalized' => $login_normalized,
                'password_hash' => $password_hash,
            ]);

            $owner_guard = $this->pdo->prepare(
                "INSERT INTO account_role_guards (guard_name, account_id) VALUES ('owner', :account_id)"
            );
            $owner_guard->execute(['account_id' => $id]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof RuntimeException && $error->getMessage() === 'Owner account already exists.') {
                throw $error;
            }
            if ($error instanceof PDOException && (string)$error->getCode() === '23000') {
                throw new RuntimeException('Owner account already exists or login_username is already in use.');
            }
            throw new RuntimeException('Owner bootstrap failed.');
        } finally {
            unset($password, $password_hash);
        }

        return $this->findById($id);
    }

    public function findById($id)
    {
        $statement = $this->pdo->prepare('SELECT * FROM accounts WHERE id = :id');
        $statement->execute(['id' => (string)$id]);
        $account = $statement->fetch();
        return is_array($account) ? $account : null;
    }

    public function findByNormalizedLoginUsername($username)
    {
        $normalized = account_normalize_login_username($username);
        $statement = $this->pdo->prepare(
            'SELECT * FROM accounts WHERE login_username_normalized = :login_username_normalized'
        );
        $statement->execute(['login_username_normalized' => $normalized]);
        $account = $statement->fetch();
        return is_array($account) ? $account : null;
    }

    public function verifyCredentials($username, $password)
    {
        try {
            $account = $this->findByNormalizedLoginUsername($username);
        } catch (InvalidArgumentException $error) {
            return null;
        }
        if (!is_array($account)
            || !account_status_can_authenticate($account['status'] ?? '')
            || !account_verify_password($password, $account['password_hash'] ?? '')) {
            return null;
        }
        return $account;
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
}
