<?php

require_once __DIR__ . '/storage_helper.php';

function rating_holding_directory($username)
{
    return __DIR__ . '/runtime/holding/' . hash('sha256', (string)$username);
}

function rating_holding_file($username, $book_id)
{
    return rating_holding_directory($username) . '/' . hash('sha256', (string)$book_id) . '.json';
}

function rating_token_for_record($username, $book_id, $nonce)
{
    global $rating_signing_secret;
    if (!is_string($rating_signing_secret) || $rating_signing_secret === '') {
        throw new RuntimeException("Rating signing secret is not configured.");
    }

    return hash_hmac('sha256', $username . "\n" . $book_id . "\n" . $nonce, $rating_signing_secret);
}

function create_rating_holding($username, $book_id, $embed, $lifetime_seconds = 604800)
{
    $nonce = bin2hex(random_bytes(16));
    $created_at = time();
    $record = [
        'version' => 1,
        'username' => (string)$username,
        'book_id' => (string)$book_id,
        'nonce' => $nonce,
        'created_at' => $created_at,
        'expires_at' => $created_at + max(300, (int)$lifetime_seconds),
        'embed' => $embed,
    ];

    $path = rating_holding_file($username, $book_id);
    $holding_lock = acquire_file_lock($path);
    try {
        write_json_file_atomic($path, $record);
    } finally {
        release_file_lock($holding_lock);
    }

    return [
        'path' => $path,        'token' => rating_token_for_record($username, $book_id, $nonce),
        'record' => $record,
    ];
}

function load_rating_holding($username, $book_id)
{
    return read_json_file(rating_holding_file($username, $book_id), null);
}

function verify_rating_holding($record, $username, $book_id, $token)
{
    if (!is_array($record)
        || !isset($record['username'], $record['book_id'], $record['nonce'], $record['expires_at'], $record['embed'])
        || !hash_equals((string)$record['username'], (string)$username)
        || !hash_equals((string)$record['book_id'], (string)$book_id)
        || (int)$record['expires_at'] < time()) {
        return false;
    }

    $expected = rating_token_for_record($username, $book_id, $record['nonce']);
    return is_string($token) && hash_equals($expected, $token);
}

function build_rating_url($base_url, $endpoint, $username, $book_id, $token, $rating = null)
{
    $params = [
        'user' => $username,
        'book_id' => $book_id,
        'token' => $token,
    ];
    if ($rating !== null) {
        $params['rating'] = (int)$rating;
    }

    return rtrim($base_url, '/') . '/' . ltrim($endpoint, '/') . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

