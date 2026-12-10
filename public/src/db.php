<?php
// PDO/SQLite: Verbindung, Schema, Transaktionen, Raum laden/speichern, Aufräumen.
// Einziger Ort mit SQL – ausschließlich Prepared Statements.
declare(strict_types=1);

if (!defined('RPS_DATA_DIR')) {
    // Pfad zur SQLite-Datei; für Tests per Umgebungsvariable überschreibbar.
    $rpsEnvDir = getenv('RPS_DATA_DIR');
    define('RPS_DATA_DIR', is_string($rpsEnvDir) && $rpsEnvDir !== '' ? $rpsEnvDir : __DIR__ . '/../data');
    unset($rpsEnvDir);
}

const RPS_DB_FILE = 'rps.sqlite';
const RPS_DB_BUSY_MS = 3000;
const RPS_LEGACY_TTL = 86400;        // Ablauf für Räume aus der Zeit vor `expires` (alte 24-h-Regel)
const RPS_LOBBY_EVICT_AGE = 600;     // bei vollem Limit: Lobby-Räume ab diesem Alter verdrängen
const RPS_MAX_ROOMS = 5000;
const RPS_VACUUM_PAGES = 64;         // freie Seiten pro incremental_vacuum

function rps_db_open(string $dir = RPS_DATA_DIR): PDO
{
    $pdo = new PDO('sqlite:' . rtrim($dir, '/') . '/' . RPS_DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => intdiv(RPS_DB_BUSY_MS, 1000),
    ]);
    $pdo->exec('PRAGMA busy_timeout = ' . RPS_DB_BUSY_MS);
    $pdo->exec('PRAGMA secure_delete = ON');
    // Muss vor dem Anlegen der Tabellen gesetzt sein (wirkt nur bei neuer DB-Datei).
    $pdo->exec('PRAGMA auto_vacuum = INCREMENTAL');
    rps_db_journal_mode($pdo);
    rps_db_schema($pdo);
    return $pdo;
}

/** WAL, falls das Dateisystem es kann – sonst klassisches Rollback-Journal. */
function rps_db_journal_mode(PDO $pdo): void
{
    try {
        $mode = $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
        if (is_string($mode) && strtolower($mode) === 'wal') {
            $pdo->exec('PRAGMA synchronous = NORMAL');
            return;
        }
    } catch (PDOException) {
        // Fallback unten
    }
    $pdo->exec('PRAGMA journal_mode = DELETE');
}

function rps_db_schema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS rooms (
        code    TEXT PRIMARY KEY,
        data    TEXT NOT NULL,
        version INTEGER NOT NULL,
        created INTEGER NOT NULL,
        updated INTEGER NOT NULL,
        status  TEXT NOT NULL DEFAULT \'lobby\',
        active  INTEGER NOT NULL DEFAULT 0,
        expires INTEGER NOT NULL DEFAULT 0
    )');
    $columns = array_column($pdo->query('PRAGMA table_info(rooms)')->fetchAll(), 'name');
    if (!in_array('status', $columns, true)) {
        $pdo->exec('ALTER TABLE rooms ADD COLUMN status TEXT NOT NULL DEFAULT \'lobby\'');
    }
    if (!in_array('expires', $columns, true)) {
        // active = letzte echte Spielaktion, expires = Löschzeitpunkt (rps_room_expires).
        // Alte Räume behalten bis zur nächsten Aktion die alte 24-h-Regel.
        $pdo->exec('ALTER TABLE rooms ADD COLUMN active INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('ALTER TABLE rooms ADD COLUMN expires INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('UPDATE rooms SET active = updated, expires = MIN(created, updated) + ' . RPS_LEGACY_TTL);
    }
    $pdo->exec('DROP INDEX IF EXISTS rooms_updated');
    $pdo->exec('DROP INDEX IF EXISTS rooms_created');
    $pdo->exec('CREATE INDEX IF NOT EXISTS rooms_expires ON rooms(expires)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS rooms_status_updated ON rooms(status, updated)');
    // Web-Push: Adresse je Spielerplatz, verschwindet mit dem Raum (rps_db_cleanup, Verdrängung)
    $pdo->exec('CREATE TABLE IF NOT EXISTS push_subs (
        code     TEXT NOT NULL,
        player   TEXT NOT NULL,
        endpoint TEXT NOT NULL,
        p256dh   TEXT NOT NULL,
        auth     TEXT NOT NULL,
        PRIMARY KEY (code, player)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
}

function rps_db_meta_get(PDO $pdo, string $key): ?string
{
    $st = $pdo->prepare('SELECT value FROM meta WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string) $v;
}

/** Legt einen Wert an, falls es ihn noch nicht gibt (der erste gewinnt). */
function rps_db_meta_add(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare('INSERT OR IGNORE INTO meta (key, value) VALUES (?, ?)')->execute([$key, $value]);
}

/** @return list<array{player:string,endpoint:string,p256dh:string,auth:string}> */
function rps_db_push_subs(PDO $pdo, string $code): array
{
    $st = $pdo->prepare('SELECT player, endpoint, p256dh, auth FROM push_subs WHERE code = ?');
    $st->execute([$code]);
    return $st->fetchAll();
}

/** @param array{endpoint:string,p256dh:string,auth:string} $sub */
function rps_db_push_save(PDO $pdo, string $code, string $player, array $sub): void
{
    $pdo->prepare('INSERT OR REPLACE INTO push_subs (code, player, endpoint, p256dh, auth) VALUES (?, ?, ?, ?, ?)')
        ->execute([$code, $player, $sub['endpoint'], $sub['p256dh'], $sub['auth']]);
}

function rps_db_push_delete(PDO $pdo, string $code, string $player): void
{
    $pdo->prepare('DELETE FROM push_subs WHERE code = ? AND player = ?')->execute([$code, $player]);
}

/** Push-Adressen gelöschter Räume entfernen. */
function rps_db_push_orphans(PDO $pdo): void
{
    $pdo->exec('DELETE FROM push_subs WHERE code NOT IN (SELECT code FROM rooms)');
}

/**
 * Führt $fn in BEGIN IMMEDIATE aus (Schreibsperre ab Beginn), COMMIT oder ROLLBACK.
 * @template T
 * @param callable():T $fn
 * @return T
 */
function rps_db_transaction(PDO $pdo, callable $fn): mixed
{
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn();
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/**
 * Lädt einen Raum; abgelaufene Räume (`expires` überschritten) gelten als nicht vorhanden.
 * `updated` = Zeit der letzten Speicherung (auch reine seen-Updates), `active` = letzte echte Aktion.
 * @return array{room:array,version:int,created:int,updated:int,active:int,expires:int}|null
 */
function rps_db_load_room(PDO $pdo, string $code, int $now): ?array
{
    $st = $pdo->prepare('SELECT data, version, created, updated, active, expires FROM rooms WHERE code = ? AND expires >= ?');
    $st->execute([$code, $now]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }
    return [
        'room' => json_decode($row['data'], true, 64, JSON_THROW_ON_ERROR),
        'version' => (int) $row['version'],
        'created' => (int) $row['created'],
        'updated' => (int) $row['updated'],
        'active' => (int) $row['active'],
        'expires' => (int) $row['expires'],
    ];
}

/** Legt einen Raum an. false, wenn der Code schon vergeben ist. */
function rps_db_insert_room(PDO $pdo, string $code, array $room, int $now, int $expires): bool
{
    $st = $pdo->prepare('INSERT OR IGNORE INTO rooms (code, data, version, created, updated, status, active, expires)
        VALUES (?, ?, 1, ?, ?, ?, ?, ?)');
    $st->execute([$code, rps_db_encode($room), $now, $now, $room['status'], $now, $expires]);
    return $st->rowCount() === 1;
}

/** @param int $active Zeit der letzten echten Aktion, $expires Löschzeitpunkt */
function rps_db_save_room(PDO $pdo, string $code, array $room, int $version, int $now, int $active, int $expires): void
{
    $st = $pdo->prepare('UPDATE rooms SET data = ?, version = ?, updated = ?, status = ?, active = ?, expires = ? WHERE code = ?');
    $st->execute([rps_db_encode($room), $version, $now, $room['status'], $active, $expires, $code]);
}

function rps_db_encode(array $room): string
{
    return json_encode($room, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function rps_db_count_rooms(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM rooms')->fetchColumn();
}

/**
 * Löscht abgelaufene Räume (`expires` überschritten, siehe rps_room_expires).
 * Gibt danach freie Seiten schrittweise zurück.
 * @return int Anzahl gelöschter Räume
 */
function rps_db_cleanup(PDO $pdo, int $now): int
{
    $st = $pdo->prepare('DELETE FROM rooms WHERE expires < ?');
    $st->execute([$now]);
    $deleted = $st->rowCount();
    if ($deleted > 0) {
        rps_db_push_orphans($pdo);
        rps_db_incremental_vacuum($pdo);
    }
    return $deleted;
}

/** Verdrängt die ältesten inaktiven Lobby-Räume (≥ 10 min unverändert). @return int Anzahl */
function rps_db_evict_idle_lobbies(PDO $pdo, int $now, int $count): int
{
    $st = $pdo->prepare("DELETE FROM rooms WHERE code IN (
        SELECT code FROM rooms WHERE status = 'lobby' AND updated < ? ORDER BY updated LIMIT ?
    )");
    $st->execute([$now - RPS_LOBBY_EVICT_AGE, $count]);
    $evicted = $st->rowCount();
    if ($evicted > 0) {
        rps_db_push_orphans($pdo);
    }
    return $evicted;
}

function rps_db_incremental_vacuum(PDO $pdo): void
{
    $pdo->query('PRAGMA incremental_vacuum(' . RPS_VACUUM_PAGES . ')')->fetchAll();
}
