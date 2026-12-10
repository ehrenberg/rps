<?php
// API-Aktionen: verbindet Eingabe → Validierung → Spiellogik → DB. Kein HTTP (siehe api.php).
declare(strict_types=1);

require_once __DIR__ . '/game.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/push.php';

const RPS_CODE_ATTEMPTS = 20;
const RPS_CLEANUP_PERCENT = 5;    // Wahrscheinlichkeit für Aufräumen bei Nicht-create-Requests

/**
 * Führt eine Aktion aus. Wirft RpsError bei fachlichen Fehlern.
 * @param callable(int):bool|null $chance Zufall „in x % der Fälle“ (für Tests ersetzbar)
 */
function rps_handle(PDO $pdo, array $in, int $now, ?callable $chance = null): array
{
    $chance ??= static fn(int $percent): bool => random_int(1, 100) <= $percent;
    $GLOBALS['rps_push_actor'] = null;
    $action = $in['action'] ?? null;
    if ($action === 'create') {
        return rps_action_create($pdo, $in, $now);
    }
    if ($chance(RPS_CLEANUP_PERCENT)) {
        rps_db_cleanup($pdo, $now);
    }
    return match ($action) {
        'info' => rps_action_info($pdo, $in, $now),
        'join' => rps_action_join($pdo, $in, $now),
        'state' => rps_action_state($pdo, $in, $now),
        'watch' => rps_action_watch($pdo, $in, $now),
        'commit' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_commit($r, $id, rps_valid_hash($in['hash'] ?? null), $now)),
        'reveal' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_reveal($r, $id, rps_valid_move_input($in['move'] ?? null), rps_valid_nonce($in['nonce'] ?? null))),
        'rematch' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_duel_rematch($r, $id)),
        'start' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_tournament_start($r, $id)),
        'react' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_react($r, $id, rps_valid_emoji($in['emoji'] ?? null), $now)),
        'chat' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_chat($r, $id, rps_clean_chat($in['text'] ?? null), $now)),
        'claim' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_claim($r, $id, $now)),
        'leave' => rps_action_simple($pdo, $in, $now, static fn(array $r, string $id): array =>
            rps_room_leave($r, $id)),
        'vapid' => ['key' => rps_push_vapid($pdo)['public']],
        'push' => rps_action_push($pdo, $in, $now),
        default => throw new RpsError('Unbekannte Aktion.', 400),
    };
}

function rps_valid_move_input(mixed $move): string
{
    if (!is_string($move) || $move === '') {
        throw new RpsError('Zug fehlt.', 400);
    }
    return $move;
}

function rps_action_create(PDO $pdo, array $in, int $now): array
{
    $type = rps_valid_type($in['type'] ?? null);
    $name = rps_clean_name($in['name'] ?? null);
    $variant = rps_valid_variant_input($in['variant'] ?? null);
    $bestOf = rps_valid_best_of($in['bestOf'] ?? null);

    [$token, $tokenHash] = rps_new_token();
    [$room, $me] = rps_room_add_player(rps_room_new($type, $variant, $bestOf), $name, $tokenHash, $now, false);
    // Aufräumen, Limit prüfen und Einfügen in einer Transaktion → Limit kann nicht überschritten werden.
    $code = rps_db_transaction($pdo, static function () use ($pdo, $room, $now): string {
        rps_db_cleanup($pdo, $now);
        rps_ensure_room_capacity($pdo, $now);
        return rps_insert_with_new_code($pdo, $room, $now, rps_room_expires($room, $now, $now));
    });
    return ['code' => $code, 'token' => $token, 'me' => $me];
}

/** Bei vollem Limit zuerst inaktive Lobbys verdrängen, sonst freundlich ablehnen. */
function rps_ensure_room_capacity(PDO $pdo, int $now): void
{
    $excess = rps_db_count_rooms($pdo) - RPS_MAX_ROOMS + 1;
    if ($excess > 0 && rps_db_evict_idle_lobbies($pdo, $now, $excess) < $excess) {
        throw new RpsError('Gerade sind sehr viele Räume offen. Bitte versuche es später noch einmal.', 503);
    }
}

function rps_insert_with_new_code(PDO $pdo, array $room, int $now, int $expires): string
{
    for ($i = 0; $i < RPS_CODE_ATTEMPTS; $i++) {
        $code = rps_new_code();
        if (rps_db_insert_room($pdo, $code, $room, $now, $expires)) {
            return $code;
        }
    }
    throw new RpsError('Es konnte kein Raum erstellt werden. Bitte versuche es noch einmal.', 503);
}

/** Nur lesend: öffentliche Rauminfo für die Einladungsseite. */
function rps_action_info(PDO $pdo, array $in, int $now): array
{
    $code = rps_valid_code($in['code'] ?? null);
    $loaded = rps_db_load_room($pdo, $code, $now) ?? throw rps_room_not_found();
    return rps_room_info($loaded['room'], $code);
}

function rps_action_join(PDO $pdo, array $in, int $now): array
{
    $code = rps_valid_code($in['code'] ?? null);
    $name = rps_clean_name($in['name'] ?? null);
    [$token, $tokenHash] = rps_new_token();
    return rps_with_room($pdo, $code, $now, static function (array $room) use ($name, $tokenHash, $now, $token): array {
        [$room, $id, $spectator] = rps_room_join(rps_room_tick($room, $now), $name, $tokenHash, $now);
        return [$room, ['token' => $token, 'me' => $id, 'spectator' => $spectator]];
    });
}

/** Authentifizierte, schreibende Aktion; Antwort {ok, version}. */
function rps_action_simple(PDO $pdo, array $in, int $now, callable $apply): array
{
    $code = rps_valid_code($in['code'] ?? null);
    $token = rps_valid_token($in['token'] ?? null);
    return rps_with_room($pdo, $code, $now, static function (array $room) use ($token, $now, $apply): array {
        $id = rps_room_require_player($room, $token);
        $GLOBALS['rps_push_actor'] = $id;
        $room = rps_room_tick(rps_room_touch($room, $id, $now), $now);
        return [rps_room_stamp_ready($apply($room, $id), $now), static fn(int $v): array => ['ok' => true, 'version' => $v]];
    });
}

/** `push`: Push-Adresse für diesen Platz speichern (sub) oder löschen (sub: null). Antwort {ok}. */
function rps_action_push(PDO $pdo, array $in, int $now): array
{
    $code = rps_valid_code($in['code'] ?? null);
    $token = rps_valid_token($in['token'] ?? null);
    $sub = ($in['sub'] ?? null) === null ? null : rps_valid_push_sub($in['sub']);
    return rps_db_transaction($pdo, static function () use ($pdo, $code, $token, $now, $sub): array {
        $loaded = rps_db_load_room($pdo, $code, $now) ?? throw rps_room_not_found();
        $id = rps_room_require_player($loaded['room'], $token);
        if ($sub === null) {
            rps_db_push_delete($pdo, $code, $id);
        } else {
            rps_db_push_save($pdo, $code, $id, $sub);
        }
        return ['ok' => true];
    });
}

/**
 * `state`: liest ohne Sperre; schreibt nur, wenn Fristen fällig sind oder `seen` veraltet ist.
 */
function rps_action_state(PDO $pdo, array $in, int $now): array
{
    $code = rps_valid_code($in['code'] ?? null);
    $token = rps_valid_token($in['token'] ?? null);
    $since = isset($in['since']) && is_int($in['since']) ? $in['since'] : null;

    [$room, $version, $id, , $expires] = rps_room_present($pdo, $code, $token, $now);
    return $since === $version
        ? rps_room_unchanged_view($room, $version, $now)
        : rps_room_view($room, $code, $version, $id, $now) + ['expires' => $expires];
}

/**
 * Anwesenheit eines Spielers (`state`, `watch`): liest ohne Sperre; schreibt nur in eigener kurzer
 * Transaktion, wenn Fristen fällig sind oder `seen` veraltet ist.
 * @return array{0:array,1:int,2:string,3:int,4:int} [room, version, id, updated, expires]
 */
function rps_room_present(PDO $pdo, string $code, string $token, int $now): array
{
    $loaded = rps_db_load_room($pdo, $code, $now) ?? throw rps_room_not_found();
    $id = rps_room_require_player($loaded['room'], $token);
    if (rps_state_update($loaded['room'], $id, $now) !== $loaded['room']) {
        rps_with_room($pdo, $code, $now, static fn(array $r): array => [rps_state_update($r, $id, $now), null]);
        $loaded = rps_db_load_room($pdo, $code, $now) ?? throw rps_room_not_found();
    }
    return [$loaded['room'], $loaded['version'], $id, $loaded['updated'], $loaded['expires']];
}

/**
 * `watch`: Kurzfassung mehrerer Räume für „Meine Spiele“. Jeder Raum für sich (eigene Transaktion);
 * ein ungültiger oder fehlender Eintrag betrifft nur sich selbst. Nur Strukturfehler → 400.
 */
function rps_action_watch(PDO $pdo, array $in, int $now): array
{
    $rooms = [];
    foreach (rps_valid_watch_list($in['rooms'] ?? null) as $entry) {
        $rooms[$entry['code']] = rps_watch_room($pdo, $entry, $now);
    }
    return ['now' => $now, 'rooms' => (object) $rooms];
}

/** @param array{code:string,token:mixed,since:?int} $entry */
function rps_watch_room(PDO $pdo, array $entry, int $now): array
{
    try {
        $code = rps_valid_code($entry['code']);
        $token = rps_valid_token($entry['token']);
        [$room, $version, $id, $updated, $expires] = rps_room_present($pdo, $code, $token, $now);
    } catch (RpsError $e) {
        return ['gone' => true, 'reason' => $e->status() === 404 ? 'notFound' : 'forbidden'];
    } catch (JsonException) {
        error_log('rps api: watch – Raumdaten nicht lesbar');
        return ['gone' => true, 'reason' => 'notFound'];
    }
    return rps_room_summary($room, $version, $id, $updated, $entry['since'], $expires);
}

/** Was `state` am Raum ändert: Fristen und ggf. seen. */
function rps_state_update(array $room, string $id, int $now): array
{
    if (isset($room['players'][$id]) && rps_room_seen_stale($room, $id, $now)) {
        $room = rps_room_touch($room, $id, $now);
    }
    return rps_room_tick($room, $now);
}

function rps_room_not_found(): RpsError
{
    return new RpsError('Diesen Raum gibt es nicht (mehr). Räume werden gelöscht, sobald sie beendet sind oder ein paar Tage ruhen.', 404);
}

/**
 * Lädt den Raum in einer BEGIN-IMMEDIATE-Transaktion, wendet $fn an und speichert bei Änderung.
 * version +1 nur bei inhaltlicher Änderung (reines seen-Update zählt nicht).
 * $fn(room) → [room, result]; result darf ein callable(int $newVersion) sein.
 */
function rps_with_room(PDO $pdo, string $code, int $now, callable $fn): mixed
{
    return rps_db_transaction($pdo, static function () use ($pdo, $code, $now, $fn): mixed {
        $loaded = rps_db_load_room($pdo, $code, $now) ?? throw rps_room_not_found();
        [$room, $result] = $fn($loaded['room']);
        $version = $loaded['version'];
        if (rps_room_essence($room) !== rps_room_essence($loaded['room'])) {
            $version++;
            try {
                rps_push_collect($pdo, $code, $loaded['room'], $room, $GLOBALS['rps_push_actor'] ?? null);
            } catch (Throwable) {
                error_log('rps push: Meldungen konnten nicht vorgemerkt werden'); // Spiel geht vor
            }
        }
        $GLOBALS['rps_push_actor'] = null;
        if ($room !== $loaded['room']) {
            // Nur inhaltliche Änderungen (echte Aktionen) verlängern die Lebensdauer, Anwesenheit nicht.
            $active = $version !== $loaded['version'] ? $now : $loaded['active'];
            rps_db_save_room($pdo, $code, $room, $version, $now, $active, rps_room_expires($room, $loaded['created'], $active));
        }
        return is_callable($result) ? $result($version) : $result;
    });
}
