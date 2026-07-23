<?php

require_once __DIR__ . '/storage_helper.php';

function management_escape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function management_credentials()
{
    $username = $_SERVER['PHP_AUTH_USER'] ?? null;
    $password = $_SERVER['PHP_AUTH_PW'] ?? null;
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (($username === null || $password === null) && stripos($authorization, 'Basic ') === 0) {
        $decoded = base64_decode(substr($authorization, 6), true);
        if (is_string($decoded) && strpos($decoded, ':') !== false) {
            [$username, $password] = explode(':', $decoded, 2);
        }
    }

    return [(string)$username, (string)$password];
}
function management_local_config()
{
    $config_file = __DIR__ . '/config.local.php';
    if (!file_exists($config_file)) {
        return [];
    }

    $config = require $config_file;
    if (!is_array($config)) {
        http_response_code(503);
        exit('Management configuration is invalid.');
    }

    return $config;
}


function management_require_authentication()
{
    $local_config = management_local_config();
    $environment_password_hash = getenv('ABS_POSTER_ADMIN_PASSWORD_HASH');
    $password_hash = trim((string)($environment_password_hash !== false
        ? $environment_password_hash
        : ($local_config['management_password_hash'] ?? '')));
    if ($password_hash === '') {
        http_response_code(503);
        exit('Management authentication is not configured.');
    }

    $environment_username = getenv('ABS_POSTER_ADMIN_USERNAME');
    $expected_username = trim((string)($environment_username !== false
        ? $environment_username
        : ($local_config['management_username'] ?? '')));
    if ($expected_username === '') {
        $expected_username = 'admin';
    }

    [$username, $password] = management_credentials();
    $username_valid = hash_equals($expected_username, $username);
    $password_valid = password_verify($password, $password_hash);
    if (!$username_valid || !$password_valid) {
        header('WWW-Authenticate: Basic realm="ABS Poster Management"');
        http_response_code(401);
        exit('Unauthorized');
    }
}

function management_validate_url($value, $label, $https_only = false)
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    if (filter_var($value, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException($label . ' must be a valid URL.');
    }
    $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
    $allowed = $https_only ? ['https'] : ['http', 'https'];
    if (!in_array($scheme, $allowed, true)) {
        throw new InvalidArgumentException($label . ' uses an unsupported URL scheme.');
    }
    return $value;
}

function management_validate_username($value)
{
    $value = trim((string)$value);
    if ($value === '' || strlen($value) > 64 || preg_match('/[\x00-\x1F\x7F\\\\\/]/', $value)) {
        throw new InvalidArgumentException('Username must be 1-64 characters without slashes or control characters.');
    }
    return $value;
}

management_require_authentication();

$secure_cookie = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
session_name('abs_poster_admin');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $secure_cookie,
    'samesite' => 'Strict',
]);
session_start();
if (empty($_SESSION['authenticated'])) {
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$manual_check_flash = isset($_SESSION['manual_check_flash']) && is_array($_SESSION['manual_check_flash'])
    ? $_SESSION['manual_check_flash']
    : null;
unset($_SESSION['manual_check_flash']);
$users_file = file_exists(__DIR__ . '/users.local.json')
    ? __DIR__ . '/users.local.json'
    : __DIR__ . '/users.json';
$users = read_json_file($users_file);
$message = isset($_GET['msg']) && $_GET['msg'] === 'saved' ? 'User saved successfully.' : '';
$error_message = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $submitted_token = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
        if (!hash_equals($_SESSION['csrf_token'], $submitted_token)) {
            http_response_code(403);
            throw new RuntimeException('Invalid form token. Refresh the page and try again.');
        }

        $action = isset($_POST['action']) ? (string)$_POST['action'] : '';
        if ($action === 'run_manual_check') {
            try {
                require_once __DIR__ . '/manual_polling_helper.php';
                $manual_result = perform_manual_polling_check(__DIR__ . '/config.local.php');
            } catch (Throwable $error) {
                $manual_result = ['status' => 'failure'];
            }
            if (($manual_result['status'] ?? '') === 'success') {
                $manual_check_flash = ['type' => 'msg', 'text' => 'Manual check completed successfully.'];
            } elseif (($manual_result['status'] ?? '') === 'already_running') {
                $manual_check_flash = ['type' => 'error', 'text' => 'A polling check is already running.'];
            } else {
                $manual_check_flash = ['type' => 'error', 'text' => 'Manual check failed.'];
            }
            $_SESSION['manual_check_flash'] = $manual_check_flash;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: manage_users.php');
            exit;
        }

        $users_lock = acquire_file_lock($users_file);
        try {
            $users = read_json_file($users_file);
            $original = isset($_POST['original_username']) ? (string)$_POST['original_username'] : '';

            if (isset($_POST['delete'])) {
                if ($original === '' || !isset($users[$original])) {
                    throw new InvalidArgumentException('The selected user no longer exists.');
                }
                unset($users[$original]);
                write_json_file_atomic($users_file . '.bak', read_json_file($users_file));
                write_json_file_atomic($users_file, $users);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: manage_users.php');
                exit;
            }
            $username = management_validate_username($_POST['username'] ?? '');
            if ($original !== '' && !isset($users[$original])) {
                throw new InvalidArgumentException('The selected user no longer exists.');
            }
            if ($original !== '' && $original !== $username && isset($users[$username])) {
                throw new InvalidArgumentException('A user with that username already exists.');
            }

            $test_value = isset($_POST['test']) ? (string)$_POST['test'] : '';
            if (!in_array($test_value, ['', '0', '1'], true)) {
                throw new InvalidArgumentException('Invalid testing-mode selection.');
            }
            $image_style = isset($_POST['image_style']) ? (string)$_POST['image_style'] : '';
            if (!in_array($image_style, ['thumbnail', 'image'], true)) {
                throw new InvalidArgumentException('Invalid image style.');
            }
            $notifications = isset($_POST['notifications']) ? (string)$_POST['notifications'] : '';
            if (!in_array($notifications, ['true', 'false'], true)) {
                throw new InvalidArgumentException('Invalid notification setting.');
            }
            $push_app = isset($_POST['push_app']) ? (string)$_POST['push_app'] : '';
            if (!in_array($push_app, ['pushcut', 'ntfy'], true)) {
                throw new InvalidArgumentException('Invalid push application.');
            }

            $allowed_hidden_fields = ['Author', 'Narrator', 'Series', 'Listening Time'];
            $hide_fields = $_POST['hide_fields'] ?? [];
            if (!is_array($hide_fields)) {
                throw new InvalidArgumentException('Invalid hidden-fields selection.');
            }
            $hide_fields = array_values(array_intersect($allowed_hidden_fields, array_map('strval', $hide_fields)));

            $existing = $original !== '' ? $users[$original] : [];
            $state_file = isset($existing['state_file']) && is_string($existing['state_file']) && $existing['state_file'] !== ''
                ? $existing['state_file']
                : 'state/user_' . hash('sha256', $username) . '.json';

            $record = [
                'nickname' => trim((string)($_POST['nickname'] ?? '')),
                'is_testing_override' => $test_value === '' ? null : $test_value === '1',
                'real_webhook' => management_validate_url($_POST['real_webhook'] ?? '', 'Personal Discord webhook', true),
                'test_webhook' => management_validate_url($_POST['test_webhook'] ?? '', 'Test Discord webhook', true),
                'image_style' => $image_style,
                'notifications_enabled' => $notifications === 'true',
                'push_app' => $push_app,
                'push_webhook_url' => management_validate_url($_POST['push_webhook_url'] ?? '', 'Push notification URL'),
                'hide_fields' => $hide_fields,
                'state_file' => $state_file,
            ];

            if ($original !== '' && $original !== $username) {
                unset($users[$original]);
            }
            $users[$username] = $record;
            write_json_file_atomic($users_file . '.bak', read_json_file($users_file));
            write_json_file_atomic($users_file, $users);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: manage_users.php?user=' . rawurlencode($username) . '&msg=saved');
            exit;
        } finally {
            release_file_lock($users_lock);
        }
    } catch (Throwable $error) {
        $error_message = $error->getMessage();
        $users = read_json_file($users_file);
    }
}

$selected = isset($_GET['user']) && isset($users[(string)$_GET['user']]) ? (string)$_GET['user'] : '';
$data = $selected !== '' ? $users[$selected] : null;
$csrf_token = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage ABS Poster Users</title>
    <style>
        body { font-family: sans-serif; padding: 15px; }
        .msg, .error { padding: 10px; border-radius: 6px; margin-bottom: 15px; }
        .msg { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .error { background: #f8d7da; color: #842029; border: 1px solid #f5c2c7; }
        form { display: flex; flex-direction: column; gap: 10px; max-width: 480px; }
        input, select, button { padding: 12px; font-size: 16px; border-radius: 6px; border: 1px solid #ccc; }
        button { background: #007bff; color: white; border: none; cursor: pointer; }
        .delete { background: #dc3545; }
        .nav { margin-bottom: 20px; }
        .nav a { margin-right: 10px; text-decoration: none; color: #007bff; }
        .checks { display: flex; flex-direction: column; gap: 5px; }
    </style>
</head>
<body>
    <?php if ($message !== ''): ?><div class="msg"><?= management_escape($message) ?></div><?php endif; ?>
    <?php if ($error_message !== ''): ?><div class="error"><?= management_escape($error_message) ?></div><?php endif; ?>
    <?php if ($manual_check_flash !== null): ?>
        <div class="<?= ($manual_check_flash['type'] ?? '') === 'msg' ? 'msg' : 'error' ?>"><?= management_escape($manual_check_flash['text'] ?? 'Manual check failed.') ?></div>
    <?php endif; ?>

    <div class="nav">
        <?php foreach ($users as $configured_username => $unused): ?>
            <a href="?user=<?= rawurlencode((string)$configured_username) ?>"><?= management_escape($configured_username) ?></a>
        <?php endforeach; ?>
        <a href="?">Clear Form</a>
    </div>

    <h2>Polling</h2>
    <form method="post" onsubmit="return confirm('Run a manual Audiobookshelf check now?');">
        <input type="hidden" name="csrf_token" value="<?= management_escape($csrf_token) ?>">
        <input type="hidden" name="action" value="run_manual_check">
        <button type="submit">Run Manual Check</button>
    </form>

    <h2>Add/Update User</h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= management_escape($csrf_token) ?>">
        <input type="hidden" name="original_username" value="<?= management_escape($selected) ?>">
        <input type="text" name="username" value="<?= management_escape($selected) ?>" placeholder="ABS Username" maxlength="64" required>
        <input type="text" name="nickname" value="<?= management_escape($data['nickname'] ?? '') ?>" placeholder="Discord Nickname" maxlength="256">
        <input type="url" name="real_webhook" value="<?= management_escape($data['real_webhook'] ?? '') ?>" placeholder="Personal Discord Webhook">
        <input type="url" name="test_webhook" value="<?= management_escape($data['test_webhook'] ?? '') ?>" placeholder="Test Discord Webhook">
        <select name="test">
            <option value="">Discord Testmode - Global Default</option>
            <option value="1" <?= ($data['is_testing_override'] ?? null) === true ? 'selected' : '' ?>>User Discord Testmode On</option>
            <option value="0" <?= ($data['is_testing_override'] ?? null) === false ? 'selected' : '' ?>>User Discord Testmode Off</option>
        </select>
        <select name="image_style">
            <option value="thumbnail" <?= ($data['image_style'] ?? 'thumbnail') === 'thumbnail' ? 'selected' : '' ?>>Style: Thumbnail</option>
            <option value="image" <?= ($data['image_style'] ?? '') === 'image' ? 'selected' : '' ?>>Style: Full Image</option>
        </select>
        <label><strong>Fields to Hide (Personal Discord):</strong></label>
        <div class="checks">
            <?php $hidden = is_array($data['hide_fields'] ?? null) ? $data['hide_fields'] : []; ?>
            <?php foreach (['Author', 'Narrator', 'Series', 'Listening Time'] as $field): ?>
                <label><input type="checkbox" name="hide_fields[]" value="<?= management_escape($field) ?>" <?= in_array($field, $hidden, true) ? 'checked' : '' ?>> <?= management_escape($field) ?></label>
            <?php endforeach; ?>
        </div>
        <select name="notifications">
            <option value="false" <?= ($data['notifications_enabled'] ?? false) === false ? 'selected' : '' ?>>Mobile Notifications Off</option>
            <option value="true" <?= ($data['notifications_enabled'] ?? false) === true ? 'selected' : '' ?>>Mobile Notifications On</option>
        </select>
        <select name="push_app">
            <option value="pushcut" <?= ($data['push_app'] ?? 'pushcut') === 'pushcut' ? 'selected' : '' ?>>Pushcut App</option>
            <option value="ntfy" <?= ($data['push_app'] ?? '') === 'ntfy' ? 'selected' : '' ?>>NTFY App</option>
        </select>
        <input type="url" name="push_webhook_url" value="<?= management_escape($data['push_webhook_url'] ?? '') ?>" placeholder="Push URL">
        <button type="submit">Save User</button>
        <?php if ($selected !== ''): ?>
            <button type="submit" name="delete" value="1" class="delete" onclick="return confirm('Delete this user configuration?')">Delete Entry</button>
        <?php endif; ?>
    </form>
</body>
</html>