<?php

declare(strict_types=1);

final class Game
{
    public const CATEGORIES = ['name', 'city', 'country', 'animal', 'plant', 'object'];

    /** Turkish alphabet without Ğ. Q, W and X are not in the pool. */
    public const LETTERS = [
        'A', 'B', 'C', 'Ç', 'D', 'E', 'F', 'G', 'H', 'I', 'İ', 'J', 'K', 'L', 'M',
        'N', 'O', 'Ö', 'P', 'R', 'S', 'Ş', 'T', 'U', 'Ü', 'V', 'Y', 'Z',
    ];

    private const UNIQUE_POINTS = 10;
    private const SHARED_POINTS = 5;

    public function __construct(private readonly PDO $pdo, private readonly array $config)
    {
    }

    public function stateForToken(?string $token): array
    {
        if ($token === null || $token === '') {
            return ['player' => null];
        }
        $player = $this->one('SELECT * FROM players WHERE token = ?', [$token]);
        if ($player === null) {
            return ['player' => null];
        }
        $this->closeRoundIfDue((int) $player['room_id']);
        return $this->buildState((int) $player['id']);
    }

    public function createRoom(string $displayName): array
    {
        $displayName = $this->cleanName($displayName);
        [$token, $playerId] = $this->tx(function () use ($displayName): array {
            $now = time();
            $token = bin2hex(random_bytes(16));
            $this->pdo->prepare(
                'INSERT INTO rooms (code, status, round_number, used_letters, created_at) VALUES (?, ?, 0, ?, ?)'
            )->execute([$this->uniqueCode(), 'lobby', '', $now]);
            $roomId = (int) $this->pdo->lastInsertId();
            $this->insertPlayer($roomId, $displayName, $token, true, $now);
            return [$token, (int) $this->pdo->lastInsertId()];
        });
        $this->remember($token);
        return $this->buildState($playerId);
    }

    public function joinRoom(string $code, string $displayName): array
    {
        $displayName = $this->cleanName($displayName);
        $code = $this->cleanCode($code);
        [$token, $playerId] = $this->tx(function () use ($code, $displayName): array {
            $room = $this->one('SELECT * FROM rooms WHERE code = ?', [$code]);
            if ($room === null) {
                throw new GameException('Bu kodla oda yok.', 404);
            }
            if ($room['status'] !== 'lobby') {
                throw new GameException('Oyun başlamış. Yeni bir oda kur.', 409);
            }
            $active = $this->activeCount((int) $room['id']);
            if ($active >= (int) $this->config['max_players']) {
                throw new GameException('Oda dolu.', 409);
            }
            $token = bin2hex(random_bytes(16));
            $this->insertPlayer((int) $room['id'], $displayName, $token, false, time());
            return [$token, (int) $this->pdo->lastInsertId()];
        });
        $this->remember($token);
        return $this->buildState($playerId);
    }

    public function start(string $token): array
    {
        $player = $this->requirePlayer($token);
        $playerId = $this->tx(function () use ($player): int {
            $room = $this->roomForUpdate((int) $player['room_id']);
            $this->assertHost($player);
            if ($room['status'] !== 'lobby') {
                throw new GameException('Oyun zaten başlamış.', 409);
            }
            if ($this->activeCount((int) $room['id']) < (int) $this->config['min_players']) {
                throw new GameException('Başlamak için en az iki oyuncu gerekir.', 409);
            }
            $this->openRound($room, 1, '');
            return (int) $player['id'];
        });
        return $this->buildState($playerId);
    }

    public function markRoundReady(string $token): array
    {
        $player = $this->requirePlayer($token);
        if (!(int) $player['is_active']) {
            throw new GameException('Ayrılmış oyuncu turu bitiremez.', 403);
        }
        $roomId = (int) $player['room_id'];
        $room = $this->room($roomId);
        if ($room['status'] !== 'playing') {
            throw new GameException('Tur oynanırken bitti işaretlenir.', 409);
        }
        if ((int) $room['round_ends_at'] <= time()) {
            throw new GameException('Süre doldu.', 409);
        }
        $roundNumber = (int) $room['round_number'];
        $now = time();
        $readySql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT IGNORE INTO round_ready (room_id, round_number, player_id, finished_at) VALUES (?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO round_ready (room_id, round_number, player_id, finished_at) VALUES (?, ?, ?, ?)';
        $this->pdo->prepare($readySql)->execute([$roomId, $roundNumber, (int) $player['id'], $now]);
        if ($this->readyCount($roomId, $roundNumber) >= $this->activeCount($roomId)) {
            $this->closeRoundEarly($roomId, null);
        }
        return $this->buildState((int) $player['id']);
    }

    public function saveAnswer(string $token, string $category, string $value): array
    {
        $player = $this->requirePlayer($token);
        $this->closeRoundIfDue((int) $player['room_id']);
        $room = $this->room((int) $player['room_id']);
        if (!(int) $player['is_active']) {
            throw new GameException('Ayrılmış oyuncu cevap yazamaz.', 403);
        }
        if ($room['status'] !== 'playing' || (int) $room['round_ends_at'] <= time()) {
            throw new GameException('Süre doldu.', 409);
        }
        if ($this->isRoundReady((int) $room['id'], (int) $room['round_number'], (int) $player['id'])) {
            throw new GameException('Bitti işaretledikten sonra cevap değiştirilemez.', 409);
        }
        $this->assertCategory($category);
        $value = $this->cleanAnswer($value);
        $now = time();
        $existing = $this->one(
            'SELECT id FROM answers WHERE player_id = ? AND round_number = ? AND category = ?',
            [(int) $player['id'], (int) $room['round_number'], $category]
        );
        if ($existing === null) {
            $this->pdo->prepare(
                'INSERT INTO answers (room_id, player_id, round_number, category, value, is_invalid, updated_at)
                 VALUES (?, ?, ?, ?, ?, 0, ?)'
            )->execute([
                (int) $room['id'],
                (int) $player['id'],
                (int) $room['round_number'],
                $category,
                $value,
                $now,
            ]);
        } else {
            $this->pdo->prepare(
                'UPDATE answers SET value = ?, is_invalid = 0, updated_at = ? WHERE id = ?'
            )->execute([$value, $now, (int) $existing['id']]);
        }
        return $this->buildState((int) $player['id']);
    }

    public function setInvalid(string $token, int $targetPlayerId, string $category, bool $invalid): array
    {
        $player = $this->requirePlayer($token);
        $this->closeRoundIfDue((int) $player['room_id']);
        $room = $this->room((int) $player['room_id']);
        $this->assertHost($player);
        if ($room['status'] !== 'scoring') {
            throw new GameException('İtiraz tur sonunda yapılır.', 409);
        }
        $this->assertCategory($category);
        $target = $this->one(
            'SELECT id FROM players WHERE id = ? AND room_id = ?',
            [$targetPlayerId, (int) $room['id']]
        );
        if ($target === null) {
            throw new GameException('Oyuncu bu odada değil.', 404);
        }
        $answer = $this->one(
            'SELECT id, value FROM answers WHERE player_id = ? AND round_number = ? AND category = ?',
            [$targetPlayerId, (int) $room['round_number'], $category]
        );
        if ($answer === null || trim((string) $answer['value']) === '') {
            throw new GameException('Boş cevap itiraz edilmez.', 409);
        }
        $this->pdo->prepare('UPDATE answers SET is_invalid = ? WHERE id = ?')
            ->execute([$invalid ? 1 : 0, (int) $answer['id']]);
        return $this->buildState((int) $player['id']);
    }

    public function nextRound(string $token): array
    {
        $player = $this->requirePlayer($token);
        $playerId = $this->tx(function () use ($player): int {
            $room = $this->roomForUpdate((int) $player['room_id']);
            $this->assertHost($player);
            if ($room['status'] !== 'scoring') {
                throw new GameException('Sonraki tur, puanlar açılınca başlar.', 409);
            }
            $next = (int) $room['round_number'] + 1;
            if ($next > (int) $this->config['max_rounds']) {
                throw new GameException('En fazla ' . (int) $this->config['max_rounds'] . ' tur oynanır.', 409);
            }
            $this->openRound($room, $next, (string) $room['used_letters']);
            return (int) $player['id'];
        });
        return $this->buildState($playerId);
    }

    public function finish(string $token): array
    {
        $player = $this->requirePlayer($token);
        $this->closeRoundIfDue((int) $player['room_id']);
        $room = $this->room((int) $player['room_id']);
        $this->assertHost($player);
        if ($room['status'] !== 'scoring') {
            throw new GameException('Oyun, tur puanı açılınca biter.', 409);
        }
        $this->pdo->prepare('UPDATE rooms SET status = ? WHERE id = ?')->execute(['finished', (int) $room['id']]);
        return $this->buildState((int) $player['id']);
    }

    public function leave(string $token): array
    {
        $player = $this->requirePlayer($token);
        $this->tx(function () use ($player): void {
            $room = $this->roomForUpdate((int) $player['room_id']);
            if ($room['status'] === 'lobby') {
                $this->pdo->prepare('DELETE FROM players WHERE id = ?')->execute([(int) $player['id']]);
                $this->promoteHost((int) $room['id']);
                $left = (int) $this->one('SELECT COUNT(*) AS total FROM players WHERE room_id = ?', [(int) $room['id']])['total'];
                if ($left === 0) {
                    $this->pdo->prepare('DELETE FROM rooms WHERE id = ?')->execute([(int) $room['id']]);
                }
                return;
            }
            $this->pdo->prepare('UPDATE players SET is_active = 0, is_host = 0 WHERE id = ?')
                ->execute([(int) $player['id']]);
            if ((int) $player['is_host']) {
                $this->promoteHost((int) $room['id']);
            }
        });
        $this->forget();
        return ['player' => null];
    }

    private function buildState(int $playerId): array
    {
        $player = $this->one('SELECT * FROM players WHERE id = ?', [$playerId]);
        if ($player === null) {
            return ['player' => null];
        }
        $room = $this->room((int) $player['room_id']);
        $roundNumber = (int) $room['round_number'];
        $players = $this->all(
            'SELECT id, display_name, is_host, is_active FROM players WHERE room_id = ? ORDER BY id',
            [(int) $room['id']]
        );
        $secondsLeft = 0;
        if ($room['status'] === 'playing' && $room['round_ends_at'] !== null) {
            $secondsLeft = max(0, (int) $room['round_ends_at'] - time());
        }
        $myAnswers = array_fill_keys(self::CATEGORIES, '');
        if ($roundNumber > 0) {
            $rows = $this->all(
                'SELECT category, value FROM answers WHERE player_id = ? AND round_number = ?',
                [$playerId, $roundNumber]
            );
            foreach ($rows as $row) {
                $myAnswers[$row['category']] = $row['value'];
            }
        }
        $stoppedBy = null;
        if ($room['stopped_by_player_id'] !== null) {
            $stopper = $this->one(
                'SELECT display_name FROM players WHERE id = ?',
                [(int) $room['stopped_by_player_id']]
            );
            $stoppedBy = $stopper['display_name'] ?? null;
        }
        $readyIds = $roundNumber > 0
            ? $this->readyPlayerIds((int) $room['id'], $roundNumber)
            : [];
        $state = [
            'player' => [
                'id' => (int) $player['id'],
                'displayName' => $player['display_name'],
                'isHost' => (bool) (int) $player['is_host'],
            ],
            'room' => [
                'code' => $room['code'],
                'status' => $room['status'],
                'roundNumber' => $roundNumber,
                'letter' => $room['letter'],
                'secondsLeft' => $secondsLeft,
                'roundSeconds' => (int) $this->config['round_seconds'],
                'maxRounds' => (int) $this->config['max_rounds'],
                'stoppedBy' => $stoppedBy,
                'roundCloseReason' => $this->roundCloseReason($room, $roundNumber),
                'readyCount' => count($readyIds),
            ],
            'players' => array_map(static function (array $row) use ($readyIds): array {
                return [
                    'id' => (int) $row['id'],
                    'displayName' => $row['display_name'],
                    'isHost' => (bool) (int) $row['is_host'],
                    'isActive' => (bool) (int) $row['is_active'],
                    'isReady' => in_array((int) $row['id'], $readyIds, true),
                ];
            }, $players),
            'myAnswers' => $myAnswers,
            'myReady' => in_array($playerId, $readyIds, true),
            'sheet' => null,
        ];
        if (in_array($room['status'], ['scoring', 'finished'], true) && $roundNumber > 0) {
            $state['sheet'] = $this->sheet((int) $room['id'], $roundNumber, $players, $room['status'] === 'finished');
        }
        return $state;
    }

    private function sheet(int $roomId, int $roundNumber, array $players, bool $finished): array
    {
        $totals = [];
        $current = [];
        for ($round = 1; $round <= $roundNumber; $round++) {
            $scored = $this->pointsForRound($roomId, $round);
            foreach ($players as $player) {
                $pid = (int) $player['id'];
                $roundPoints = 0;
                if (isset($scored[$pid])) {
                    foreach ($scored[$pid] as $cell) {
                        $roundPoints += $cell['points'];
                    }
                }
                $totals[$pid] = ($totals[$pid] ?? 0) + $roundPoints;
                if ($round === $roundNumber) {
                    $cells = $this->emptyCells();
                    foreach ($scored[$pid] ?? [] as $category => $cell) {
                        $cells[$category] = $cell;
                    }
                    $current[$pid] = $cells;
                }
            }
        }
        $rows = [];
        foreach ($players as $player) {
            $pid = (int) $player['id'];
            $name = $player['display_name'];
            if (!(int) $player['is_active']) {
                $name .= ' (ayrıldı)';
            }
            $rows[] = [
                'playerId' => $pid,
                'displayName' => $name,
                'isHost' => (bool) (int) $player['is_host'],
                'cells' => $current[$pid] ?? $this->emptyCells(),
                'roundPoints' => array_sum(array_column($current[$pid] ?? [], 'points')),
                'totalPoints' => $totals[$pid] ?? 0,
            ];
        }
        if ($finished) {
            usort($rows, static fn (array $a, array $b): int => $b['totalPoints'] <=> $a['totalPoints'] ?: $a['playerId'] <=> $b['playerId']);
        }
        return ['rows' => $rows];
    }

    private function pointsForRound(int $roomId, int $roundNumber): array
    {
        $round = $this->one(
            'SELECT letter FROM rounds WHERE room_id = ? AND round_number = ?',
            [$roomId, $roundNumber]
        );
        $letter = $round['letter'] ?? '';
        $answers = $this->all(
            'SELECT player_id, category, value, is_invalid FROM answers WHERE room_id = ? AND round_number = ?',
            [$roomId, $roundNumber]
        );
        $byCategory = [];
        foreach (self::CATEGORIES as $category) {
            $byCategory[$category] = [];
        }
        foreach ($answers as $answer) {
            $byCategory[$answer['category']][] = $answer;
        }
        $scored = [];
        foreach (self::CATEGORIES as $category) {
            $groups = [];
            $prepared = [];
            foreach ($byCategory[$category] as $answer) {
                $value = (string) $answer['value'];
                $acceptable = !(int) $answer['is_invalid'] && $this->startsWithLetter($value, $letter);
                $key = $this->normalize($value);
                $prepared[(int) $answer['player_id']] = [
                    'value' => $value,
                    'acceptable' => $acceptable,
                    'invalid' => (bool) (int) $answer['is_invalid'],
                    'key' => $key,
                ];
                if ($acceptable && $key !== '') {
                    $groups[$key] = ($groups[$key] ?? 0) + 1;
                }
            }
            foreach ($prepared as $playerId => $cell) {
                $points = 0;
                if ($cell['acceptable']) {
                    $points = ($groups[$cell['key']] ?? 0) > 1 ? self::SHARED_POINTS : self::UNIQUE_POINTS;
                }
                $scored[$playerId][$category] = [
                    'value' => $cell['value'],
                    'points' => $points,
                    'acceptable' => $cell['acceptable'],
                    'invalid' => $cell['invalid'],
                ];
            }
        }
        return $scored;
    }

    private function emptyCells(): array
    {
        $cells = [];
        foreach (self::CATEGORIES as $category) {
            $cells[$category] = [
                'value' => '',
                'points' => 0,
                'acceptable' => false,
                'invalid' => false,
            ];
        }
        return $cells;
    }

    private function openRound(array $room, int $roundNumber, string $usedLetters): void
    {
        $letter = $this->drawLetter($usedLetters);
        $used = trim($usedLetters . ',' . $letter, ',');
        $ends = time() + (int) $this->config['round_seconds'];
        $this->pdo->prepare(
            'UPDATE rooms
             SET status = ?, round_number = ?, letter = ?, round_ends_at = ?, stopped_by_player_id = NULL, used_letters = ?
             WHERE id = ?'
        )->execute(['playing', $roundNumber, $letter, $ends, $used, (int) $room['id']]);
        $this->pdo->prepare(
            'INSERT INTO rounds (room_id, round_number, letter, ends_at, stopped_by_player_id) VALUES (?, ?, ?, ?, NULL)'
        )->execute([(int) $room['id'], $roundNumber, $letter, $ends]);
    }

    private function drawLetter(string $usedLetters): string
    {
        $used = array_filter(explode(',', $usedLetters));
        $pool = array_values(array_diff(self::LETTERS, $used));
        if ($pool === []) {
            $pool = self::LETTERS;
        }
        return $pool[random_int(0, count($pool) - 1)];
    }

    private function closeRoundIfDue(int $roomId): void
    {
        $this->pdo->prepare(
            'UPDATE rooms
             SET status = ?
             WHERE id = ? AND status = ? AND round_ends_at IS NOT NULL AND round_ends_at <= ?'
        )->execute(['scoring', $roomId, 'playing', time()]);
    }

    private function closeRoundEarly(int $roomId, ?int $stoppedByPlayerId): void
    {
        $now = time();
        $updated = $this->pdo->prepare(
            'UPDATE rooms
             SET status = ?, round_ends_at = ?, stopped_by_player_id = ?
             WHERE id = ? AND status = ?'
        );
        $updated->execute(['scoring', $now, $stoppedByPlayerId, $roomId, 'playing']);
        if ($updated->rowCount() > 0) {
            $room = $this->room($roomId);
            $this->pdo->prepare(
                'UPDATE rounds SET ends_at = ?, stopped_by_player_id = ? WHERE room_id = ? AND round_number = ?'
            )->execute([$now, $stoppedByPlayerId, $roomId, (int) $room['round_number']]);
        }
    }

    private function isRoundReady(int $roomId, int $roundNumber, int $playerId): bool
    {
        return $this->one(
            'SELECT 1 FROM round_ready WHERE room_id = ? AND round_number = ? AND player_id = ?',
            [$roomId, $roundNumber, $playerId]
        ) !== null;
    }

    private function readyCount(int $roomId, int $roundNumber): int
    {
        return (int) $this->one(
            'SELECT COUNT(*) AS total FROM round_ready WHERE room_id = ? AND round_number = ?',
            [$roomId, $roundNumber]
        )['total'];
    }

    /** @return list<int> */
    private function readyPlayerIds(int $roomId, int $roundNumber): array
    {
        $rows = $this->all(
            'SELECT player_id FROM round_ready WHERE room_id = ? AND round_number = ?',
            [$roomId, $roundNumber]
        );
        return array_map(static fn (array $row): int => (int) $row['player_id'], $rows);
    }

    private function roundCloseReason(array $room, int $roundNumber): ?string
    {
        if (!in_array($room['status'], ['scoring', 'finished'], true) || $roundNumber < 1) {
            return null;
        }
        if ($room['stopped_by_player_id'] !== null) {
            return 'stopped';
        }
        $roomId = (int) $room['id'];
        if ($this->readyCount($roomId, $roundNumber) >= $this->activeCount($roomId)) {
            return 'all_ready';
        }
        return 'time';
    }

    private function promoteHost(int $roomId): void
    {
        $stillHost = $this->one(
            'SELECT id FROM players WHERE room_id = ? AND is_host = 1 AND is_active = 1',
            [$roomId]
        );
        if ($stillHost !== null) {
            return;
        }
        $next = $this->one(
            'SELECT id FROM players WHERE room_id = ? AND is_active = 1 ORDER BY id LIMIT 1',
            [$roomId]
        );
        if ($next !== null) {
            $this->pdo->prepare('UPDATE players SET is_host = 1 WHERE id = ?')->execute([(int) $next['id']]);
        }
    }

    private function insertPlayer(int $roomId, string $displayName, string $token, bool $isHost, int $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO players (room_id, display_name, token, is_host, is_active, joined_at) VALUES (?, ?, ?, ?, 1, ?)'
        )->execute([$roomId, $displayName, $token, $isHost ? 1 : 0, $now]);
    }

    private function activeCount(int $roomId): int
    {
        return (int) $this->one(
            'SELECT COUNT(*) AS total FROM players WHERE room_id = ? AND is_active = 1',
            [$roomId]
        )['total'];
    }

    private function assertHost(array $player): void
    {
        if (!(int) $player['is_host'] || !(int) $player['is_active']) {
            throw new GameException('Bunu yalnızca kurucu yapabilir.', 403);
        }
    }

    private function assertCategory(string $category): void
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new GameException('Kategori yok.', 422);
        }
    }

    private function requirePlayer(string $token): array
    {
        $player = $this->one('SELECT * FROM players WHERE token = ?', [$token]);
        if ($player === null) {
            throw new GameException('Önce odaya gir.', 401);
        }
        return $player;
    }

    private function room(int $roomId): array
    {
        $room = $this->one('SELECT * FROM rooms WHERE id = ?', [$roomId]);
        if ($room === null) {
            throw new GameException('Oda yok.', 404);
        }
        return $room;
    }

    private function roomForUpdate(int $roomId): array
    {
        $room = $this->one('SELECT * FROM rooms WHERE id = ?', [$roomId]);
        if ($room === null) {
            throw new GameException('Oda yok.', 404);
        }
        return $room;
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $length = mb_strlen($name);
        if ($length < 2 || $length > 24) {
            throw new GameException('Ad 2 ile 24 karakter arasında olmalı.', 422);
        }
        if (preg_match('/^[\p{L}\p{N} ]+$/u', $name) !== 1) {
            throw new GameException('Ad harf ve rakam içerebilir.', 422);
        }
        return $name;
    }

    private function cleanCode(string $code): string
    {
        $code = trim($code);
        if (preg_match('/^\d{4}$/', $code) !== 1) {
            throw new GameException('Oda kodu 4 rakam olmalı.', 422);
        }
        return $code;
    }

    private function cleanAnswer(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (mb_strlen($value) > 40) {
            throw new GameException('Cevap en fazla 40 karakter olabilir.', 422);
        }
        return $value;
    }

    private function uniqueCode(): string
    {
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $code = '';
            for ($i = 0; $i < 4; $i++) {
                $code .= (string) random_int(0, 9);
            }
            if ($this->one('SELECT id FROM rooms WHERE code = ?', [$code]) === null) {
                return $code;
            }
        }
        throw new GameException('Oda kodu üretilemedi.', 500);
    }

    private function startsWithLetter(string $value, string $letter): bool
    {
        $value = trim($value);
        if ($value === '' || $letter === '') {
            return false;
        }
        $first = mb_substr($value, 0, 1, 'UTF-8');
        return $this->letterKey($first) === $this->letterKey($letter);
    }

    private function letterKey(string $character): string
    {
        $lower = $this->trLower(mb_substr($character, 0, 1, 'UTF-8'));
        if ($lower === 'i') {
            return 'İ';
        }
        if ($lower === 'ı') {
            return 'I';
        }
        return mb_strtoupper($lower, 'UTF-8');
    }

    private function normalize(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return $this->trLower($value);
    }

    private function trLower(string $value): string
    {
        $value = strtr($value, [
            'I' => 'ı',
            'İ' => 'i',
            'Ş' => 'ş',
            'Ğ' => 'ğ',
            'Ü' => 'ü',
            'Ö' => 'ö',
            'Ç' => 'ç',
        ]);
        return mb_strtolower($value, 'UTF-8');
    }

    private function remember(string $token): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        setcookie('player_token', $token, [
            'expires' => time() + 60 * 60 * 24 * 7,
            'path' => $this->cookiePath(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function forget(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        setcookie('player_token', '', [
            'expires' => time() - 3600,
            'path' => $this->cookiePath(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function cookiePath(): string
    {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        if (!str_ends_with($script, 'index.php')) {
            return '/';
        }
        $dir = dirname($script);
        if ($dir === '/' || $dir === '.' || $dir === '') {
            return '/';
        }
        return rtrim($dir, '/') . '/';
    }

    /** @param callable(): mixed $fn */
    private function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function one(string $sql, array $params): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    private function all(string $sql, array $params): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }
}
