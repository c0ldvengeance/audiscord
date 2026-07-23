<?php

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
    $environment_password = getenv('ABS_POSTER_OWNER_PASSWORD');
    if ($environment_password !== false) {
        fwrite(STDERR, "Warning: environment variables may be visible to the process owner or hosting tools.\n");
        putenv('ABS_POSTER_OWNER_PASSWORD');
        unset($_ENV['ABS_POSTER_OWNER_PASSWORD'], $_SERVER['ABS_POSTER_OWNER_PASSWORD']);
        return (string)$environment_password;
    }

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
