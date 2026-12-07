<?php

declare(strict_types=1);

$root = __DIR__;

return [
    'driver' => getenv('ISIMSEHIR_DB') ?: 'sqlite',
    'sqlite' => getenv('ISIMSEHIR_SQLITE') ?: $root . '/data/game.sqlite',
    'mysql' => [
        'dsn' => getenv('ISIMSEHIR_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;dbname=isimsehir;charset=utf8mb4',
        'user' => getenv('ISIMSEHIR_MYSQL_USER') ?: 'isimsehir',
        'pass' => getenv('ISIMSEHIR_MYSQL_PASSWORD') ?: '',
    ],
    'round_seconds' => 120,
    'max_rounds' => 10,
    'min_players' => 2,
    'max_players' => 12,
];
