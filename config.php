<?php

require_once __DIR__ . '/storage_helper.php';

function abs_poster_config_value($environment_name, $local_config, $local_key, $default = '')
{
    $environment_value = getenv($environment_name);
    if ($environment_value !== false) {
        return $environment_value;
    }
    return array_key_exists($local_key, $local_config) ? $local_config[$local_key] : $default;
}

function abs_poster_config_bool($value, $default = false)
{
    if (is_bool($value)) {
        return $value;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsed === null ? $default : $parsed;
}

$local_config_file = __DIR__ . '/config.local.php';
$local_config = file_exists($local_config_file) ? require $local_config_file : [];
if (!is_array($local_config)) {
    throw new RuntimeException('Local configuration must return an array.');
}

$web_base_url = rtrim((string)abs_poster_config_value('ABS_POSTER_WEB_BASE_URL', $local_config, 'web_base_url'), '/');
$abs_url = rtrim((string)abs_poster_config_value('ABS_POSTER_ABS_URL', $local_config, 'abs_url'), '/');
$api_key = (string)abs_poster_config_value('ABS_POSTER_API_KEY', $local_config, 'api_key');
$rating_signing_secret = (string)abs_poster_config_value('ABS_POSTER_RATING_SECRET', $local_config, 'rating_signing_secret');
$global_is_testing = abs_poster_config_bool(
    abs_poster_config_value('ABS_POSTER_GLOBAL_TESTING', $local_config, 'global_is_testing', false),
    false
);

$community_config = [
    'webhook' => (string)abs_poster_config_value('ABS_POSTER_COMMUNITY_WEBHOOK', $local_config, 'community_webhook'),
    'global_test_mode' => abs_poster_config_bool(
        abs_poster_config_value('ABS_POSTER_COMMUNITY_TESTING', $local_config, 'community_global_test_mode', false),
        false
    ),
];

if ($web_base_url === '' || filter_var($web_base_url, FILTER_VALIDATE_URL) === false) {
    throw new RuntimeException('ABS Poster web base URL is not configured correctly.');
}
if ($abs_url === '' || filter_var($abs_url, FILTER_VALIDATE_URL) === false || $api_key === '') {
    throw new RuntimeException('Audiobookshelf connection settings are not configured.');
}
if ($rating_signing_secret === '' || strlen($rating_signing_secret) < 32) {
    throw new RuntimeException('A rating signing secret of at least 32 characters is required.');
}

$users_file = file_exists(__DIR__ . '/users.local.json')
    ? __DIR__ . '/users.local.json'
    : __DIR__ . '/users.json';
$users_config = read_json_file($users_file);

foreach ($users_config as $username => &$cfg) {
    if (!is_string($username) || $username === '' || !is_array($cfg)) {
        throw new RuntimeException('Invalid user configuration.');
    }
    $cfg += [
        'nickname' => '',
        'is_testing_override' => null,
        'real_webhook' => '',
        'test_webhook' => '',
        'image_style' => 'thumbnail',        'notifications_enabled' => false,
        'push_app' => 'pushcut',
        'push_webhook_url' => '',
        'hide_fields' => [],
        'state_file' => 'state/user_' . hash('sha256', $username) . '.json',
    ];
    $use_test = $cfg['is_testing_override'] !== null
        ? (bool)$cfg['is_testing_override']
        : $global_is_testing;
    $cfg['webhook'] = $use_test ? $cfg['test_webhook'] : $cfg['real_webhook'];
    $relative_state_file = ltrim(str_replace('\\', '/', (string)$cfg['state_file']), '/');
    if ($relative_state_file === '' || strpos($relative_state_file, chr(0)) !== false || preg_match('#(^|/)\.\.(/|$)#', $relative_state_file)) {
        throw new RuntimeException('Invalid state-file path for configured user.');
    }
    $cfg['state_file'] = __DIR__ . '/' . $relative_state_file;
}
unset($cfg);

date_default_timezone_set('Europe/London');
