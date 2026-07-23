<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Configuration validation is CLI-only.\n");
}

$project_root = dirname(__DIR__);
require_once $project_root . '/app/database.php';
$errors = [];
$warnings = [];

function check_error($message)
{
    global $errors;
    $errors[] = $message;
}

function check_warning($message)
{
    global $warnings;
    $warnings[] = $message;
}

function is_placeholder($value)
{
    return preg_match('/replace|placeholder|example\.invalid|change[_ -]?me/i', (string)$value) === 1;
}

function config_value($environment_name, $local_config, $local_key, $default = '')
{
    $environment_value = getenv($environment_name);
    if ($environment_value !== false) {
        return $environment_value;
    }
    return array_key_exists($local_key, $local_config) ? $local_config[$local_key] : $default;
}

function config_boolean($value, $label, $default = false)
{
    if (is_bool($value)) {
        return $value;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($parsed === null) {
        check_error($label . ' must be true or false.');
        return $default;
    }
    return $parsed;
}

function valid_http_url($value, $https_only = false)
{
    if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
    return $https_only ? $scheme === 'https' : in_array($scheme, ['http', 'https'], true);
}

function valid_discord_webhook($value)
{
    if (!valid_http_url($value, true) || is_placeholder($value)) {
        return false;
    }
    $host = strtolower((string)parse_url($value, PHP_URL_HOST));
    $path = (string)parse_url($value, PHP_URL_PATH);
    return preg_match('/(^|\.)discord(?:app)?\.com$/', $host) === 1
        && strpos($path, '/api/webhooks/') === 0;
}

function check_writable_location($label, $path, $is_directory = true)
{
    $target = $is_directory ? $path : dirname($path);
    while (!file_exists($target)) {
        $parent = dirname($target);
        if ($parent === $target) {
            check_error($label . ' has no existing parent directory.');
            return;
        }
        $target = $parent;
    }
    if (!is_dir($target) || !is_writable($target)) {
        check_error($label . ' is not writable by the current PHP process.');
    }
}

$local_config_file = $project_root . '/config.local.php';
$local_config = [];
if (file_exists($local_config_file)) {
    $buffer_level = ob_get_level();
    try {
        ob_start();
        $loaded_config = require $local_config_file;
        ob_end_clean();
        if (!is_array($loaded_config)) {
            check_error('config.local.php must return an array.');
        } else {
            $local_config = $loaded_config;
        }
    } catch (Throwable $error) {
        while (ob_get_level() > $buffer_level) {
            ob_end_clean();
        }
        check_error('config.local.php could not be loaded.');
    }
} else {
    check_warning('config.local.php is absent; environment variables must provide every global setting.');
}

foreach (account_database_config_errors(account_database_raw_config_from_local($local_config)) as $database_error) {
    check_error($database_error);
}

$web_base_url = (string)config_value('ABS_POSTER_WEB_BASE_URL', $local_config, 'web_base_url');
$abs_url = (string)config_value('ABS_POSTER_ABS_URL', $local_config, 'abs_url');
$api_key = (string)config_value('ABS_POSTER_API_KEY', $local_config, 'api_key');
$rating_secret = (string)config_value('ABS_POSTER_RATING_SECRET', $local_config, 'rating_signing_secret');
$polling_token = isset($local_config['polling_token']) && is_string($local_config['polling_token'])
    ? $local_config['polling_token']
    : '';
$global_testing = config_boolean(
    config_value('ABS_POSTER_GLOBAL_TESTING', $local_config, 'global_is_testing', false),
    'Global testing setting'
);
$community_webhook = (string)config_value('ABS_POSTER_COMMUNITY_WEBHOOK', $local_config, 'community_webhook');
$community_testing = config_boolean(
    config_value('ABS_POSTER_COMMUNITY_TESTING', $local_config, 'community_global_test_mode', false),
    'Community testing setting'
);

if (!valid_http_url($web_base_url, true) || is_placeholder($web_base_url)) {
    check_error('Web base URL is missing, placeholder-valued, invalid, or not HTTPS.');
}
if (!valid_http_url($abs_url) || is_placeholder($abs_url)) {
    check_error('Audiobookshelf base URL is missing, placeholder-valued, or invalid.');
}
if ($api_key === '' || is_placeholder($api_key)) {
    check_error('Audiobookshelf API token is missing or placeholder-valued.');
}
if (strlen($rating_secret) < 32 || is_placeholder($rating_secret)) {
    check_error('Rating-token secret is missing, placeholder-valued, or shorter than 32 characters.');
} elseif ($api_key !== '' && hash_equals($api_key, $rating_secret)) {
    check_error('Rating-token secret must be independent from the Audiobookshelf API token.');
}
if (strlen($polling_token) < 32 || is_placeholder($polling_token)) {
    check_error('polling_token is missing, placeholder-valued, or shorter than 32 characters.');
} elseif (($api_key !== '' && hash_equals($api_key, $polling_token))
    || ($rating_secret !== '' && hash_equals($rating_secret, $polling_token))) {
    check_error('polling_token must be independent from other application secrets.');
}

$password_hash = trim((string)config_value(
    'ABS_POSTER_ADMIN_PASSWORD_HASH',
    $local_config,
    'management_password_hash'
));
if ($password_hash === '' || is_placeholder($password_hash)) {
    check_error('Management password hash is missing or placeholder-valued.');
} else {
    $password_info = password_get_info($password_hash);
    if (($password_info['algoName'] ?? 'unknown') === 'unknown') {
        check_error('Management password hash is not a recognized password_hash() result.');
    }
}
$management_username = trim((string)config_value(
    'ABS_POSTER_ADMIN_USERNAME',
    $local_config,
    'management_username'
));
if ($management_username === '') {
    check_warning('Management username is not set; the application will use "admin".');
}

$users_file = $project_root . '/users.local.json';
$users = [];
if (!file_exists($users_file)) {
    check_error('users.local.json is missing.');
} else {
    $users_contents = file_get_contents($users_file);
    $users = is_string($users_contents) ? json_decode($users_contents, true) : null;
    if (!is_array($users) || $users === []) {
        check_error('users.local.json must contain at least one configured user.');
        $users = [];
    }
}

$state_files = [];
$any_user_can_send_community = false;
$allowed_hidden_fields = ['Author', 'Narrator', 'Series', 'Listening Time'];
$user_index = 0;
foreach ($users as $username => $user) {
    $user_index++;
    $label = 'User entry #' . $user_index;
    if (!is_string($username) || $username === '' || is_placeholder($username)) {
        check_error($label . ' has a missing or placeholder Audiobookshelf username.');
    }
    if (!is_array($user)) {
        check_error($label . ' must be a JSON object.');
        continue;
    }

    $override = $user['is_testing_override'] ?? null;
    if ($override !== null && !is_bool($override)) {
        check_error($label . ' testing override must be true, false, or null.');
        $override = null;
    }
    $effective_testing = $override !== null ? $override : $global_testing;
    if (!$effective_testing) {
        $any_user_can_send_community = true;
    }

    $personal_key = $effective_testing ? 'test_webhook' : 'real_webhook';
    if (!valid_discord_webhook($user[$personal_key] ?? '')) {
        check_error($label . ' required Personal Discord webhook is missing, placeholder-valued, or invalid.');
    }
    foreach (['real_webhook', 'test_webhook'] as $webhook_key) {
        $candidate = trim((string)($user[$webhook_key] ?? ''));
        if ($candidate !== '' && !valid_discord_webhook($candidate)) {
            check_error($label . ' contains an invalid ' . $webhook_key . '.');
        }
    }

    if (!in_array($user['image_style'] ?? '', ['thumbnail', 'image'], true)) {
        check_error($label . ' image_style must be "thumbnail" or "image".');
    }
    if (!is_bool($user['notifications_enabled'] ?? null)) {
        check_error($label . ' notifications_enabled must be true or false.');
    } elseif ($user['notifications_enabled']) {
        if (!in_array($user['push_app'] ?? '', ['pushcut', 'ntfy'], true)) {
            check_error($label . ' push_app must be "pushcut" or "ntfy" when ratings are enabled.');
        }
        if (!valid_http_url($user['push_webhook_url'] ?? '') || is_placeholder($user['push_webhook_url'] ?? '')) {
            check_error($label . ' push notification URL is missing, placeholder-valued, or invalid.');
        }
    }

    $hidden_fields = $user['hide_fields'] ?? [];
    if (!is_array($hidden_fields) || array_diff($hidden_fields, $allowed_hidden_fields)) {
        check_error($label . ' hide_fields contains an unsupported value.');
    }

    $state_file = str_replace('\\', '/', (string)($user['state_file'] ?? ''));
    if ($state_file === '' || $state_file[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $state_file)) {
        check_error($label . ' state_file must be a safe relative path.');
    } elseif (isset($state_files[strtolower($state_file)])) {
        check_error($label . ' shares a state_file with another user.');
    } else {
        $state_files[strtolower($state_file)] = true;
        check_writable_location($label . ' state directory', $project_root . '/' . $state_file, false);
    }
}

if (!$community_testing && $any_user_can_send_community && !valid_discord_webhook($community_webhook)) {
    check_error('Community Discord webhook is required and must be valid while Community delivery is enabled.');
} elseif ($community_webhook !== '' && !valid_discord_webhook($community_webhook)) {
    check_error('Configured Community Discord webhook is placeholder-valued or invalid.');
}

check_writable_location('Runtime directory', $project_root . '/runtime');
check_writable_location('Cover-image directory', $project_root . '/images');
check_writable_location('User configuration directory', $users_file, false);
if (file_exists($users_file) && !is_writable($users_file)) {
    check_error('users.local.json is not writable by the current PHP process.');
}

$ignore_file = $project_root . '/.gitignore';
$ignore_contents = file_exists($ignore_file) ? file_get_contents($ignore_file) : '';
foreach (['config.local.php', 'environment.local', '*.env', 'users.local.json', 'users.local.json.bak', 'runtime/', 'holding_*.json', 'state/*.json', '*_state.json', '*.log', '*.bak', '*.lock', '*.tmp', '*.replace-backup', '.abs-poster-*'] as $required_rule) {
    if (!is_string($ignore_contents) || preg_match('/^' . preg_quote($required_rule, '/') . '\r?$/m', $ignore_contents) !== 1) {
        check_error('.gitignore is missing required private-data rule: ' . $required_rule);
    }
}

$htaccess_file = $project_root . '/.htaccess';
$htaccess_contents = file_exists($htaccess_file) ? file_get_contents($htaccess_file) : '';
foreach (['Options -Indexes', 'runtime|state|scripts|\\.git', 'json|log|bak|lock|tmp', 'Require all denied'] as $required_fragment) {
    if (!is_string($htaccess_contents) || strpos($htaccess_contents, $required_fragment) === false) {
        check_error('.htaccess is missing a required private-path protection rule.');
        break;
    }
}
foreach ($warnings as $warning) {
    echo '[WARN] ' . $warning . PHP_EOL;
}
foreach ($errors as $error) {
    echo '[ERROR] ' . $error . PHP_EOL;
}

if ($errors !== []) {
    echo 'Configuration check failed with ' . count($errors) . ' error(s). No secret values were displayed.' . PHP_EOL;
    exit(1);
}

echo 'Configuration check passed. No secret values were displayed.' . PHP_EOL;
