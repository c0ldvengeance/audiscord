<?php

require_once dirname(__DIR__) . '/manual_polling_helper.php';

function manual_polling_test_assert($condition, $label)
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
        exit(1);
    }
}

$fixture = tempnam(sys_get_temp_dir(), 'abs-manual-polling-test-');
if ($fixture === false) {
    fwrite(STDERR, "FAIL: unable to create test fixture\n");
    exit(1);
}

$runner_called = false;
$runner = function () use (&$runner_called) {
    $runner_called = true;
    return ['status' => 'success'];
};

try {
    file_put_contents($fixture, "<?php return [];\n");
    $result = perform_manual_polling_check($fixture, $runner);
    manual_polling_test_assert($result['status'] === 'failure', 'missing token configuration fails closed');
    manual_polling_test_assert(!$runner_called, 'runner is not called without token configuration');

    $dummy_token = str_repeat('M', POLLING_TOKEN_MIN_LENGTH);
    file_put_contents(
        $fixture,
        "<?php return ['polling_token' => " . var_export($dummy_token, true) . "];\n"
    );

    $result = perform_manual_polling_check($fixture, $runner);
    manual_polling_test_assert($result['status'] === 'success', 'successful runner status is preserved');
    manual_polling_test_assert($runner_called, 'runner is called with valid server-side configuration');

    $result = perform_manual_polling_check($fixture, function () {
        return ['status' => 'already_running'];
    });
    manual_polling_test_assert($result['status'] === 'already_running', 'lock contention status is preserved');

    $result = perform_manual_polling_check($fixture, function () {
        throw new RuntimeException('internal detail must not escape');
    });
    manual_polling_test_assert($result['status'] === 'failure', 'internal exceptions become generic failures');

    $result = perform_manual_polling_check($fixture, function () {
        return ['status' => 'unexpected'];
    });
    manual_polling_test_assert($result['status'] === 'failure', 'unexpected runner results fail closed');

    $management_source = file_get_contents(dirname(__DIR__) . '/manage_users.php');
    manual_polling_test_assert(is_string($management_source), 'management source is readable');
    manual_polling_test_assert(strpos($management_source, 'name="action" value="run_manual_check"') !== false, 'manual check is a POST action');
    manual_polling_test_assert(strpos($management_source, 'onsubmit="return confirm(') !== false, 'manual check requires confirmation');
    manual_polling_test_assert(strpos($management_source, '?token=') === false, 'management page contains no polling-token URL');
    manual_polling_test_assert(strpos($management_source, 'name="token"') === false, 'management page contains no token form field');
    manual_polling_test_assert(strpos($management_source, 'polling_token') === false, 'polling token is not referenced by browser page code');
    manual_polling_test_assert(strpos($management_source, "header('Location: manage_users.php');") !== false, 'manual action uses a clean redirect');

    $abs_poster_source = file_get_contents(dirname(__DIR__) . '/abs-poster.php');
    manual_polling_test_assert(is_string($abs_poster_source), 'polling source is readable');
    manual_polling_test_assert(strpos($abs_poster_source, 'function run_abs_poster_poll()') !== false, 'polling logic is exposed as an internal service');
    $authorization_position = strpos($abs_poster_source, "require_polling_request_authorization();");
    $configuration_position = strpos($abs_poster_source, "require_once __DIR__ . '/config.php';");
    manual_polling_test_assert($authorization_position !== false && $configuration_position !== false && $authorization_position < $configuration_position, 'direct web authorization remains before application configuration');
    manual_polling_test_assert(strpos($abs_poster_source, "acquire_file_lock(__DIR__ . '/runtime/audiscord-poll', true)") !== false, 'manual and scheduled polling use the existing lock');
    $legacy_source = file_get_contents(dirname(__DIR__) . '/audiscord.php');
    manual_polling_test_assert(is_string($legacy_source), 'legacy compatibility endpoint is readable');
    $legacy_authorization_position = strpos($legacy_source, 'require_polling_request_authorization();');
    $legacy_bootstrap_position = strpos($legacy_source, "require_once __DIR__ . '/abs-poster.php';");
    manual_polling_test_assert($legacy_authorization_position !== false && $legacy_bootstrap_position !== false && $legacy_authorization_position < $legacy_bootstrap_position, 'legacy endpoint authorizes before loading the polling engine');
    manual_polling_test_assert(strpos($legacy_source, "define('ABS_POSTER_LEGACY_ENTRYPOINT', true);") !== false, 'legacy endpoint invokes the new endpoint internally');
    manual_polling_test_assert(strpos($legacy_source, 'Location:') === false, 'legacy endpoint does not redirect');

    $helper_source = file_get_contents(dirname(__DIR__) . '/manual_polling_helper.php');
    manual_polling_test_assert(is_string($helper_source), 'manual helper source is readable');
    manual_polling_test_assert(strpos($helper_source, "require_once __DIR__ . '/abs-poster.php';") !== false && strpos($helper_source, "\$runner = 'run_abs_poster_poll';") !== false, 'manual helper invokes the shared ABS Poster polling service');
    manual_polling_test_assert(strpos($helper_source, 'global $web_base_url, $abs_url, $api_key, $rating_signing_secret;') !== false && strpos($helper_source, 'global $global_is_testing, $community_config, $users_file, $users_config;') !== false, 'internal include preserves global configuration scope');
    manual_polling_test_assert(strpos($helper_source, 'curl_') === false, 'manual helper makes no external HTTP request');
    manual_polling_test_assert(strpos($helper_source, 'shell_exec') === false && strpos($helper_source, 'exec(') === false, 'manual helper invokes no shell command');
} finally {
    @unlink($fixture);
}

echo "Manual polling tests passed.\n";
