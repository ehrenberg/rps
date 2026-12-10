<?php
// Web-Push: Eingabeprüfung, VAPID, Verschlüsselung (Gegenprobe durch Entschlüsseln), Ereignisse, API.
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** Browser-Seite einer Subscription: [Schlüssel, Subscription-Array für die API]. */
function t_push_browser(string $endpoint = 'https://updates.push.services.mozilla.com/wpush/v2/abc'): array
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $auth = random_bytes(16);
    return [$key, $auth, ['endpoint' => $endpoint, 'keys' => ['p256dh' => rps_b64url(rps_ec_public_raw($key)), 'auth' => rps_b64url($auth)]]];
}

/** Entschlüsselt wie ein Browser (RFC 8291), als unabhängige Gegenprobe. */
function t_push_decrypt(string $body, OpenSSLAsymmetricKey $uaKey, string $auth): string
{
    $salt = substr($body, 0, 16);
    $idlen = ord($body[20]);
    $asPublic = substr($body, 21, $idlen);
    $cipher = substr($body, 21 + $idlen, -16);
    $tag = substr($body, -16);
    $uaPublic = rps_ec_public_raw($uaKey);
    $shared = openssl_pkey_derive(rps_ec_public_from_raw($asPublic), $uaKey, 32);
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    assert_true($plain !== false, 'entschlüsselbar');
    assert_same("\x02", substr($plain, -1), 'Padding-Trenner');
    return substr($plain, 0, -1);
}

function test_push_endpoint_allowlist(): void
{
    assert_true(rps_push_endpoint_allowed('https://updates.push.services.mozilla.com/wpush/v2/x'));
    assert_true(rps_push_endpoint_allowed('https://fcm.googleapis.com/fcm/send/x'));
    assert_true(rps_push_endpoint_allowed('https://web.push.apple.com/x'));
    assert_true(!rps_push_endpoint_allowed('http://fcm.googleapis.com/x'), 'nur https');
    assert_true(!rps_push_endpoint_allowed('https://evil.example/fcm.googleapis.com'));
    assert_true(!rps_push_endpoint_allowed('https://fcm.googleapis.com.evil.example/x'));
    assert_true(!rps_push_endpoint_allowed('https://localhost/x'));
    assert_true(!rps_push_endpoint_allowed('https://fcm.googleapis.com:8443/x'), 'kein Port');
    assert_true(!rps_push_endpoint_allowed('https://u@fcm.googleapis.com/x'));
}

function test_push_valid_sub(): void
{
    [, , $sub] = t_push_browser();
    assert_same($sub['endpoint'], rps_valid_push_sub($sub)['endpoint']);
    assert_rps_error(static fn() => rps_valid_push_sub(['endpoint' => 'https://example.com/x'] + $sub), 400);
    assert_rps_error(static fn() => rps_valid_push_sub(['keys' => ['p256dh' => 'AAAA', 'auth' => $sub['keys']['auth']]] + $sub), 400);
    assert_rps_error(static fn() => rps_valid_push_sub(['keys' => ['p256dh' => $sub['keys']['p256dh'], 'auth' => 'a+b/']] + $sub), 400);
    assert_rps_error(static fn() => rps_valid_push_sub('x'), 400);
}

function test_push_encrypt_roundtrip(): void
{
    [$key, $auth, $sub] = t_push_browser();
    $payload = '{"title":"Turnier startet!","body":"Los – gegen Cem"}';
    $body = rps_push_encrypt($payload, rps_b64url_decode($sub['keys']['p256dh']), $auth);
    assert_same(4096, unpack('N', substr($body, 16, 4))[1]);
    assert_same(65, ord($body[20]));
    assert_same($payload, t_push_decrypt($body, $key, $auth));
}

function test_push_vapid_keys_and_jwt(): void
{
    $pdo = t_pdo();
    $v = rps_push_vapid($pdo);
    assert_same($v, rps_push_vapid($pdo), 'einmal erzeugt, dann gespeichert');
    assert_same(65, strlen(rps_b64url_decode($v['public'])));
    $jwt = rps_push_vapid_jwt($v, 'https://fcm.googleapis.com/fcm/send/x', T0);
    [$h, $c, $sig] = explode('.', $jwt);
    $claims = json_decode(rps_b64url_decode($c), true);
    assert_same(['aud' => 'https://fcm.googleapis.com', 'exp' => T0 + 43200, 'sub' => RPS_PUSH_SUBJECT], $claims);
    $raw = rps_b64url_decode($sig);
    assert_same(64, strlen($raw));
    // Gegenprobe: r||s zurück nach DER und mit dem Public Key prüfen
    $int = static function (string $x): string {
        $x = ltrim($x, "\0");
        if (ord($x[0]) & 0x80) {
            $x = "\0" . $x;
        }
        return "\x02" . chr(strlen($x)) . $x;
    };
    $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    $der = "\x30" . chr(strlen($seq)) . $seq;
    assert_same(1, openssl_verify("$h.$c", $der, rps_ec_public_from_raw(rps_b64url_decode($v['public'])), OPENSSL_ALGO_SHA256));
}

function test_push_events_from_room_changes(): void
{
    [$room, $ids] = t_room('tournament', 5);
    $started = rps_tournament_start($room, $ids[0]);
    $events = array_map(static fn(string $id): ?array => rps_push_event($room, $started, $id), $ids);
    $titles = array_column(array_filter($events), 'title');
    assert_same(5, count($titles), 'alle bekommen eine Meldung');
    assert_true(in_array('Turnier startet!', $titles, true));
    assert_true(in_array('Turnier gestartet!', $titles, true), 'Freilos');
    assert_same(null, rps_push_event($started, $started, $ids[1]), 'ohne Änderung nichts');

    [$duel, $dids] = t_room('duel', 1);
    [$token, $hash] = rps_new_token();
    [$joined] = rps_room_join($duel, 'Ben', $hash, T0);
    assert_same(['title' => 'Ben ist da!', 'body' => 'Ben ist da – euer Duell startet!'], rps_push_event($duel, $joined, $dids[0]));
}

function test_push_api_subscribe_collect_and_cleanup(): void
{
    $pdo = t_pdo();
    $host = t_api($pdo, ['action' => 'create', 'type' => 'tournament', 'name' => 'Host']);
    $code = $host['code'];
    $players = [$host];
    for ($i = 1; $i < 3; $i++) {
        $players[] = t_api($pdo, ['action' => 'join', 'code' => $code, 'name' => "P$i"]);
    }
    assert_same(65, strlen(rps_b64url_decode(t_api($pdo, ['action' => 'vapid'])['key'])));
    [, , $sub] = t_push_browser();
    foreach ($players as $p) {
        assert_same(['ok' => true], t_api($pdo, ['action' => 'push', 'code' => $code, 'token' => $p['token'], 'sub' => $sub]));
    }
    assert_rps_error(static fn() => t_api($pdo, ['action' => 'push', 'code' => $code, 'token' => str_repeat('a', 64), 'sub' => $sub]), 403);
    assert_rps_error(static fn() => t_api($pdo, ['action' => 'push', 'code' => $code, 'token' => $host['token'], 'sub' => ['endpoint' => 'https://example.com/']]), 400);
    t_api($pdo, ['action' => 'push', 'code' => $code, 'token' => $players[2]['token'], 'sub' => null]);
    assert_same(2, count(rps_db_push_subs($pdo, $code)), 'abgemeldet');

    rps_push_take();
    t_api($pdo, ['action' => 'start', 'code' => $code, 'token' => $host['token']]);
    $queue = rps_push_take();
    assert_same([$players[1]['me']], array_column(array_column($queue, 'sub'), 'player'), 'nur angemeldete, nicht der Host selbst');
    assert_same($code, $queue[0]['code']);
    assert_same([], rps_push_take(), 'geleert');

    // Raum abgelaufen → Push-Adressen weg
    rps_db_cleanup($pdo, T0 + 30 * 86400);
    assert_same([], rps_db_push_subs($pdo, $code));
}

function test_push_request_shape(): void
{
    $pdo = t_pdo();
    [$key, $auth, $sub] = t_push_browser('https://fcm.googleapis.com/fcm/send/xyz');
    $item = ['code' => 'abc234', 'sub' => ['player' => 'p1'] + rps_valid_push_sub($sub), 'event' => ['title' => 'T', 'body' => 'B']];
    $r = rps_push_request(rps_push_vapid($pdo), $item, T0);
    assert_same('https://fcm.googleapis.com/fcm/send/xyz', $r['url']);
    assert_true(in_array('Content-Encoding: aes128gcm', $r['headers'], true));
    assert_true((bool) preg_grep('/^Authorization: vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]{87}$/', $r['headers']));
    assert_same(['title' => 'T', 'body' => 'B', 'code' => 'abc234'], json_decode(t_push_decrypt($r['body'], $key, $auth), true));
}
