<?php

const ACCOUNT_ROLES = ['user', 'admin', 'super_admin', 'owner'];
const ACCOUNT_STATUSES = ['pending', 'active', 'disabled'];

function account_normalize_login_username($username)
{
    $username = trim((string)$username);
    if (preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username) !== 1) {
        throw new InvalidArgumentException('login_username is invalid.');
    }
    return strtolower($username);
}

function account_normalize_abs_username($username)
{
    if ($username === null || trim((string)$username) === '') {
        return null;
    }

    $username = trim((string)$username);
    if (strlen($username) > 255 || preg_match('/[\x00-\x1F\x7F\\\\\/]/', $username)) {
        throw new InvalidArgumentException('linked_abs_username is invalid.');
    }
    return function_exists('mb_strtolower')
        ? mb_strtolower($username, 'UTF-8')
        : strtolower($username);
}

function account_validate_role($role)
{
    $role = (string)$role;
    if (!in_array($role, ACCOUNT_ROLES, true)) {
        throw new InvalidArgumentException('role is invalid.');
    }
    return $role;
}

function account_validate_status($status)
{
    $status = (string)$status;
    if (!in_array($status, ACCOUNT_STATUSES, true)) {
        throw new InvalidArgumentException('status is invalid.');
    }
    return $status;
}

function account_hash_password($password)
{
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 1024) {
        throw new InvalidArgumentException('password must be between 12 and 1024 bytes.');
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        throw new RuntimeException('Password hashing failed.');
    }
    return $hash;
}

function account_verify_password($password, $password_hash)
{
    return is_string($password)
        && is_string($password_hash)
        && $password_hash !== ''
        && password_verify($password, $password_hash);
}

function account_dummy_password_hash()
{
    return '$2y$10$HYVd06SMXvcBhqpipIcaLOe03eVCB84NhakUL49czX6xYbwkMCtDe';
}

function account_public_record($account)
{
    if (!is_array($account)) {
        return null;
    }
    unset($account['password_hash'], $account['owner_singleton']);
    return $account;
}

function account_status_can_authenticate($status)
{
    return $status === 'active';
}

function account_role_can_manage($actor_role, $target_role)
{
    account_validate_role($actor_role);
    account_validate_role($target_role);

    if ($target_role === 'owner') {
        return false;
    }
    if ($actor_role === 'owner') {
        return in_array($target_role, ['user', 'admin', 'super_admin'], true);
    }
    if ($actor_role === 'super_admin') {
        return in_array($target_role, ['user', 'admin'], true);
    }
    if ($actor_role === 'admin') {
        return $target_role === 'user';
    }
    return false;
}

function account_role_transition_allowed($actor_role, $target_role, $new_role, $is_self = false)
{
    account_validate_role($actor_role);
    account_validate_role($target_role);
    account_validate_role($new_role);

    if ($is_self || $target_role === 'owner' || $new_role === 'owner' || $target_role === $new_role) {
        return false;
    }
    if ($actor_role === 'owner') {
        return in_array($target_role, ['user', 'admin', 'super_admin'], true)
            && in_array($new_role, ['user', 'admin', 'super_admin'], true);
    }
    if ($actor_role === 'super_admin') {
        return in_array($target_role, ['user', 'admin'], true)
            && in_array($new_role, ['user', 'admin'], true);
    }
    return false;
}
