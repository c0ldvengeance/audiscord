<?php

const POLLING_TOKEN_MIN_LENGTH = 32;

function polling_token_from_private_config($config_file)
{
    if (!is_string($config_file) || !is_file($config_file)) {
        return '';
    }

    $buffer_level = ob_get_level();
    try {
        ob_start();
        $config = require $config_file;
        ob_end_clean();
    } catch (Throwable $error) {
        while (ob_get_level() > $buffer_level) {
            ob_end_clean();
        }
        return '';
    }

    if (!is_array($config) || !isset($config['polling_token']) || !is_string($config['polling_token'])) {
        return '';
    }

    return $config['polling_token'];
}

function polling_private_token_is_configured($config_file)
{
    return strlen(polling_token_from_private_config($config_file)) >= POLLING_TOKEN_MIN_LENGTH;
}

function polling_request_is_authorized($is_cli, $query, $config_file)
{
    if ($is_cli) {
        return true;
    }

    $configured_token = polling_token_from_private_config($config_file);
    $supplied_token = is_array($query) && isset($query['token']) && is_string($query['token'])
        ? $query['token']
        : '';

    return strlen($configured_token) >= POLLING_TOKEN_MIN_LENGTH
        && $supplied_token !== ''
        && hash_equals($configured_token, $supplied_token);
}

function require_polling_request_authorization()
{
    if (polling_request_is_authorized(PHP_SAPI === 'cli', $_GET, __DIR__ . '/config.local.php')) {
        return;
    }

    http_response_code(403);
    exit('Forbidden');
}
