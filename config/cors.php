<?php

// Comma-separated env value -> clean array (blank entries dropped)
$csv = fn(string $key, array $default): array => ($raw = env($key)) === null
    ? $default
    : array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],

    // Which websites may call this API from a browser. Set CORS_ALLOWED_ORIGINS
    // (comma-separated) to your frontend's address(es); it REPLACES this list.
    'allowed_origins' => $csv('CORS_ALLOWED_ORIGINS', [
        'http://localhost:5173',
        'https://commerceflow-frontend.vercel.app',
        'https://commerceflow-frontend-git-main-arham-chowdhury-s-projects.vercel.app',
    ]),

    // Regexes for origins that can't be listed one by one (e.g. Vercel preview
    // URLs). Set CORS_ALLOWED_ORIGIN_PATTERNS (comma-separated regexes) to
    // replace; set it to an empty string to allow none.
    'allowed_origins_patterns' => $csv('CORS_ALLOWED_ORIGIN_PATTERNS', [
        // This allows ALL vercel.app preview URLs automatically
        '#^https://commerceflow-frontend.*\.vercel\.app$#',
    ]),

    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
