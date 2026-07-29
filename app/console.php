<?php

function console_require_cli($sapi = null)
{
    $sapi = $sapi ?? PHP_SAPI;
    if ($sapi !== 'cli') {
        if ($sapi === PHP_SAPI && function_exists('http_response_code')) {
            http_response_code(403);
        }
        throw new RuntimeException('This command is CLI-only.');
    }
}

function console_read_line($prompt)
{
    fwrite(STDERR, $prompt);
    $value = fgets(STDIN);
    if ($value === false) {
        throw new RuntimeException('Unable to read console input.');
    }
    return rtrim($value, "\r\n");
}

function console_read_hidden_password($prompt)
{
    if (PHP_OS_FAMILY === 'Windows') {
        throw new RuntimeException(
            'Hidden password input is unavailable on this platform. Set ABS_POSTER_OWNER_PASSWORD only for this command.'
        );
    }

    $mode = shell_exec('stty -g 2>/dev/null');
    if (!is_string($mode) || trim($mode) === '') {
        throw new RuntimeException(
            'Hidden password input is unavailable. Set ABS_POSTER_OWNER_PASSWORD only for this command.'
        );
    }

    fwrite(STDERR, $prompt);
    try {
        shell_exec('stty -echo 2>/dev/null');
        $password = fgets(STDIN);
    } finally {
        shell_exec('stty ' . escapeshellarg(trim($mode)) . ' 2>/dev/null');
        fwrite(STDERR, PHP_EOL);
    }

    if ($password === false) {
        throw new RuntimeException('Unable to read console input.');
    }
    return rtrim($password, "\r\n");
}

function console_read_owner_password_pair()
{
    $environment_password = getenv('ABS_POSTER_OWNER_PASSWORD');
    if ($environment_password !== false) {
        fwrite(STDERR, "Warning: environment variables may be visible to the process owner or hosting tools.\n");
        putenv('ABS_POSTER_OWNER_PASSWORD');
        unset($_ENV['ABS_POSTER_OWNER_PASSWORD'], $_SERVER['ABS_POSTER_OWNER_PASSWORD']);
        $password = (string)$environment_password;
        unset($environment_password);
        return [$password, $password];
    }

    return [
        console_read_hidden_password('Owner password: '),
        console_read_hidden_password('Confirm Owner password: '),
    ];
}
