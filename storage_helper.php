<?php

function ensure_private_directory($directory)
{
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException("Unable to create runtime directory.");
    }
}

function acquire_file_lock($target, $non_blocking = false)
{
    $lock_file = $target . '.lock';
    ensure_private_directory(dirname($lock_file));
    $handle = fopen($lock_file, 'c');
    if ($handle === false) {
        throw new RuntimeException("Unable to open lock file.");
    }

    $operation = LOCK_EX | ($non_blocking ? LOCK_NB : 0);
    if (!flock($handle, $operation)) {
        fclose($handle);
        return false;
    }

    return $handle;
}

function release_file_lock($handle)
{
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function read_json_file($path, $default = [])
{
    $read_path = $path;
    if (!file_exists($read_path) && file_exists($path . '.replace-backup')) {
        $read_path = $path . '.replace-backup';
    }
    if (!file_exists($read_path)) {
        return $default;
    }

    $contents = file_get_contents($read_path);
    if ($contents === false && $read_path === $path && file_exists($path . '.replace-backup')) {
        $contents = file_get_contents($path . '.replace-backup');
    }
    if ($contents === false) {
        throw new RuntimeException("Unable to read JSON file.");
    }
    $decoded = json_decode($contents, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid JSON file: " . basename($path));
    }

    return $decoded;
}

function write_json_file_atomic($path, $data)
{
    ensure_private_directory(dirname($path));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException("Unable to encode JSON data.");
    }

    $temporary = tempnam(dirname($path), '.abs-poster-');
    if ($temporary === false) {
        throw new RuntimeException("Unable to create temporary JSON file.");
    }

    try {
        if (file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException("Unable to write temporary JSON file.");
        }
        @chmod($temporary, 0640);

        if (PHP_OS_FAMILY === 'Windows' && file_exists($path)) {
            $backup = $path . '.replace-backup';
            @unlink($backup);
            if (!rename($path, $backup)) {
                throw new RuntimeException("Unable to prepare JSON replacement.");
            }
            if (!rename($temporary, $path)) {
                @rename($backup, $path);
                throw new RuntimeException("Unable to replace JSON file.");
            }
            @unlink($backup);
        } elseif (!rename($temporary, $path)) {
            throw new RuntimeException("Unable to replace JSON file.");
        }
    } finally {
        if (file_exists($temporary)) {
            @unlink($temporary);
        }
    }
}

function append_private_log($filename, $label, $data = [])
{
    $directory = __DIR__ . '/runtime/logs';
    ensure_private_directory($directory);
    $entry = [
        'timestamp' => date(DATE_ATOM),
        'label' => $label,
        'data' => $data,
    ];
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line !== false) {
        file_put_contents($directory . '/' . $filename, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

