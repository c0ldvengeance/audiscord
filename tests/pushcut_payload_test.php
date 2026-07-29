<?php

require_once dirname(__DIR__) . '/pushcut_helper.php';

function pushcut_test_assert($condition, $label)
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
}

function pushcut_test_query($url)
{
    $query = [];
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    return $query;
}

$base_url = 'https://example.invalid/abs-poster';
$username = 'test-user';
$book_id = '43adf0d9-569b-471f-9afd-80d50e8723d8';
$token = 'TEST_ONLY_RATING_TOKEN_1234567890';
$payload = build_pushcut_rating_payload(
    $base_url,
    $username,
    $book_id,
    $token,
    'Offline Test Book'
);
$decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

pushcut_test_assert(is_array($decoded), 'payload is valid JSON');
pushcut_test_assert(count($decoded['actions'] ?? []) === 10, 'payload respects the ten-action limit');
pushcut_test_assert(
    ($decoded['image'] ?? '') === $base_url . '/images/cover_' . $book_id . '.jpg',
    'cover URL is formatted correctly'
);

foreach ($decoded['actions'] as $index => $action) {
    pushcut_test_assert(!array_key_exists('type', $action), 'actions omit the unsupported type field');
    pushcut_test_assert(
        strpos((string)($action['name'] ?? ''), "\n") === false
            && strpos((string)($action['name'] ?? ''), "\r") === false,
        'action names are single-line'
    );
    pushcut_test_assert(
        preg_match('/^[\x20-\x7E]+$/D', (string)($action['name'] ?? '')) === 1,
        'action names are short printable ASCII without repeated emoji'
    );
    pushcut_test_assert(
        filter_var($action['url'] ?? '', FILTER_VALIDATE_URL) !== false,
        'action URL is valid'
    );

    $query = pushcut_test_query($action['url']);
    pushcut_test_assert(($query['user'] ?? '') === $username, 'action URL contains the expected user');
    pushcut_test_assert(($query['book_id'] ?? '') === $book_id, 'action URL contains the expected book');
    pushcut_test_assert(($query['token'] ?? '') === $token, 'action URL contains the expected signed token');

    if ($index < 9) {
        pushcut_test_assert(
            parse_url($action['url'], PHP_URL_PATH) === '/abs-poster/rating_receiver.php',
            'direct rating action uses the receiver'
        );
        pushcut_test_assert((int)($query['rating'] ?? 0) === $index + 1, 'direct rating value is correct');
        pushcut_test_assert(
            ($action['urlBackgroundOptions'] ?? []) === ['httpMethod' => 'GET'],
            'direct rating uses a background GET'
        );
    } else {
        pushcut_test_assert(($action['name'] ?? '') === '10 or 11 Stars', 'final action labels both top ratings');
        pushcut_test_assert(
            parse_url($action['url'], PHP_URL_PATH) === '/abs-poster/book_rater.php',
            'final action opens the browser rating page'
        );
        pushcut_test_assert(!isset($query['rating']), 'browser choice does not preselect a rating');
        pushcut_test_assert(
            !array_key_exists('urlBackgroundOptions', $action),
            'browser choice is not sent as a background request'
        );
    }
}

$encoding_failed = false;
try {
    build_pushcut_rating_payload($base_url, $username, $book_id, $token, "Invalid\xFFTitle");
} catch (JsonException $error) {
    $encoding_failed = true;
}
pushcut_test_assert($encoding_failed, 'invalid UTF-8 fails before any request can be sent');

$diagnostic = pushcut_sanitize_diagnostic(
    "Failure https:\\/\\/api.pushcut.io\\/PRIVATE_WEBHOOK_SECRET\\/notifications\\/rating\n"
    . "token=PRIVATE_RATING_TOKEN_1234567890 "
    . "https:\\/\\/example.invalid\\/rating_receiver.php?token=PRIVATE_RATING_TOKEN_1234567890",
    120
);
pushcut_test_assert(strlen($diagnostic) <= 120, 'diagnostic response is length-limited');
pushcut_test_assert(strpos($diagnostic, 'PRIVATE_WEBHOOK_SECRET') === false, 'webhook secret is redacted');
pushcut_test_assert(strpos($diagnostic, 'PRIVATE_RATING_TOKEN') === false, 'rating token is redacted');
pushcut_test_assert(strpos($diagnostic, 'rating_receiver.php') === false, 'generated rating URL is redacted');

$poller_source = file_get_contents(dirname(__DIR__) . '/abs-poster.php');
pushcut_test_assert(strpos($poller_source, "'curl_error'") !== false, 'failure log records the cURL error');
pushcut_test_assert(strpos($poller_source, "'attempts'") !== false, 'failure log records attempt count');
pushcut_test_assert(strpos($poller_source, "'response_body'") !== false, 'failure log records response excerpt');
pushcut_test_assert(
    strpos($poller_source, "'push_webhook_url' =>") === false,
    'failure log does not include the webhook URL'
);

echo "Pushcut payload tests passed without sending a notification.\n";
