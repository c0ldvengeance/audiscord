<?php
// rating_receiver.php - signed, single-use multi-user ratings

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notify_helper.php';
require_once __DIR__ . '/rating_helper.php';

function rating_error($message, $status)
{
    throw new RuntimeException($message, $status);
}

$book_id = isset($_GET['book_id']) ? (string)$_GET['book_id'] : '';
$user = isset($_GET['user']) ? (string)$_GET['user'] : '';
$token = isset($_GET['token']) ? (string)$_GET['token'] : '';
$rating = filter_input(INPUT_GET, 'rating', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 11],
]);
if (PHP_SAPI === 'cli' && isset($_GET['rating'])) {
    $rating = filter_var($_GET['rating'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 11],
    ]);
}

$holding_lock = null;
$state_lock = null;

try {
    if ($book_id === '' || $user === '' || $token === '' || !is_int($rating) || !isset($users_config[$user])) {
        rating_error('Invalid rating request.', 400);
    }
    $holding_file = rating_holding_file($user, $book_id);
    if (!file_exists($holding_file)) {
        rating_error('This rating link has already been used or is no longer available.', 404);
    }

    $state_file = $users_config[$user]['state_file'];
    $state_lock = acquire_file_lock($state_file);
    $holding_lock = acquire_file_lock($holding_file);
    $holding = load_rating_holding($user, $book_id);
    if (!verify_rating_holding($holding, $user, $book_id, $token)) {
        rating_error('Invalid or expired rating link.', 403);
    }

    $state = read_json_file($state_file);
    if (!isset($state[$book_id]) || ($state[$book_id]['status'] ?? '') !== 'waiting_for_rating') {
        rating_error('This book is not waiting for a rating.', 409);    }

    $book_state = $state[$book_id];
    $start_ts = (int)($book_state['start_timestamp'] ?? 0);
    $finish_ts = (int)($book_state['finished_timestamp'] ?? time());
    $finished_date = $book_state['finished_date'] ?? date('d/m/Y', $finish_ts);
    $saved_display_name = trim((string)($book_state['display_name'] ?? ''));
    $configured_nickname = trim((string)($users_config[$user]['nickname'] ?? ''));
    $user_display_name = $saved_display_name !== '' ? $saved_display_name : ($configured_nickname !== '' ? $configured_nickname : $user);

    $duration_str = 'Unknown';
    if ($start_ts > 0) {
        $duration_days = floor(max(0, $finish_ts - $start_ts) / 86400);
        $duration_str = $duration_days < 1 ? 'Less than 1 Day' : $duration_days . ' Days';
    }

    $community_payload = $holding['embed'];
    if (!isset($community_payload['fields']) || !is_array($community_payload['fields'])) {
        rating_error('Held message is missing its fields.', 500);
    }
    $rating_field_found = false;
    foreach ($community_payload['fields'] as &$field) {
        if (($field['name'] ?? '') === 'Book Rating') {
            $field['value'] = $rating . '/10';
            $rating_field_found = true;
            break;
        }
    }
    unset($field);
    if (!$rating_field_found) {
        rating_error('Held message is missing its rating field.', 500);
    }

    $stars = $rating === 11 ? (str_repeat('⭐', 10) . ' 🏆') : str_repeat('⭐', $rating);
    $personal_payload = $community_payload;
    $personal_payload['fields'] = [
        ['name' => 'User', 'value' => $user_display_name, 'inline' => true],
        ['name' => 'Date Finished', 'value' => $finished_date, 'inline' => true],
        ['name' => 'Listening Time', 'value' => $duration_str, 'inline' => true],
        ['name' => '', 'value' => '', 'inline' => false],
        ['name' => 'Rating', 'value' => $stars, 'inline' => false],
    ];

    if (empty($holding['delivered_at'])) {
        $user_is_testing = $users_config[$user]['is_testing_override'] !== null
            ? $users_config[$user]['is_testing_override']
            : $global_is_testing;
        $delivery = send_discord_notification(
            $users_config[$user]['webhook'],
            $personal_payload,
            $user_is_testing,
            $user,
            $community_payload,
            'finished:' . $book_id . ':' . ($book_state['start_timestamp'] ?? 'unknown')
        );
        if (!$delivery['success']) {
            rating_error('Discord delivery failed; please retry this rating link.', 503);
        }
        $holding['delivered_at'] = time();
        write_json_file_atomic($holding_file, $holding);
    }

    $state[$book_id]['status'] = 'finished';
    $state[$book_id]['rating'] = $rating;
    $state[$book_id]['display_name'] = $user_display_name;
    write_json_file_atomic($state_file, $state);
    if (!unlink($holding_file)) {
        append_private_log('application.log', 'RATING HOLDING CLEANUP FAILED', ['user' => $user, 'book_id' => $book_id]);
    }

    echo 'success';} catch (Throwable $error) {
    $status = (int)$error->getCode();
    http_response_code($status >= 400 && $status <= 599 ? $status : 500);
    append_private_log('application.log', 'RATING REQUEST FAILED', [
        'user' => $user,
        'book_id' => $book_id,
        'status' => http_response_code(),
        'reason' => $error->getMessage(),
    ]);
    echo $error->getMessage();
} finally {
    release_file_lock($state_lock);
    release_file_lock($holding_lock);
}
?>