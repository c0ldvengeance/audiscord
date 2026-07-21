<?php
// rating_receiver.php - Multi-User Version

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notify_helper.php';

// 1. Get incoming parameters
$book_id = $_GET['book_id'] ?? null;
$rating_number = $_GET['rating'] ?? null;
$user = $_GET['user'] ?? null;

if (!$book_id || !$rating_number || !$user || !isset($users_config[$user])) {
    die("Error: Missing book ID, rating, or invalid user.");
}

// 2. Find the holding file
$holding_file = __DIR__ . "/holding_" . $book_id . ".json";
if (!file_exists($holding_file)) {
    die("Error: No holding data found for book ID $book_id.");
}

// 3. Load State & Calculate Duration using the recorded finish time
$duration_str = "Unknown";
$state_file = $users_config[$user]['state_file']; // Uses the path defined in config
$state = file_exists($state_file) ? json_decode(file_get_contents($state_file), true) : [];
$book_state = $state[$book_id] ?? [];
$start_ts = $book_state['start_timestamp'] ?? 0;
$finish_ts = $book_state['finished_timestamp'] ?? time();
$finished_date = $book_state['finished_date'] ?? date("d/m/Y", $finish_ts);
$user_display_name = $book_state['display_name'] ?? ($users_config[$user]['nickname'] ?? $user);

if ($start_ts > 0) {
    $diff_seconds = max(0, $finish_ts - $start_ts);
    $duration_days = floor($diff_seconds / 86400);
    $duration_str = ($duration_days < 1) ? "Less than 1 Day" : $duration_days . " Days";
}

// 4. Prepare separate Personal and Community Discord payloads
$discord_payload = json_decode(file_get_contents($holding_file), true);
$rating = (int)$rating_number;
$stars = ($rating >= 11) ? (str_repeat("⭐", 10) . " 🏆") : str_repeat("⭐", $rating);

$community_payload = $discord_payload['embeds'][0];
foreach ($community_payload['fields'] as &$field) {
    if (($field['name'] ?? '') === 'Book Rating') {
        $field['value'] = $rating . '/10';
        break;
    }
}
unset($field);

$personal_payload = $community_payload;
$personal_payload['fields'] = [
    // Top row: 
    ["name" => "User", "value" => $user_display_name, "inline" => true],
    ["name" => "Date Finished", "value" => $finished_date, "inline" => true],
    ["name" => "Listening Time", "value" => $duration_str, "inline" => true],  

    // Break to next row
    ["name" => "", "value" => "", "inline" => false],
    
    // Bottom row: 
    ["name" => "Rating", "value" => $stars, "inline" => false]
];

// 5. Update State
if (isset($state[$book_id])) {
    $state[$book_id]['status'] = 'finished';
    $state[$book_id]['rating'] = $rating;
    $state[$book_id]['display_name'] = $user_display_name;
    file_put_contents($state_file, json_encode($state, JSON_PRETTY_PRINT));
}

// 6. Fire the separate payloads to Discord through the central delivery helper
$webhook_url = $users_config[$user]['webhook'];
$user_is_testing = ($users_config[$user]['is_testing_override'] !== null)
    ? $users_config[$user]['is_testing_override']
    : $global_is_testing;

send_discord_notification($webhook_url, $personal_payload, $user_is_testing, $user, $community_payload);

// 7. Clean up
unlink($holding_file);
echo "success";
?>