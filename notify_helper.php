<?php
// notify_helper.php
require_once __DIR__ . '/config.php';

function send_discord_message($user_webhook, $payload, $user_is_testing) {
    global $community_config;

    // 1. Send to the individual user
    execute_discord_curl($user_webhook, $payload);

    // 2. Send to Community ONLY if tests are disabled globally AND for this user
    $is_community_test_mode = $community_config['global_test_mode'] || $user_is_testing;
    
    if (!$is_community_test_mode && !empty($community_config['webhook'])) {
        execute_discord_curl($community_config['webhook'], $payload);
    }
}

function execute_discord_curl($webhook, $payload) {
    $json_data = json_encode(["embeds" => [$payload]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ch = curl_init($webhook);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_exec($ch);
    curl_close($ch);
}