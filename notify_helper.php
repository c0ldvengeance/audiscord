<?php
// notify_helper.php
require_once __DIR__ . '/config.php';

function log_discord_payload($label, $payload) {
    $log_entry = "\n--- " . date('Y-m-d H:i:s') . " | " . $label . " ---\n";
    $log_entry .= json_encode($payload, JSON_PRETTY_PRINT) . "\n";
    file_put_contents(__DIR__ . '/debug_discord.log', $log_entry, FILE_APPEND);
}

function send_discord_notification($user_webhook, $payload, $user_is_testing, $username, $community_payload = null) {
    global $community_config;

    $users_file = __DIR__ . '/users.json';
    $users_data = file_exists($users_file) ? json_decode(file_get_contents($users_file), true) : [];
    $user_prefs = $users_data[$username] ?? [];
    $nickname = isset($user_prefs['nickname']) ? trim((string)$user_prefs['nickname']) : '';
    $display_name = $nickname !== '' ? $nickname : $username;
    $display_name = mb_substr($display_name, 0, 80, 'UTF-8');

    $personal_payload = $payload;
        if (!empty($user_prefs['hide_fields'])) {
            $hidden = $user_prefs['hide_fields'];
            $personal_payload['fields'] = array_values(array_filter($personal_payload['fields'], function($field) use ($hidden) {
                return !in_array($field['name'], $hidden);
            }));
        }

    // 1. Send to the individual user (Original Payload)
    log_discord_payload("PERSONAL PAYLOAD for " . $username, $personal_payload);
    execute_discord_curl($user_webhook, $personal_payload);

    // 2. Prepare Community Payload (with Image -> Thumbnail swap)
    $community_payload = $community_payload ?? $payload; // Use a separate embed when the caller provides one
    if (isset($community_payload['image'])) {
        $community_payload['thumbnail'] = $community_payload['image'];
        unset($community_payload['image']);
    }
    
    // 3. Send to Community (using the modified payload)
    $is_community_test_mode = $community_config['global_test_mode'] || $user_is_testing;
    
    if (!$is_community_test_mode && !empty($community_config['webhook'])) {
        log_discord_payload("COMMUNITY PAYLOAD", $community_payload);
        execute_discord_curl($community_config['webhook'], $community_payload, $display_name);
    }
}


function execute_discord_curl($webhook, $payload, $display_name = null) {
    $request_body = ["embeds" => [$payload]];
    if ($display_name !== null) {
        $request_body["username"] = $display_name;
    }
    $json_data = json_encode($request_body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ch = curl_init($webhook);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_exec($ch);
}

function make_abs_request($endpoint)
{
    global $abs_url, $api_key;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $abs_url . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer " . $api_key]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    return json_decode($response, true);
}

