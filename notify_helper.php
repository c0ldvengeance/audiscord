<?php

require_once __DIR__ . '/config.php';

function log_discord_payload($label, $payload)
{
    append_private_log('discord.log', $label, $payload);
}

function delivery_ledger_path($username, $notification_key)
{
    return __DIR__ . '/runtime/delivery/' . hash('sha256', (string)$username)
        . '/' . hash('sha256', (string)$notification_key) . '.json';
}

function save_delivery_ledger($path, $ledger)
{
    if ($path !== null) {
        write_json_file_atomic($path, $ledger);
    }
}

function send_discord_notification($user_webhook, $payload, $user_is_testing, $username, $community_payload = null, $notification_key = null)
{
    global $community_config, $users_file;

    $configured_users_file = isset($users_file) && is_string($users_file) ? $users_file : __DIR__ . '/users.json';
    $users_data = read_json_file($configured_users_file);
    $user_prefs = isset($users_data[$username]) && is_array($users_data[$username]) ? $users_data[$username] : [];
    $nickname = isset($user_prefs['nickname']) ? trim((string)$user_prefs['nickname']) : '';
    $display_name = $nickname !== '' ? $nickname : $username;
    if (function_exists('mb_substr')) {
        $display_name = mb_substr($display_name, 0, 80, 'UTF-8');
    } elseif (preg_match_all('/./us', $display_name, $characters) !== false) {
        $display_name = implode('', array_slice($characters[0], 0, 80));
    } else {
        $display_name = substr($display_name, 0, 80);
    }

    $personal_payload = $payload;
    if (!empty($user_prefs['hide_fields']) && isset($personal_payload['fields'])) {
        $hidden = is_array($user_prefs['hide_fields']) ? $user_prefs['hide_fields'] : [];
        $personal_payload['fields'] = array_values(array_filter($personal_payload['fields'], function ($field) use ($hidden) {
            return !in_array($field['name'] ?? '', $hidden, true);
        }));
    }

    $ledger_path = $notification_key !== null && $notification_key !== '' ? delivery_ledger_path($username, $notification_key) : null;
    $ledger_lock = $ledger_path !== null ? acquire_file_lock($ledger_path) : null;
    try {
        $ledger = $ledger_path !== null ? read_json_file($ledger_path) : [];

        if (!empty($ledger['personal']['success'])) {
            $personal_result = ['success' => true, 'skipped' => true, 'reason' => 'already_delivered'];
        } else {
            log_discord_payload('PERSONAL PAYLOAD for ' . $username, $personal_payload);
            $personal_result = execute_discord_curl($user_webhook, $personal_payload);
            if ($personal_result['success']) {
                $ledger['personal'] = ['success' => true, 'delivered_at' => time()];
                save_delivery_ledger($ledger_path, $ledger);
            }
        }

        $community_payload = $community_payload ?? $payload;
        if (isset($community_payload['image'])) {
            $community_payload['thumbnail'] = $community_payload['image'];
            unset($community_payload['image']);
        }

        $is_community_test_mode = !empty($community_config['global_test_mode']) || $user_is_testing;
        if (!empty($ledger['community']['success'])) {
            $community_result = ['success' => true, 'skipped' => true, 'reason' => 'already_delivered'];
        } elseif ($is_community_test_mode) {
            $community_result = ['success' => true, 'skipped' => true, 'reason' => 'testing'];
        } elseif (empty($community_config['webhook'])) {
            $community_result = ['success' => true, 'skipped' => true, 'reason' => 'not_configured'];
        } else {
            log_discord_payload('COMMUNITY PAYLOAD', $community_payload);
            $community_result = execute_discord_curl($community_config['webhook'], $community_payload, $display_name);
        }

        if ($community_result['success'] && empty($ledger['community']['success'])) {
            $ledger['community'] = [
                'success' => true,
                'delivered_at' => time(),
                'reason' => $community_result['reason'] ?? 'delivered',
            ];
            save_delivery_ledger($ledger_path, $ledger);
        }

        $result = [
            'success' => $personal_result['success'] && $community_result['success'],
            'personal' => $personal_result,
            'community' => $community_result,
        ];
        append_private_log('discord.log', 'DELIVERY RESULT for ' . $username, $result);
        return $result;
    } finally {
        release_file_lock($ledger_lock);
    }
}

function execute_discord_curl($webhook, $payload, $display_name = null)
{
    $request_body = ['embeds' => [$payload]];
    if ($display_name !== null) {
        $request_body['username'] = $display_name;
    }
    $json_data = json_encode($request_body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json_data === false || !is_string($webhook) || $webhook === '') {
        return ['success' => false, 'status' => 0, 'error' => 'invalid_request', 'attempts' => 0];
    }

    $separator = strpos($webhook, '?') === false ? '?' : '&';
    $request_url = preg_match('/(?:^|[?&])wait=/', $webhook) ? $webhook : $webhook . $separator . 'wait=true';
    $last_status = 0;
    $last_error = '';
    $attempts_made = 0;

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $attempts_made = $attempt;
        $ch = curl_init($request_url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $response = curl_exec($ch);
        $last_status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $last_error = curl_error($ch);
        curl_close($ch);

        if ($response !== false && $last_status >= 200 && $last_status < 300) {
            return ['success' => true, 'status' => $last_status, 'error' => '', 'attempts' => $attempt];
        }
        $retryable = $response === false || $last_status === 429 || $last_status >= 500;
        if (!$retryable || $attempt === 3) {
            break;
        }
        $delay_ms = 250 * $attempt;
        if ($last_status === 429 && is_string($response)) {
            $rate_limit = json_decode($response, true);
            if (is_array($rate_limit) && isset($rate_limit['retry_after'])) {
                $delay_ms = min(2000, max(50, (int)round((float)$rate_limit['retry_after'] * 1000)));
            }
        }
        usleep($delay_ms * 1000);
    }

    return [
        'success' => false,
        'status' => $last_status,
        'error' => $last_error !== '' ? $last_error : 'http_' . $last_status,
        'attempts' => $attempts_made,
    ];
}

function make_abs_request($endpoint)
{
    global $abs_url, $api_key;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $abs_url . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $api_key]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        append_private_log('application.log', 'ABS REQUEST FAILED', ['endpoint' => $endpoint, 'status' => $status, 'error' => $error]);
        return null;
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        append_private_log('application.log', 'ABS RESPONSE INVALID', ['endpoint' => $endpoint, 'status' => $status]);
        return null;
    }
    return $decoded;
}