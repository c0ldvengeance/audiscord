<?php
// rating_receiver.php - Multi-User Version
require_once __DIR__ . '/config.php';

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

// 3. Update State & Calculate Duration
$duration_str = "Unknown";
$state_file = $users_config[$user]['state_file']; // Uses the path defined in config

if (file_exists($state_file)) {
    $state = json_decode(file_get_contents($state_file), true);
    if (isset($state[$book_id])) {
        // Calculate duration based on saved start_timestamp
        $start_ts = $state[$book_id]['start_timestamp'] ?? 0;
        $finish_ts = time(); // Use current time as finished time
        
        if ($start_ts > 0) {
            $diff_seconds = $finish_ts - $start_ts;
            $duration_days = floor($diff_seconds / 86400);
            $duration_str = ($duration_days < 1) ? "Less than 1 Day" : $duration_days . " Days";
        }

        // Update state
        $state[$book_id]['status'] = 'finished';
        $state[$book_id]['rating'] = (int)$rating_number;
        file_put_contents($state_file, json_encode($state, JSON_PRETTY_PRINT));
    }
}

// 4. Prepare Discord Payload
$discord_payload = json_decode(file_get_contents($holding_file), true);
$rating = (int)$rating_number;
$stars = ($rating >= 11) ? (str_repeat("⭐", 10) . " 🏆") : str_repeat("⭐", $rating);

$user_display_name = $state[$book_id]['display_name'] ?? $user;

$discord_payload['embeds'][0]['fields'] = [
    // Top row: User and Date
    ["name" => "User", "value" => $user_display_name, "inline" => true],
    ["name" => "Date Finished", "value" => date("d/m/Y"), "inline" => true],
    
    // Break to next row
    ["name" => "", "value" => "", "inline" => false],
    
    // Bottom row: Time and Rating
    ["name" => "Listening Time", "value" => $duration_str, "inline" => false],
    ["name" => "Rating", "value" => $stars, "inline" => false]
];

// 5. Fire the payload to Discord
$webhook_url = $users_config[$user]['webhook'];
$ch = curl_init($webhook_url);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-type: application/json']);
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($discord_payload));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$result = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code !== 204) {
    die("Discord Error (Code $http_code): " . $result);
}

// 6. Clean up
unlink($holding_file);
echo "success";
?>