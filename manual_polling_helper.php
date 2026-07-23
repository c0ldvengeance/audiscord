<?php

require_once __DIR__ . '/polling_auth.php';

function perform_manual_polling_check($config_file, $runner = null)
{
    try {
        if (!polling_private_token_is_configured($config_file)) {
            return ['status' => 'failure'];
        }

        if ($runner === null) {
            global $web_base_url, $abs_url, $api_key, $rating_signing_secret;
            global $global_is_testing, $community_config, $users_file, $users_config;
            require_once __DIR__ . '/abs-poster.php';
            $runner = 'run_abs_poster_poll';
        }
        if (!is_callable($runner)) {
            return ['status' => 'failure'];
        }

        $result = call_user_func($runner);
    } catch (Throwable $error) {
        return ['status' => 'failure'];
    }

    $status = is_array($result) ? ($result['status'] ?? '') : '';
    if (!in_array($status, ['success', 'already_running'], true)) {
        $status = 'failure';
    }

    return ['status' => $status];
}
