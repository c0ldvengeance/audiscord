<?php

require_once __DIR__ . '/rating_helper.php';

function pushcut_sanitize_diagnostic($value, $maximum_length = 240)
{
    if (!is_string($value) || $value === '') {
        return '';
    }

    // Diagnostics are deliberately reduced to printable ASCII before logging.
    $value = str_replace('\\/', '/', $value);
    $value = preg_replace('/[^\x20-\x7E]+/', ' ', $value);
    $value = preg_replace('~https?://\S+~i', '[redacted-url]', (string)$value);
    $value = preg_replace(
        '/\b(token|secret|api[_-]?key|authorization)\b["\']?\s*[:=]\s*["\']?[^"\s,}]+/i',
        '$1=[redacted]',
        (string)$value
    );
    $value = preg_replace('/\b[A-Za-z0-9_-]{24,}\b/', '[redacted]', (string)$value);
    $value = trim((string)preg_replace('/\s+/', ' ', (string)$value));

    return substr($value, 0, max(0, (int)$maximum_length));
}

function build_pushcut_rating_payload($base_url, $username, $book_id, $token, $title)
{
    $actions = [];

    // Pushcut accepts at most ten dynamic actions. Keep ratings 1-9 as direct
    // background requests and use the final action for the 10/11 browser choice.
    for ($rating = 1; $rating <= 9; $rating++) {
        $actions[] = [
            'name' => $rating . ' Star' . ($rating === 1 ? '' : 's'),
            'url' => build_rating_url(
                $base_url,
                'rating_receiver.php',
                $username,
                $book_id,
                $token,
                $rating
            ),
            'urlBackgroundOptions' => ['httpMethod' => 'GET'],
        ];
    }

    $actions[] = [
        'name' => '10 or 11 Stars',
        'url' => build_rating_url(
            $base_url,
            'book_rater.php',
            $username,
            $book_id,
            $token
        ),
    ];

    return json_encode([
        'title' => 'Book Finished!',
        'text' => 'Tap a rating for: ' . (string)$title,
        'image' => rtrim((string)$base_url, '/')
            . '/images/cover_' . rawurlencode((string)$book_id) . '.jpg',
        'actions' => $actions,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
