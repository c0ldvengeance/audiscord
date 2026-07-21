<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/rating_helper.php';

function rating_page_escape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$user = isset($_GET['user']) ? (string)$_GET['user'] : '';
$book_id = isset($_GET['book_id']) ? (string)$_GET['book_id'] : '';
$token = isset($_GET['token']) ? (string)$_GET['token'] : '';
$holding_lock = null;
$page_error = '';
$title = '';
$cover = '';

try {
    if ($user === '' || $book_id === '' || $token === '' || !isset($users_config[$user])) {
        throw new RuntimeException('Invalid rating link.');
    }

    $holding_file = rating_holding_file($user, $book_id);
    if (!file_exists($holding_file)) {
        throw new RuntimeException('This rating link has already been used or is no longer available.');
    }

    $holding_lock = acquire_file_lock($holding_file);
    $holding = load_rating_holding($user, $book_id);
    if (!verify_rating_holding($holding, $user, $book_id, $token)) {
        throw new RuntimeException('Invalid or expired rating link.');
    }

    $state = read_json_file($users_config[$user]['state_file']);
    if (!isset($state[$book_id]) || ($state[$book_id]['status'] ?? '') !== 'waiting_for_rating') {
        throw new RuntimeException('This book is not waiting for a rating.');
    }

    $title = $state[$book_id]['title'] ?? 'Unknown Book';
    $cover = rtrim($web_base_url, '/') . '/images/cover_' . rawurlencode($book_id) . '.jpg';
} catch (Throwable $error) {
    http_response_code(400);
    $page_error = $error->getMessage();
} finally {
    release_file_lock($holding_lock);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rate Your Book</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 20px; background: #f4f4f9; color: #333; }
        .book-card { max-width: 560px; background: white; padding: 15px; border-radius: 12px; margin: 30px auto; box-shadow: 0 2px 8px rgba(0,0,0,0.1); display: flex; align-items: center; gap: 15px; }
        img { border-radius: 8px; width: 80px; height: auto; }
        .info { flex-grow: 1; }
        h2, h3 { margin-top: 0; }
        select, button { padding: 8px; border-radius: 6px; border: 1px solid #ccc; font-size: 14px; }
        button { background: #007bff; color: white; border: none; cursor: pointer; }
        .error { max-width: 560px; margin: 30px auto; padding: 15px; background: #fff; border-radius: 8px; color: #842029; }
    </style>
</head>
<body>
<?php if ($page_error !== ''): ?>
    <div class="error"><?= rating_page_escape($page_error) ?></div>
<?php else: ?>
    <div class="book-card">
        <img src="<?= rating_page_escape($cover) ?>" alt="Book cover">
        <div class="info">
            <h2>Rate Your Book</h2>
            <h3><?= rating_page_escape($title) ?></h3>
            <form class="rating-form" onsubmit="submitRating(event)">
                <input type="hidden" name="book_id" value="<?= rating_page_escape($book_id) ?>">
                <input type="hidden" name="user" value="<?= rating_page_escape($user) ?>">
                <input type="hidden" name="token" value="<?= rating_page_escape($token) ?>">
                <select name="rating">
                    <?php for ($i = 1; $i <= 11; $i++): ?>
                        <option value="<?= $i ?>"><?= $i ?><?= $i === 11 ? ' &#127942;' : ' Stars' ?></option>
                    <?php endfor; ?>
                </select>
                <button type="submit">Submit</button>
            </form>
            <div class="message" hidden></div>
        </div>
    </div>
<?php endif; ?>
<script>
async function submitRating(event) {
    event.preventDefault();
    const form = event.target;
    const message = form.nextElementSibling;

    try {
        const params = new URLSearchParams(new FormData(form));
        const response = await fetch('rating_receiver.php?' + params.toString(), {
            method: 'GET',
            credentials: 'same-origin'
        });
        const body = await response.text();
        if (!response.ok || body.trim() !== 'success') {
            throw new Error(body || 'Rating could not be saved.');
        }
        form.hidden = true;
        message.textContent = 'Rated successfully!';
        message.style.color = 'green';
        message.hidden = false;
    } catch (error) {
        message.textContent = error.message || 'Network error.';
        message.style.color = '#842029';
        message.hidden = false;
    }
}
</script>
</body>
</html>