<?php
// config.php

$current_dir = basename(__DIR__);

$path_prefix = ($current_dir === 'audiscord') ? "" : "/" . $current_dir;
//$web_base_url = "https://audiscord.orderingsystem.org" . $path_prefix;

$web_base_url = "https://audiscord.orderingsystem.org/";

$abs_url = "http://andreasaronsson.com:13378/audiobookshelf";
$api_key = "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJrZXlJZCI6Ijk0YzFiMzlkLTIzZTAtNGJmOC05ODk3LTllZTc5YzM3YzkzNiIsIm5hbWUiOiJBdWRpc2NvcmQiLCJ0eXBlIjoiYXBpIiwiaWF0IjoxNzgxNTE4MDI5fQ.lGu0N25GV5TiVKrlu8GaV58XsXBGK3k6_mBZMOStcq8";
$global_is_testing = false; 

// Add to config.php

$community_config = [
    'webhook' => 'https://discord.com/api/webhooks/1519215470652297347/mX6Imf5jiEPaUvqaMMkQMwM7SXhsyfCeYKTxgdo4cOe8BcqJMkioBjI6y95wYLkx-wyn',
    'global_test_mode' => false // Toggle this to true to stop ALL community posts
];

// Load from JSON "database"
$json_data = file_get_contents(__DIR__ . '/users.json');
$users_config = json_decode($json_data, true);

foreach ($users_config as $username => &$cfg) {
    $use_test = ($cfg['is_testing_override'] !== null) ? $cfg['is_testing_override'] : $global_is_testing;
    $cfg['webhook'] = $use_test ? $cfg['test_webhook'] : $cfg['real_webhook'];
    // Ensure absolute path for state files
    $cfg['state_file'] = __DIR__ . '/' . $cfg['state_file'];
}
unset($cfg);

date_default_timezone_set('Europe/London');
?>
