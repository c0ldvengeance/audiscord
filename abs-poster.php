<?php
$abs_poster_is_direct_entrypoint = isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__;
$abs_poster_is_legacy_entrypoint = defined('ABS_POSTER_LEGACY_ENTRYPOINT')
    && ABS_POSTER_LEGACY_ENTRYPOINT === true;
$abs_poster_is_entrypoint = $abs_poster_is_direct_entrypoint || $abs_poster_is_legacy_entrypoint;

if ($abs_poster_is_direct_entrypoint) {
    require_once __DIR__ . '/polling_auth.php';
    require_polling_request_authorization();
}

/**
 * ABS Poster - The Polling Engine (Multi-User)
 * Checks Audiobookshelf for progress updates for multiple users.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notify_helper.php';
require_once __DIR__ . '/rating_helper.php';
require_once __DIR__ . '/pushcut_helper.php';

function send_push_request($url, $body, $headers)
{
    $last_status = 0;
    $last_error = '';
    $last_response_body = '';
    $attempts = 0;

    if (!is_string($body)) {
        return [
            'success' => false,
            'status' => 0,
            'error' => 'Request body was not encoded.',
            'attempts' => 0,
            'response_body' => '',
        ];
    }

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $attempts = $attempt;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $response = curl_exec($ch);
        $last_status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $last_error = pushcut_sanitize_diagnostic(curl_error($ch));
        $last_response_body = pushcut_sanitize_diagnostic(
            is_string($response) ? $response : ''
        );
        curl_close($ch);
        if ($response !== false && $last_status >= 200 && $last_status < 300) {
            return ['success' => true, 'status' => $last_status, 'attempts' => $attempt];
        }
        if ($attempt < 3 && ($response === false || $last_status === 429 || $last_status >= 500)) {
            usleep(250000 * $attempt);
            continue;
        }
        break;
    }
    return [
        'success' => false,
        'status' => $last_status,
        'error' => $last_error,
        'attempts' => $attempts,
        'response_body' => $last_response_body,
    ];
}

function run_abs_poster_poll()
{
    global $users_config, $global_is_testing, $web_base_url, $abs_url, $api_key;
    $messages = [];
    // Keep the legacy lock filename while the compatibility endpoint exists so all entrypoints serialize together.
    $poll_lock = acquire_file_lock(__DIR__ . '/runtime/audiscord-poll', true);
    if ($poll_lock === false) {
        return ['status' => 'already_running', 'messages' => []];
    }

    try {


// 1. Fetch user list ONCE for the whole household
$users_data = make_abs_request("/api/users");
if (!$users_data) {
    return ['status' => 'failure', 'messages' => []];
}
$users_list = isset($users_data['users']) ? $users_data['users'] : $users_data;

// 2. Iterate through each user defined in config.php
foreach ($users_config as $username => $u_config) {
    $user_is_testing = ($u_config['is_testing_override'] !== null)
        ? $u_config['is_testing_override']
        : $global_is_testing;
    $target_user_id = null;
    foreach ($users_list as $u) {
        if ($u['username'] === $username)
            $target_user_id = $u['id'];
    }
    if (!$target_user_id)
        continue;

    $state_file = $u_config['state_file'];
    $state_lock = acquire_file_lock($state_file);
    $state = read_json_file($state_file);
    $changes_made = false;

    $user_profile = make_abs_request("/api/users/" . $target_user_id);
    $progress_data = $user_profile['mediaProgress'] ?? [];

    foreach ($progress_data as $item) {
        $book_id = $item['libraryItemId'];
        $progress = (float) ($item['progress'] ?? 0);
        $is_finished = $item['isFinished'] ?? false;

        if (($state[$book_id]['status'] ?? '') === 'waiting_for_rating') {
            $holding_file = rating_holding_file($username, $book_id);
            $holding_lock = acquire_file_lock($holding_file);
            try {
                $pending_holding = load_rating_holding($username, $book_id);
            } finally {
                release_file_lock($holding_lock);
            }
            if (!is_array($pending_holding) || (int)($pending_holding['expires_at'] ?? 0) < time()) {
                $state[$book_id]['status'] = 'started';
                $changes_made = true;
                append_private_log('application.log', 'RATING LINK REISSUE REQUIRED', ['user' => $username, 'book_id' => $book_id]);
            }
        }

        // Trigger 1: Book Started
        if (!isset($state[$book_id]) || (isset($state[$book_id]['status']) && $state[$book_id]['status'] === 'finished')) {
            if ($progress >= 0.02 && $progress <= 0.90 && !$is_finished) {
                $meta_response = make_abs_request("/api/items/" . $book_id);
                if (!$meta_response)
                    continue;
                $meta = $meta_response['media']['metadata'] ?? [];

                $title = $meta['title'] ?? "Unknown Title";
                $duration_sec = (float) ($item['duration'] ?? ($meta_response['media']['duration'] ?? 0));
                $duration_str = floor($duration_sec / 3600) . "h " . floor(($duration_sec % 3600) / 60) . "m";
                $start_date = date("d/m/Y");

                // Cover Art Proxy
                $local_cover_path = __DIR__ . "/images/cover_" . $book_id . ".jpg";
                $public_cover_url = $web_base_url . "/images/cover_" . $book_id . ".jpg";
                if (!file_exists($local_cover_path)) {
                    $cover_data = file_get_contents($abs_url . "/api/items/" . $book_id . "/cover", false, stream_context_create(['http' => ['header' => "Authorization: Bearer $api_key"]]));
                    if ($cover_data)
                        file_put_contents($local_cover_path, $cover_data);
                }

                // Ensure you have these variables from your meta response:
                $search_string = $title;
                if (!empty($meta['authors'][0]['name'])) {
                    $search_string .= " " . $meta['authors'][0]['name'];
                }

                $series = $meta['series'][0]['name'] ?? "Standalone";
                $narrator = $meta['narrators'][0] ?? "Unknown";
                $url_link = "https://www.audible.co.uk/search?keywords=" . urlencode($search_string);
                $display_name = $u_config['nickname'] ?? ucfirst($username);
                $image_type = $u_config['image_style'] ?? 'thumbnail';

                $embed = [
                    "title" => "🎧 Book Started: " . $title,
                    "color" => 3447003,
                    $image_type => [
                         'url' => $public_cover_url
                    ],
                    "fields" => [
                        ["name" => "User", "value" => $display_name, "inline" => true],
                        ["name" => "Date Started", "value" => $start_date, "inline" => true],
                        ["name" => "", "value" => "", "inline" => false],
                        ["name" => "Author", "value" => ($meta['authors'][0]['name'] ?? "Unknown"), "inline" => true],
                        ["name" => "Narrator", "value" => $narrator, "inline" => true],
                        ["name" => "", "value" => "", "inline" => false],
                        ["name" => "Series", "value" => $series, "inline" => true],
                        ["name" => "Duration", "value" => $duration_str, "inline" => true],
                        ["name" => "", "value" => "[Book Link](" . $url_link . ")", "inline" => false]
                    ]
                ];

                $started_cycle = $state[$book_id]['finished_timestamp'] ?? 'first';
                $delivery = send_discord_notification(
                    $u_config['webhook'],
                    $embed,
                    $user_is_testing,
                    $username,
                    null,
                    'started:' . $book_id . ':' . $started_cycle
                );
                if (!$delivery['success']) {
                    append_private_log('application.log', 'STARTED DELIVERY FAILED', ['user' => $username, 'book_id' => $book_id]);
                    continue;
                }

                $state[$book_id] = [
                    "status" => "started",
                    "title" => $title,
                    "author" => $meta['authors'][0]['name'] ?? "Unknown",
                    "series" => $meta['series'][0]['name'] ?? "Standalone",
                    "duration" => $duration_str ?? "Standalone",                                        "narrator" => $meta['narrators'][0] ?? "Unknown",
                    "start_date" => date("d/m/Y"),
                    "start_timestamp" => time()
                ];
                $changes_made = true;
            }
        }
        // Trigger 2: Book Finished
        elseif (isset($state[$book_id]) && $state[$book_id]['status'] === "started" && ($is_finished || $progress >= 0.99)) {
            $display_name = $u_config['nickname'] ?? ucfirst($username);
            $start_time = isset($state[$book_id]['start_timestamp']) ? $state[$book_id]['start_timestamp'] : time();
            $finish_timestamp = isset($state[$book_id]['finished_timestamp']) ? (int)$state[$book_id]['finished_timestamp'] : time();
            $days_listening = max(1, ceil(($finish_timestamp - $start_time) / 86400));
            $finish_date = $state[$book_id]['finished_date'] ?? date("d/m/Y", $finish_timestamp);
            $title = $state[$book_id]['title'];
            $search_string = $title;
            if (!empty($state[$book_id]['author'])) {
                $search_string .= ' ' . $state[$book_id]['author'];
            }
            $url_link = "https://www.audible.co.uk/search?keywords=" . urlencode($search_string);
            $public_cover_url = $web_base_url . "/images/cover_" . $book_id . ".jpg";
            $embed = [
                "title" => "✅ Book Finished: " . $title,
                "color" => 5763719,
                 "thumbnail" => ["url" => $public_cover_url],
                "fields" => [
                    ["name" => "User", "value" => $display_name, "inline" => true],
                    ["name" => "Date Finished", "value" => $finish_date, "inline" => true],
                    ["name" => "", "value" => "", "inline" => false],
                    ["name" => "Author", "value" => $state[$book_id]['author'] ?? "Unknown", "inline" => true],
                    ["name" => "Narrator", "value" => $state[$book_id]['narrator'] ?? "Unknown", "inline" => true],
                    ["name" => "", "value" => "", "inline" => false],
                    ["name" => "Series", "value" => $state[$book_id]['series'] ?? "Standalone", "inline" => true],
                    ["name" => "Duration", "value" => $state[$book_id]['duration'] ?? "Unknown", "inline" => true],
                    ["name" => "", "value" => "", "inline" => false],
                    ["name" => "Listening Time", "value" => $days_listening . " Days", "inline" => true],
                    ["name" => "Book Rating", "value" => "Message Reaction 1️⃣-🔟", "inline" => true],
                    ["name" => "", "value" => "", "inline" => false],
                    ["name" => "", "value" => "[Book Link](" . $url_link . ")", "inline" => false]
                ]
            ];

            $next_status = null;
            if ($u_config['notifications_enabled']) {
                try {
                    $holding = create_rating_holding($username, $book_id, $embed);
                } catch (Throwable $error) {
                    append_private_log('application.log', 'RATING HOLDING CREATE FAILED', ['user' => $username, 'book_id' => $book_id]);
                    continue;
                }

                if ($u_config['push_app'] === 'pushcut') {
                    try {
                        $payload = build_pushcut_rating_payload(
                            $web_base_url,
                            $username,
                            $book_id,
                            $holding['token'],
                            $title
                        );
                    } catch (Throwable $error) {
                        @unlink($holding['path']);
                        append_private_log(
                            'application.log',
                            'RATING PUSH PAYLOAD FAILED',
                            ['user' => $username, 'book_id' => $book_id]
                        );
                        continue;
                    }
                    $push_result = send_push_request(
                        $u_config['push_webhook_url'],
                        $payload,
                        ['Content-Type: application/json']
                    );
                } else {
                    $rating_page_url = build_rating_url($web_base_url, 'book_rater.php', $username, $book_id, $holding['token']);
                    $push_result = send_push_request(
                        $u_config['push_webhook_url'],
                        "Finished: " . $title,
                        ["Click: " . $rating_page_url]
                    );
                }

                if (!$push_result['success']) {
                    @unlink($holding['path']);
                    append_private_log('application.log', 'RATING PUSH FAILED', [
                        'user' => $username,
                        'book_id' => $book_id,
                        'status' => (int)($push_result['status'] ?? 0),
                        'curl_error' => (string)($push_result['error'] ?? ''),
                        'attempts' => (int)($push_result['attempts'] ?? 0),
                        'response_body' => (string)($push_result['response_body'] ?? ''),
                    ]);
                    continue;
                }
                $next_status = 'waiting_for_rating';
            } else {
                $delivery = send_discord_notification(
                    $u_config['webhook'],
                    $embed,
                    $user_is_testing,
                    $username,
                    null,
                    'finished:' . $book_id . ':' . ($state[$book_id]['start_timestamp'] ?? 'unknown')
                );
                if (!$delivery['success']) {
                    append_private_log('application.log', 'FINISHED DELIVERY FAILED', ['user' => $username, 'book_id' => $book_id]);
                    continue;
                }
                $next_status = 'finished';
                $messages[] = "Notification Status: Sent to Discord Webhook. (Testing Mode: " . ($user_is_testing ? 'ON' : 'OFF') . ")<br>";
            }

            $state[$book_id] = array_merge($state[$book_id], [
                "status" => $next_status,
                "title" => $title,
                "book_id" => $book_id,
                "display_name" => $display_name,
                "start_date" => $state[$book_id]['start_date'],
                "start_timestamp" => $state[$book_id]['start_timestamp'],
                "finished_date" => $finish_date,
                "finished_timestamp" => $finish_timestamp
            ]);
            $changes_made = true;
        }
    }
    if ($changes_made) {
        write_json_file_atomic($state_file, $state);
    }
    release_file_lock($state_lock);
}

        return [
            'status' => 'success',
            'messages' => $messages,
        ];
    } finally {
        release_file_lock($poll_lock);
    }
}

if ($abs_poster_is_entrypoint) {
    echo "<div style='background: #333; color: #fff; padding: 10px; font-family: monospace; border-bottom: 2px solid #ffcc00;'>";
    echo "ABS POSTER ENGINE | Version: 1.0.4 | " . date('H:i:s');
    echo "</div>";

    try {
        $poll_result = run_abs_poster_poll();
    } catch (Throwable $error) {
        $poll_result = ['status' => 'failure', 'messages' => []];
    }

    if (($poll_result['status'] ?? '') === 'already_running') {
        http_response_code(409);
        echo 'ABS Poster is already running.';
    } elseif (($poll_result['status'] ?? '') !== 'success') {
        http_response_code(502);
        echo 'ABS Poster polling failed.';
    } else {
        foreach ($poll_result['messages'] ?? [] as $poll_message) {
            echo $poll_message;
        }
    }
}
?>
