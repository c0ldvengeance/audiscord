<?php

/**
 * Temporary legacy compatibility endpoint.
 *
 * Keep this file until the scheduled polling URL has been migrated to
 * abs-poster.php. Authentication happens before the new endpoint is loaded.
 */
require_once __DIR__ . '/polling_auth.php';
require_polling_request_authorization();

define('ABS_POSTER_LEGACY_ENTRYPOINT', true);
require_once __DIR__ . '/abs-poster.php';
