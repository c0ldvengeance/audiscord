<?php
/**
 * Audiscord - The Polling Engine (Multi-User)
 * Checks Audiobookshelf for progress updates for multiple users.
 */
echo "<div style='background: #333; color: #fff; padding: 10px; font-family: monospace; border-bottom: 2px solid #ffcc00;'>";
echo "AUDISCORD ENGINE | Version: 1.0.4 | " . date('H:i:s');
echo "</div>";

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notify_helper.php';

// 1. Fetch user list ONCE for the whole household
$users_data = make_abs_request("/api/users");
if (!$users_data)
    die("Failed to connect to Audiobookshelf.");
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
    $state = file_exists($state_file) ? json_decode(file_get_contents($state_file), true) : [];
    $changes_made = false;

    $user_profile = make_abs_request("/api/users/" . $target_user_id);
    $progress_data = $user_profile['mediaProgress'] ?? [];

    foreach ($progress_data as $item) {
        $book_id = $item['libraryItemId'];
        $progress = (float) ($item['progress'] ?? 0);
        $is_finished = $item['isFinished'] ?? false;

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

                send_discord_notification($u_config['webhook'], $embed, $user_is_testing, $username);
                echo "DEBUG RAW JSON: " . $json_data . "<br>";  

                $state[$book_id] = [
                    "status" => "started",
                    "title" => $title,                   
                    "author" => $meta['authors'][0]['name'] ?? "Unknown",
                    "series" => $meta['series'][0]['name'] ?? "Standalone",
                    "duration" => $duration_str ?? "Standalone",                    
                    "narrator" => $meta['narrators'][0] ?? "Unknown",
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
            $days_listening = max(1, ceil((time() - $start_time) / 86400));
            $url_link = "https://www.audible.co.uk/search?keywords=" . urlencode($search_string);
            $finish_date = date("d/m/Y");
            $title = $state[$book_id]['title'];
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

            if ($u_config['notifications_enabled']) {
                $holding_file = __DIR__ . "/holding_" . $book_id . ".json";
                file_put_contents($holding_file, json_encode(["embeds" => [$embed]]));

                // Pushcut / NTFY Logic
                if ($u_config['push_app'] == "pushcut") {
                    $actions = [];
                    for ($i = 1; $i <= 11; $i++) {
                        $label = $i . " Star" . ($i > 1 ? "s" : "") . "\n" . (($i == 11) ? str_repeat("⭐️", 10) . "🏆" : str_repeat("⭐️", $i));
                        $actions[] = [
                            "name" => $label,
                            "type" => "url",
                            "url" => $web_base_url . "/rating_receiver.php?book_id=" . $book_id . "&rating=" . $i . "&user=" . $username,
                            "urlBackgroundOptions" => ["httpMethod" => "GET"]
                        ];
                    }
                    $payload = json_encode([
                        "title" => "Book Finished!",
                        "text" => "Tap a rating for: " . $title,
                        "image" => $web_base_url . "/images/cover_" . $book_id . ".jpg",
                        "actions" => $actions
                    ]);

                    // --- DIAGNOSTIC LOGGING ---
                    echo "DEBUG: Sending Payload to Pushcut:<br>";
                    echo "<pre>" . htmlspecialchars($payload) . "</pre><br>";
                    // --------------------------

                    
                    $ch = curl_init($u_config['push_webhook_url']);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_exec($ch);
                } else {
                    $ch = curl_init($u_config['push_webhook_url']);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, "Finished: " . $title);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Click: shortcuts://run-shortcut?name=RateBook&input=" . $book_id]);
                    curl_exec($ch);
                }

            } else {
                //send_discord_webhook($u_config['webhook'], $embed);
                send_discord_notification($u_config['webhook'], $embed, $user_is_testing, $username);
                echo "Notification Status: Sent to Discord Webhook. ";
                echo "(Testing Mode: " . ($user_is_testing ? 'ON' : 'OFF') . ")<br>";
       
            }
            $state[$book_id] = [
                "status" => $u_config['notifications_enabled'] ? "waiting_for_rating" : "finished",
                "title" => $title,
                "book_id" => $book_id,
                "display_name" => $display_name,
                "start_date" => $state[$book_id]['start_date'],
                "start_timestamp" => $state[$book_id]['start_timestamp'],
                "finished_date" => $finish_date,
                "finished_timestamp" => time()
            ];
            $changes_made = true;
        }
    }
    if ($changes_made)
        file_put_contents($state_file, json_encode($state, JSON_PRETTY_PRINT));
}
?>