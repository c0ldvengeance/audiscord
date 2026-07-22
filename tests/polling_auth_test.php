<?php

require_once dirname(__DIR__) . '/polling_auth.php';

function polling_test_assert($condition, $label)
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
}

$fixture = tempnam(sys_get_temp_dir(), 'abs-polling-test-');
if ($fixture === false) {
    fwrite(STDERR, "FAIL: unable to create test fixture\n");
    exit(1);
}

$dummy_token = str_repeat('T', POLLING_TOKEN_MIN_LENGTH);

try {
    polling_test_assert(
        polling_request_is_authorized(true, [], $fixture . '.missing'),
        'CLI execution remains authorized without polling configuration'
    );
    polling_test_assert(
        !polling_request_is_authorized(false, [], $fixture . '.missing'),
        'web execution rejects missing private configuration'
    );

    file_put_contents($fixture, "<?php return ['polling_token' => 'short'];\n");
    polling_test_assert(
        !polling_request_is_authorized(false, ['token' => 'short'], $fixture),
        'web execution rejects short configured tokens'
    );

    $fixture_source = "<?php\necho 'fixture output must be suppressed';\nreturn ['polling_token' => "
        . var_export($dummy_token, true) . "];\n";
    file_put_contents($fixture, $fixture_source);
    polling_test_assert(
        !polling_request_is_authorized(false, [], $fixture),
        'web execution rejects a missing supplied token'
    );
    polling_test_assert(
        !polling_request_is_authorized(false, ['token' => ['invalid']], $fixture),
        'web execution rejects a non-string supplied token'
    );
    polling_test_assert(
        !polling_request_is_authorized(false, ['token' => str_repeat('X', POLLING_TOKEN_MIN_LENGTH)], $fixture),
        'web execution rejects an incorrect supplied token'
    );
    polling_test_assert(
        polling_request_is_authorized(false, ['token' => $dummy_token], $fixture),
        'web execution accepts the matching supplied token'
    );
} finally {
    @unlink($fixture);
}

echo "Polling authorization tests passed.\n";
