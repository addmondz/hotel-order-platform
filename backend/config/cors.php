<?php

/*
 * The SPA and the API are served from the same origin, so no cross-origin access
 * is needed. Laravel's default answers /api/* with Access-Control-Allow-Origin: *;
 * an empty path list turns CORS headers off entirely.
 */
return [
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
