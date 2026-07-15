<?php
/**
 * Backend-only config for Mitra image access.
 *
 * Prefer setting MITRA_IMAGE_API_KEY in the web server/PHP-FPM environment.
 * If the server cannot expose env vars, set api_key here on the backend only.
 */
return [
    'api_key' => getenv('MITRA_IMAGE_API_KEY') ?: ((is_file(__DIR__ . '/config.local.php') ? (require __DIR__ . '/config.local.php') : [])['MITRA_IMAGE_API_KEY'] ?? ''),
];
