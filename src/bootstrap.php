<?php

declare(strict_types=1);

require_once __DIR__ . '/GameException.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Game.php';

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        $loaded = require dirname(__DIR__) . '/config.php';
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config;
}

function app_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = Database::connect(app_config());
    }
    return $pdo;
}

function app_game(): Game
{
    static $game = null;
    if ($game === null) {
        $game = new Game(app_db(), app_config());
    }
    return $game;
}
