<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$path = request_path();

if (preg_match('#^/(src|schema|data|tests)(/|$)#', $path) === 1 || $path === '/config.php') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Bulunamadı.';
    return;
}

$asset = __DIR__ . $path;
if (str_starts_with($path, '/assets/') && is_file($asset)) {
    $real = realpath($asset);
    $root = realpath(__DIR__ . '/assets');
    if ($real !== false && $root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        $types = ['css' => 'text/css', 'js' => 'text/javascript'];
        $ext = pathinfo($real, PATHINFO_EXTENSION);
        if (isset($types[$ext])) {
            send_asset_headers();
            header('Content-Type: ' . $types[$ext] . '; charset=utf-8');
            readfile($real);
            return;
        }
    }
}

if (str_starts_with($path, '/api/')) {
    handle_api($path);
    return;
}

if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, must-revalidate');
    header('CDN-Cache-Control: no-store');
    header('Pragma: no-cache');
    $html = file_get_contents(__DIR__ . '/index.html');
    if ($html === false) {
        http_response_code(500);
        echo 'Sayfa okunamadı.';
        return;
    }
    echo render_page($html);
    return;
}

function render_page(string $html): string
{
    return str_replace(
        ['{{base}}', '{{asset_css}}', '{{asset_js}}'],
        [request_base(), asset_url('/assets/app.css'), asset_url('/assets/app.js')],
        $html
    );
}

function asset_url(string $path): string
{
    $file = __DIR__ . $path;
    $version = is_file($file) ? (string) filemtime($file) : '0';
    return request_base() . $path . '?v=' . rawurlencode($version);
}

function send_asset_headers(): void
{
    header('Cache-Control: no-store, must-revalidate');
    header('CDN-Cache-Control: no-store');
    header('Pragma: no-cache');
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Bulunamadı.';

function handle_api(string $path): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    try {
        $game = app_game();
        $token = (string) ($_COOKIE['player_token'] ?? '');
        $body = request_json();
        $state = match ($method . ' ' . $path) {
            'GET /api/state' => $game->stateForToken($token !== '' ? $token : null),
            'POST /api/rooms' => $game->createRoom((string) ($body['displayName'] ?? '')),
            'POST /api/rooms/join' => $game->joinRoom((string) ($body['code'] ?? ''), (string) ($body['displayName'] ?? '')),
            'POST /api/rooms/start' => $game->start($token),
            'POST /api/rooms/ready' => $game->markRoundReady($token),
            'POST /api/rooms/next' => $game->nextRound($token),
            'POST /api/rooms/finish' => $game->finish($token),
            'POST /api/rooms/leave' => $game->leave($token),
            'POST /api/answers' => $game->saveAnswer($token, (string) ($body['category'] ?? ''), (string) ($body['value'] ?? '')),
            'POST /api/answers/invalid' => $game->setInvalid(
                $token,
                (int) ($body['playerId'] ?? 0),
                (string) ($body['category'] ?? ''),
                (bool) ($body['invalid'] ?? true)
            ),
            default => null,
        };
        if ($state === null) {
            json_out(['error' => 'Bulunamadı.'], 404);
            return;
        }
        json_out($state);
    } catch (GameException $e) {
        json_out(['error' => $e->getMessage()], $e->status);
    } catch (Throwable $e) {
        error_log($e->__toString());
        json_out(['error' => 'Sunucu hatası.'], 500);
    }
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    if (strlen($raw) > 4000) {
        throw new GameException('İstek çok büyük.', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new GameException('JSON bekleniyor.', 400);
    }
    return $data;
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

function request_path(): string
{
    $uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
    $base = request_base();
    if ($base !== '' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base)) ?: '/';
    }
    if ($uri === '' || $uri === false) {
        return '/';
    }
    return $uri[0] === '/' ? $uri : '/' . $uri;
}

function request_base(): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    if (!str_ends_with($script, 'index.php')) {
        return '';
    }
    $dir = dirname($script);
    if ($dir === '/' || $dir === '.' || $dir === '') {
        return '';
    }
    return rtrim($dir, '/');
}
