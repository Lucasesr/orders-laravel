<?php

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'OPTIONS'],
    // Só as portas de desenvolvimento locais: interface Angular (4721) e app Flutter (4741).
    'allowed_origins' => ['http://localhost:4721', 'http://127.0.0.1:4721', 'http://localhost:4741', 'http://127.0.0.1:4741'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Requested-With'],
    'exposed_headers' => ['Retry-After'],
    'max_age' => 600,
    'supports_credentials' => false,
];
