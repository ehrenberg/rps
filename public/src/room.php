<?php
// Raum-Grundlagen: Anlegen, Spieler, Authentifizierung, Online-Status, Reaktionen, Match-Verwaltung.
// Reine Funktionen auf Arrays („now“ als Parameter) – ohne HTTP und DB testbar.
declare(strict_types=1);

require_once __DIR__ . '/match.php';

const RPS_ONLINE_SECONDS = 15;      // seen jünger → online
const RPS_SEEN_WRITE_SECONDS = 5;   // seen nur schreiben, wenn älter
const RPS_CLAIM_SECONDS = 45;       // Gegner so lange weg → Sieg beanspruchbar
const RPS_TOURNAMENT_CLAIM_SECONDS = 86400;  // Turnier: zusätzlich erst so lange nach Matchbeginn (readyAt)
const RPS_ROOM_MAX_AGE = 14 * 86400;         // Lebensdauer ab Erstellung, hart
const RPS_IDLE_DUEL = 3 * 86400;             // Duell ohne echte Aktion so lange behalten
const RPS_IDLE_TOURNAMENT = 7 * 86400;       // Turnier ohne echte Aktion so lange behalten
const RPS_FINISHED_KEEP = 86400;             // beendete Räume nach der letzten Aktion noch so lange behalten
const RPS_REACT_INTERVAL = 1;       // Sekunden zwischen zwei Reaktionen eines Spielers
const RPS_REACTIONS_KEEP = 30;
const RPS_CHAT_INTERVAL = 2;        // Sekunden zwischen zwei Chat-Nachrichten eines Spielers
const RPS_CHAT_KEEP = 50;           // letzte n Nachrichten (Turnier-Lobby)
const RPS_ROOM_MAX_PLAYERS = 32;    // Teilnehmer + Zuschauer (Turnier)
const RPS_PLAYER_ID_CHARS = 5;

function rps_room_new(string $type, string $variant, int $bestOf): array
{
    return [
        'type' => $type,
        'variant' => $variant,
        'bestOf' => $bestOf,
        'host' => null,
        'players' => [],
        'order' => [],
        'matches' => [],
        'current' => null,
        'series' => [],
        'rematch' => [],
        'bracket' => [],
        'status' => 'lobby',
        'champion' => null,
        'reactions' => [],
        'chat' => [],
        'nextMatch' => 1,
        'nextReaction' => 1,
        'nextChat' => 1,
    ];
}

function rps_player_new(string $name, string $tokenHash, int $now, bool $spectator): array
{
    return [
        'name' => $name,
        'tokenHash' => $tokenHash,
        'joined' => $now,
        'seen' => $now,
        'spectator' => $spectator,
        'left' => false,
        'lastReact' => null,
        'lastChat' => null,
    ];
}

function rps_room_new_player_id(array $room): string
{
    do {
        $id = 'p_' . rps_random_chars(RPS_PLAYER_ID_CHARS);
    } while (isset($room['players'][$id]));
    return $id;
}

/** @return array{0:array,1:string} [room, id] */
function rps_room_add_player(array $room, string $name, string $tokenHash, int $now, bool $spectator): array
{
    $taken = array_column($room['players'], 'name');
    $id = rps_room_new_player_id($room);
    $room['players'][$id] = rps_player_new(rps_unique_name($name, $taken), $tokenHash, $now, $spectator);
    $room['order'][] = $id;
    if ($room['host'] === null) {
        $room['host'] = $id;
    }
    return [$room, $id];
}

function rps_room_remove_player(array $room, string $id): array
{
    unset($room['players'][$id]);
    $room['order'] = array_values(array_filter($room['order'], static fn(string $p): bool => $p !== $id));
    return $room;
}

/** Spieler-ID zum Token oder null. */
function rps_room_find_player(array $room, string $token): ?string
{
    $hash = hash('sha256', $token);
    foreach ($room['players'] as $id => $p) {
        if (hash_equals($p['tokenHash'], $hash)) {
            return (string) $id;
        }
    }
    return null;
}

function rps_room_require_player(array $room, string $token): string
{
    $id = rps_room_find_player($room, $token);
    if ($id === null) {
        throw new RpsError('Du bist nicht in diesem Raum. Tritt über den Link neu bei.', 403);
    }
    return $id;
}

function rps_room_require_active(array $room, string $id): void
{
    if ($room['players'][$id]['left']) {
        throw new RpsError('Du hast den Raum verlassen.', 409);
    }
}

/** IDs der Spieler, die nicht gegangen sind (in Beitrittsreihenfolge). */
function rps_room_active_ids(array $room): array
{
    return array_values(array_filter($room['order'], static fn(string $id): bool => !$room['players'][$id]['left']));
}

function rps_room_touch(array $room, string $id, int $now): array
{
    $room['players'][$id]['seen'] = $now;
    return $room;
}

function rps_room_seen_stale(array $room, string $id, int $now): bool
{
    return $now - $room['players'][$id]['seen'] > RPS_SEEN_WRITE_SECONDS;
}

function rps_player_online(array $player, int $now): bool
{
    return !$player['left'] && $now - $player['seen'] < RPS_ONLINE_SECONDS;
}

/** @return array<string,bool> */
function rps_room_online(array $room, int $now): array
{
    $online = [];
    foreach ($room['order'] as $id) {
        $online[$id] = rps_player_online($room['players'][$id], $now);
    }
    return $online;
}

/** Raum ohne flüchtige Felder (seen) – Grundlage für die Entscheidung „version +1“. */
function rps_room_essence(array $room): array
{
    foreach ($room['players'] as $id => $p) {
        unset($room['players'][$id]['seen']);
    }
    return $room;
}

/**
 * Beendet: Raum `finished` oder Duell, dessen aktuelles Match vorbei ist (Revanche nur optional).
 */
function rps_room_ended(array $room): bool
{
    if ($room['status'] === 'finished') {
        return true;
    }
    $current = $room['type'] === 'duel' && $room['current'] !== null ? ($room['matches'][$room['current']] ?? null) : null;
    return $current !== null && rps_match_over($current);
}

/**
 * Löschzeitpunkt eines Raums: beendet → 24 h nach der letzten Aktion, sonst nach 3 (Duell) bzw.
 * 7 Tagen (Turnier) ohne echte Aktion; spätestens 14 Tage nach Erstellung.
 * Echte Aktion = inhaltliche Änderung (version +1), reine Anwesenheit zählt nicht.
 */
function rps_room_expires(array $room, int $created, int $active): int
{
    $idle = match (true) {
        rps_room_ended($room) => RPS_FINISHED_KEEP,
        $room['type'] === 'tournament' => RPS_IDLE_TOURNAMENT,
        default => RPS_IDLE_DUEL,
    };
    return min($created + RPS_ROOM_MAX_AGE, $active + $idle);
}

/** Turnier: Matchbeginn (`readyAt`) merken, sobald beide Plätze besetzt sind (für die Claim-Frist). */
function rps_room_stamp_ready(array $room, int $now): array
{
    if ($room['type'] !== 'tournament') {
        return $room;
    }
    foreach ($room['matches'] as $mid => $m) {
        if (rps_match_playable($m) && ($m['readyAt'] ?? null) === null) {
            $room['matches'][$mid]['readyAt'] = $now;
        }
    }
    return $room;
}

function rps_room_next_match_id(array $room): array
{
    $id = 'm' . $room['nextMatch'];
    $room['nextMatch']++;
    return [$room, $id];
}

/** ID des spielbaren Matches, in dem der Spieler steckt, oder null. */
function rps_room_my_match(array $room, string $id): ?string
{
    foreach ($room['matches'] as $mid => $m) {
        if (rps_match_playable($m) && rps_match_index($m, $id) !== null) {
            return (string) $mid;
        }
    }
    return null;
}

function rps_room_require_my_match(array $room, string $id): string
{
    $mid = rps_room_my_match($room, $id);
    if ($mid === null) {
        throw new RpsError('Du spielst gerade kein Match.', 409);
    }
    return $mid;
}

/**
 * Ersetzt ein Match und löst bei Matchende die Folgen aus (Serie im Duell, Baum im Turnier).
 */
function rps_room_put_match(array $room, string $mid, array $match): array
{
    $wasOver = rps_match_over($room['matches'][$mid]);
    $room['matches'][$mid] = $match;
    if (!$wasOver && rps_match_over($match)) {
        $room = $room['type'] === 'duel'
            ? rps_duel_on_match_end($room, $mid)
            : rps_tournament_settle($room);
    }
    return $room;
}

/** Lazy-Auswertung aller Fristen. */
function rps_room_tick(array $room, int $now): array
{
    foreach (array_keys($room['matches']) as $mid) {
        $m = $room['matches'][$mid];   // aktueller Stand (Matchende kann Folge-Matches ändern)
        $ticked = rps_match_tick($m, $now, $room['type'] === 'duel');
        if ($ticked !== $m) {
            $room = rps_room_put_match($room, (string) $mid, $ticked);
        }
    }
    return rps_room_stamp_ready($room, $now);
}

function rps_room_commit(array $room, string $id, string $hash, int $now): array
{
    rps_room_require_active($room, $id);
    $mid = rps_room_require_my_match($room, $id);
    $m = $room['matches'][$mid];
    return rps_room_put_match($room, $mid, rps_match_commit($m, rps_match_index($m, $id), $hash, $now));
}

function rps_room_reveal(array $room, string $id, string $move, string $nonce): array
{
    rps_room_require_active($room, $id);
    $mid = rps_room_require_my_match($room, $id);
    $m = $room['matches'][$mid];
    $idx = rps_match_index($m, $id);
    return rps_room_put_match($room, $mid, rps_match_reveal($m, $idx, $move, $nonce, $room['variant']));
}

/** Sieg beanspruchen, wenn der Gegner zu lange nicht gesehen wurde. */
function rps_room_claim(array $room, string $id, int $now): array
{
    rps_room_require_active($room, $id);
    $mid = rps_room_require_my_match($room, $id);
    $m = $room['matches'][$mid];
    $idx = rps_match_index($m, $id);
    $away = $now - $room['players'][$m['p'][1 - $idx]]['seen'];
    if ($away <= RPS_CLAIM_SECONDS) {
        throw new RpsError(sprintf(
            'Dein Gegner war vor %d s zuletzt da. Den Sieg kannst du erst nach %d s Abwesenheit beanspruchen.',
            max(0, $away),
            RPS_CLAIM_SECONDS
        ), 409);
    }
    if ($room['type'] === 'tournament' && $now - ($m['readyAt'] ?? $now) < RPS_TOURNAMENT_CLAIM_SECONDS) {
        throw new RpsError('Im Turnier kannst du den Sieg erst 24 Stunden nach Matchbeginn beanspruchen.', 409);
    }
    return rps_room_put_match($room, $mid, rps_match_finish($m, $idx, 'claim'));
}

function rps_room_react(array $room, string $id, string $emoji, int $now): array
{
    rps_room_require_active($room, $id);
    $last = $room['players'][$id]['lastReact'];
    if ($last !== null && $now - $last < RPS_REACT_INTERVAL) {
        throw new RpsError('Nicht so schnell – höchstens eine Reaktion pro Sekunde.', 429);
    }
    $room['players'][$id]['lastReact'] = $now;
    $room['reactions'][] = ['id' => $room['nextReaction'], 'from' => $id, 'emoji' => $emoji, 't' => $now];
    $room['nextReaction']++;
    $room['reactions'] = array_slice($room['reactions'], -RPS_REACTIONS_KEEP);
    return $room;
}

/**
 * Chat-Nachricht in der Turnier-Lobby (vor dem Start). Der Name wird mitgespeichert, weil
 * Spieler, die die Lobby verlassen, aus dem Raum entfernt werden. Beim Start wird der Chat gelöscht.
 */
function rps_room_chat(array $room, string $id, string $text, int $now): array
{
    rps_room_require_active($room, $id);
    if ($room['type'] !== 'tournament' || $room['status'] !== 'lobby') {
        throw new RpsError('Der Chat ist nur in der Turnier-Lobby offen.', 409);
    }
    $last = $room['players'][$id]['lastChat'] ?? null;
    if ($last !== null && $now - $last < RPS_CHAT_INTERVAL) {
        throw new RpsError('Nicht so schnell – warte kurz bis zur nächsten Nachricht.', 429);
    }
    $chatId = $room['nextChat'] ?? 1;
    $room['players'][$id]['lastChat'] = $now;
    $room['chat'] = $room['chat'] ?? [];
    $room['chat'][] = ['id' => $chatId, 'from' => $id, 'name' => $room['players'][$id]['name'], 'text' => $text, 't' => $now];
    $room['chat'] = array_slice($room['chat'], -RPS_CHAT_KEEP);
    $room['nextChat'] = $chatId + 1;
    return $room;
}

/** Host-Rolle an den nächsten aktiven Spieler (Teilnehmer bevorzugt) übergeben. */
function rps_room_pass_host(array $room): array
{
    $active = rps_room_active_ids($room);
    $players = array_values(array_filter($active, static fn(string $p): bool => !$room['players'][$p]['spectator']));
    $room['host'] = $players[0] ?? $active[0] ?? null;
    return $room;
}

/** Beitritt: Duell oder Turnier. @return array{0:array,1:string,2:bool} [room, id, spectator] */
function rps_room_join(array $room, string $name, string $tokenHash, int $now): array
{
    return $room['type'] === 'duel'
        ? rps_duel_join($room, $name, $tokenHash, $now)
        : rps_tournament_join($room, $name, $tokenHash, $now);
}

function rps_room_leave(array $room, string $id): array
{
    if ($room['players'][$id]['left']) {
        return $room;
    }
    return $room['type'] === 'duel'
        ? rps_duel_leave($room, $id)
        : rps_tournament_leave($room, $id);
}

/** Spieler als gegangen markieren und sein laufendes Match dem Gegner geben. */
function rps_room_mark_left(array $room, string $id): array
{
    $room['players'][$id]['left'] = true;
    $mid = rps_room_my_match($room, $id);
    if ($mid !== null) {
        $m = $room['matches'][$mid];
        $room = rps_room_put_match($room, $mid, rps_match_finish($m, 1 - rps_match_index($m, $id), 'leave'));
    }
    if ($room['host'] === $id) {
        $room = rps_room_pass_host($room);
    }
    return $room;
}
