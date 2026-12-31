<?php

return [
    // Atraso entre approved -> processing e processing -> shipped. Só demonstração.
    'ship_delay_seconds' => (int) env('ORDERS_SHIP_DELAY_SECONDS', 5),
    // Dados fictícios para o seeder. Em Docker, montado em /contracts (somente leitura).
    'fixtures_path' => env('ORDERS_FIXTURES_PATH', base_path('../contracts/fixtures/orders.json')),
    'demo_password' => env('ORDERS_DEMO_PASSWORD', 'demo-password'),
    'outbox' => [
        // Idade mínima para o relay republicar uma linha pendente. Dá tempo à publicação imediata da requisição.
        'min_age_seconds' => (int) env('ORDERS_OUTBOX_MIN_AGE_SECONDS', 3),
        // Linhas já publicadas são apagadas depois deste prazo.
        'retention_hours' => (int) env('ORDERS_OUTBOX_RETENTION_HOURS', 24),
    ],
];
