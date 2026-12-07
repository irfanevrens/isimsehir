<?php

declare(strict_types=1);

$sqlite = sys_get_temp_dir() . '/isimsehir-smoke-' . getmypid() . '.sqlite';
@unlink($sqlite);
putenv('ISIMSEHIR_DB=sqlite');
putenv('ISIMSEHIR_SQLITE=' . $sqlite);

require dirname(__DIR__) . '/src/bootstrap.php';

$game = app_game();
$pdo = app_db();

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        echo "ok  {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL {$message}\n";
}

function tokenOf(PDO $pdo, int $playerId): string
{
    $statement = $pdo->prepare('SELECT token FROM players WHERE id = ?');
    $statement->execute([$playerId]);
    return (string) $statement->fetchColumn();
}

function cell(array $state, int $playerId, string $category): array
{
    foreach ($state['sheet']['rows'] as $row) {
        if ($row['playerId'] === $playerId) {
            return $row['cells'][$category];
        }
    }
    throw new RuntimeException('Satır yok');
}

try {
    $host = $game->createRoom('Fatma');
    check($host['room']['status'] === 'lobby', 'oda lobi olarak açılır');
    check(preg_match('/^\d{4}$/', $host['room']['code']) === 1, 'kod 4 rakam');
    $hostToken = tokenOf($pdo, $host['player']['id']);

    $failed = false;
    try {
        $game->start($hostToken);
    } catch (GameException $e) {
        $failed = $e->getMessage() === 'Başlamak için en az iki oyuncu gerekir.';
    }
    check($failed, 'tek kişi oyunu başlatamaz');

    $guest = $game->joinRoom($host['room']['code'], 'Ali');
    $guestToken = tokenOf($pdo, $guest['player']['id']);
    check(count($guest['players']) === 2, 'ikinci oyuncu katılır');

    $guestBlocked = false;
    try {
        $game->start($guestToken);
    } catch (GameException $e) {
        $guestBlocked = $e->getMessage() === 'Bunu yalnızca kurucu yapabilir.';
    }
    check($guestBlocked, 'katılan oyuncu oyunu başlatamaz');

    $playing = $game->start($hostToken);
    check($playing['room']['status'] === 'playing', 'kurucu turu başlatır');
    check($playing['myAnswers']['name'] === '', 'rakip cevabı görünmez');
    $letter = $playing['room']['letter'];

    $pdo->prepare('UPDATE rooms SET letter = ? WHERE code = ?')->execute(['S', $host['room']['code']]);
    $pdo->prepare('UPDATE rounds SET letter = ? WHERE room_id = (SELECT id FROM rooms WHERE code = ?)')->execute(['S', $host['room']['code']]);

    $game->saveAnswer($hostToken, 'name', 'Selin');
    $game->saveAnswer($hostToken, 'city', 'Samsun');
    $game->saveAnswer($hostToken, 'animal', 'aslan');
    $game->saveAnswer($guestToken, 'name', 'Selin');
    $game->saveAnswer($guestToken, 'city', 'samsun');
    $game->saveAnswer($guestToken, 'country', 'Sırbistan');

    $hidden = $game->stateForToken($hostToken);
    check($hidden['sheet'] === null, 'oyun sırasında kağıt kapalı');

    $half = $game->markRoundReady($guestToken);
    check($half['room']['status'] === 'playing', 'tek bitti turu bitirmez');
    check($half['myReady'] === true, 'misafir bitti işaretler');

    $locked = false;
    try {
        $game->saveAnswer($guestToken, 'plant', 'Salvia');
    } catch (GameException $e) {
        $locked = $e->getMessage() === 'Bitti işaretledikten sonra cevap değiştirilemez.';
    }
    check($locked, 'bitti sonrası cevap yazılmaz');

    $scored = $game->markRoundReady($hostToken);
    check($scored['room']['status'] === 'scoring', 'herkes bitti puanı açar');
    check($scored['room']['roundCloseReason'] === 'all_ready', 'kapanış nedeni herkes bitti');
    check(cell($scored, $host['player']['id'], 'name')['points'] === 5, 'aynı isim 5 puan');
    check(cell($scored, $guest['player']['id'], 'city')['points'] === 5, 'büyük küçük harf aynı şehir');
    check(cell($scored, $guest['player']['id'], 'country')['points'] === 10, 'tek ülke 10 puan');
    check(cell($scored, $host['player']['id'], 'animal')['points'] === 0, 'yanlış harf 0 puan');

    $late = false;
    try {
        $game->saveAnswer($hostToken, 'plant', 'Söğüt');
    } catch (GameException $e) {
        $late = true;
    }
    check($late, 'süre bitince cevap yazılmaz');

    $challenged = $game->setInvalid($hostToken, $guest['player']['id'], 'city', true);
    check(cell($challenged, $guest['player']['id'], 'city')['points'] === 0, 'itiraz puanı siler');
    check(cell($challenged, $host['player']['id'], 'city')['points'] === 10, 'kalan cevap tekil olur');

    $roundTwo = $game->nextRound($hostToken);
    check($roundTwo['room']['roundNumber'] === 2, 'sonraki tur açılır');
    check($roundTwo['room']['status'] === 'playing', 'yeni tur oynanıyor');
    check($roundTwo['myAnswers']['name'] === '', 'yeni tur kutuları boş');

    $pdo->prepare('UPDATE rooms SET letter = ? WHERE code = ?')->execute(['İ', $host['room']['code']]);
    $pdo->prepare(
        'UPDATE rounds SET letter = ? WHERE round_number = 2 AND room_id = (SELECT id FROM rooms WHERE code = ?)'
    )->execute(['İ', $host['room']['code']]);
    $game->saveAnswer($hostToken, 'city', 'İstanbul');
    $game->saveAnswer($guestToken, 'city', 'Isparta');
    $game->markRoundReady($hostToken);
    $dotted = $game->markRoundReady($guestToken);
    check(cell($dotted, $host['player']['id'], 'city')['points'] === 10, 'İ ile İstanbul sayılır');
    check(cell($dotted, $guest['player']['id'], 'city')['acceptable'] === false, 'I ile başlayan İ harfinde sayılmaz');

    $done = $game->finish($hostToken);
    check($done['room']['status'] === 'finished', 'kurucu oyunu bitirir');
    check($done['sheet']['rows'][0]['totalPoints'] >= $done['sheet']['rows'][1]['totalPoints'], 'bitişte puan sırası');
} catch (Throwable $e) {
    $failures++;
    echo 'FAIL beklenmeyen: ' . $e::class . ' ' . $e->getMessage() . "\n";
}

@unlink($sqlite);
if ($failures > 0) {
    echo "{$failures} hata\n";
    exit(1);
}
echo "hepsi geçti\n";
