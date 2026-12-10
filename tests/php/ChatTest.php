<?php
// Turnier-Chat: Bereinigung, Grenzen, nur im Turnier (Lobby und laufend), API.
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function test_chat_clean_text(): void
{
    assert_same('Hallo zusammen 👋', rps_clean_chat("  Hallo\n\tzusammen \u{200B}👋 "));
    assert_same(str_repeat('a', RPS_CHAT_MAX), rps_clean_chat(str_repeat('a', RPS_CHAT_MAX)));
    assert_rps_error(static fn() => rps_clean_chat(str_repeat('a', RPS_CHAT_MAX + 1)), 400, 'höchstens');
    assert_rps_error(static fn() => rps_clean_chat(" \u{200B} "), 400, 'leer');
    assert_rps_error(static fn() => rps_clean_chat(null), 400, 'Ungültige');
    assert_rps_error(static fn() => rps_clean_chat(['x']), 400, 'Ungültige');
    assert_rps_error(static fn() => rps_clean_chat("\xff"), 400, 'Ungültige');
}

function test_chat_rate_limit_and_cap(): void
{
    [$room, [$a, $b]] = t_room('tournament', 3);
    $room = rps_room_chat($room, $a, 'Hi', T0);
    assert_rps_error(static fn() => rps_room_chat($room, $a, 'nochmal', T0 + 1), 429, 'warte');
    $room = rps_room_chat($room, $b, 'Moin', T0 + 1);
    $room = rps_room_chat($room, $a, 'Los gehts', T0 + RPS_CHAT_INTERVAL);
    assert_same([1, 2, 3], array_column($room['chat'], 'id'));
    assert_same(['id' => 1, 'from' => $a, 'name' => 'Spieler0', 'text' => 'Hi', 't' => T0], $room['chat'][0]);
    for ($i = 0; $i < RPS_CHAT_KEEP + 5; $i++) {
        $room = rps_room_chat($room, $b, "n$i", T0 + 100 + $i * RPS_CHAT_INTERVAL);
    }
    assert_same(RPS_CHAT_KEEP, count($room['chat']));
    assert_same(3 + RPS_CHAT_KEEP + 5, end($room['chat'])['id']);
}

function test_chat_only_in_tournament_and_kept_after_start(): void
{
    [$duel, [$d]] = t_room('duel', 2);
    assert_rps_error(static fn() => rps_room_chat($duel, $d, 'Hi', T0), 409, 'Turnier');

    [$room, [$a, $b]] = t_room('tournament', 3);
    $room = rps_room_chat($room, $b, 'Hi', T0);
    $room = rps_tournament_start($room, $a);
    assert_same('running', $room['status']);
    $room = rps_room_chat($room, $a, 'Viel Glück!', T0 + 10);
    assert_same(['Hi', 'Viel Glück!'], array_column($room['chat'], 'text'));
}

function test_chat_name_survives_leaving_lobby(): void
{
    [$room, [, $b]] = t_room('tournament', 3);
    $room = rps_room_chat($room, $b, 'Bin gleich weg', T0);
    $room = rps_room_leave($room, $b);
    assert_true(!isset($room['players'][$b]));
    assert_same('Spieler1', $room['chat'][0]['name']);
}

function test_chat_legacy_room_without_fields(): void
{
    [$room, [$a]] = t_room('tournament', 3);
    unset($room['chat'], $room['nextChat'], $room['players'][$a]['lastChat']);
    $room = rps_room_chat($room, $a, 'Alt', T0);
    assert_same(1, $room['chat'][0]['id']);
    assert_same(2, $room['nextChat']);
}

function test_api_chat_roundtrip(): void
{
    $pdo = t_pdo();
    $a = t_api($pdo, ['action' => 'create', 'type' => 'tournament', 'name' => 'Anna']);
    $b = t_api($pdo, ['action' => 'join', 'code' => $a['code'], 'name' => 'Ben']);
    $before = t_api($pdo, ['action' => 'state', 'code' => $a['code'], 'token' => $a['token']]);
    assert_same([], $before['chat']);
    $r = t_api($pdo, ['action' => 'chat', 'code' => $a['code'], 'token' => $b['token'], 'text' => ' Servus! ']);
    assert_same(true, $r['ok']);
    assert_same($before['version'] + 1, $r['version']);
    $after = t_api($pdo, ['action' => 'state', 'code' => $a['code'], 'token' => $a['token']]);
    assert_same('Servus!', $after['chat'][0]['text']);
    assert_same('Ben', $after['chat'][0]['name']);
    assert_same($b['me'], $after['chat'][0]['from']);
    assert_rps_error(static fn() => t_api($pdo, ['action' => 'chat', 'code' => $a['code'], 'token' => $a['token']]), 400, 'Ungültige');
}
