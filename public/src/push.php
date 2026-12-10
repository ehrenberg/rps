<?php
// Web-Push (RFC 8030/8291/8292) ohne Bibliothek: VAPID-Schlüssel, Verschlüsselung (aes128gcm),
// Ereignisse aus Raum-Änderungen, Versand. Push-Adressen liegen nur in push_subs und verschwinden mit
// dem Raum (siehe rps_db_cleanup). Der Server schickt nur an bekannte Push-Dienste (kein SSRF).
declare(strict_types=1);

const RPS_PUSH_SUBJECT = 'https://rps.bastianswelt.de';
const RPS_PUSH_TTL = 3600;              // Sekunden, die der Push-Dienst eine Meldung aufhebt
const RPS_PUSH_TIMEOUT = 4;             // Sekunden je Versand
const RPS_PUSH_MAX_ENDPOINT = 1024;
const RPS_PUSH_RECORD_SIZE = 4096;
/** Erlaubte Push-Dienste (Host-Endungen); alles andere wird abgelehnt. */
const RPS_PUSH_HOSTS = [
    'push.services.mozilla.com', 'fcm.googleapis.com', 'android.googleapis.com',
    'notify.windows.com', 'push.apple.com',
];
/** DER-Präfix eines unkomprimierten P-256-Public-Keys (SubjectPublicKeyInfo). */
const RPS_P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

/** Pro Request gesammelte Meldungen; api.php verschickt sie nach der Antwort. */
$GLOBALS['rps_push_queue'] = [];

function rps_b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function rps_b64url_decode(string $s): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
        return null;
    }
    $bin = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $bin === false ? null : $bin;
}

// ─── Eingabe ───

/** Prüft die Subscription aus dem Browser. @return array{endpoint:string,p256dh:string,auth:string} */
function rps_valid_push_sub(mixed $sub): array
{
    $bad = static fn(): RpsError => new RpsError('Ungültige Push-Anmeldung.', 400);
    if (!is_array($sub) || !is_string($sub['endpoint'] ?? null) || !is_array($sub['keys'] ?? null)) {
        throw $bad();
    }
    $endpoint = $sub['endpoint'];
    if (strlen($endpoint) > RPS_PUSH_MAX_ENDPOINT || !rps_push_endpoint_allowed($endpoint)) {
        throw $bad();
    }
    $p256dh = is_string($sub['keys']['p256dh'] ?? null) ? rps_b64url_decode($sub['keys']['p256dh']) : null;
    $auth = is_string($sub['keys']['auth'] ?? null) ? rps_b64url_decode($sub['keys']['auth']) : null;
    if ($p256dh === null || strlen($p256dh) !== 65 || $p256dh[0] !== "\x04" || $auth === null || strlen($auth) !== 16) {
        throw $bad();
    }
    return ['endpoint' => $endpoint, 'p256dh' => rps_b64url($p256dh), 'auth' => rps_b64url($auth)];
}

function rps_push_endpoint_allowed(string $endpoint): bool
{
    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
        return false;
    }
    $host = strtolower($parts['host'] ?? '');
    foreach (RPS_PUSH_HOSTS as $allowed) {
        if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
            return true;
        }
    }
    return false;
}

// ─── VAPID-Schlüssel (einmal erzeugt, in der DB) ───

/** @return array{private:string,public:string} private = PEM, public = base64url (65 Byte, unkomprimiert) */
function rps_push_vapid(PDO $pdo): array
{
    $keys = rps_db_meta_get($pdo, 'vapid');
    if ($keys === null) {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('VAPID-Schlüssel konnte nicht erzeugt werden');
        }
        rps_db_meta_add($pdo, 'vapid', json_encode(['private' => $pem, 'public' => rps_b64url(rps_ec_public_raw($key))], JSON_THROW_ON_ERROR));
        $keys = rps_db_meta_get($pdo, 'vapid'); // bei gleichzeitiger Erzeugung gewinnt der erste
    }
    return json_decode((string) $keys, true, 4, JSON_THROW_ON_ERROR);
}

/** Unkomprimierter Public Key (0x04 || X || Y) eines EC-Schlüssels. */
function rps_ec_public_raw(OpenSSLAsymmetricKey $key): string
{
    $ec = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
}

function rps_ec_public_from_raw(string $raw): OpenSSLAsymmetricKey
{
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(RPS_P256_SPKI_PREFIX) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $key = openssl_pkey_get_public($pem);
    if ($key === false) {
        throw new RuntimeException('Ungültiger EC-Schlüssel');
    }
    return $key;
}

/** VAPID-JWT (ES256) für die Herkunft des Endpunkts. */
function rps_push_vapid_jwt(array $vapid, string $endpoint, int $now): string
{
    $p = parse_url($endpoint);
    $claims = ['aud' => $p['scheme'] . '://' . $p['host'], 'exp' => $now + 12 * 3600, 'sub' => RPS_PUSH_SUBJECT];
    $input = rps_b64url('{"typ":"JWT","alg":"ES256"}') . '.' . rps_b64url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    if (!openssl_sign($input, $der, $vapid['private'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('VAPID-Signatur fehlgeschlagen');
    }
    return $input . '.' . rps_b64url(rps_ecdsa_der_to_raw($der));
}

/** DER-ECDSA-Signatur → r || s (je 32 Byte), wie JWS es verlangt. */
function rps_ecdsa_der_to_raw(string $der): string
{
    $pos = 2; // SEQUENCE, Länge (< 128 bei P-256)
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = ltrim(substr($der, $pos + 2, $len), "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

// ─── Verschlüsselung (RFC 8291, aes128gcm) ───

/**
 * @param string $uaPublic 65 Byte, $authSecret 16 Byte (aus der Subscription)
 * @param array{0:OpenSSLAsymmetricKey,1:string}|null $ephemeral für Tests: [Schlüssel, salt]
 */
function rps_push_encrypt(string $payload, string $uaPublic, string $authSecret, ?array $ephemeral = null): string
{
    [$asKey, $salt] = $ephemeral ?? [openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]), random_bytes(16)];
    $asPublic = rps_ec_public_raw($asKey);
    $shared = openssl_pkey_derive(rps_ec_public_from_raw($uaPublic), $asKey, 32);
    if ($shared === false) {
        throw new RuntimeException('ECDH fehlgeschlagen');
    }
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Verschlüsselung fehlgeschlagen');
    }
    return $salt . pack('N', RPS_PUSH_RECORD_SIZE) . chr(65) . $asPublic . $cipher . $tag;
}

// ─── Ereignisse ───

/**
 * Meldung für einen Spieler aus altem und neuem Raum (wie detectEvents in watcher.js, ohne „Zug“).
 * @return array{title:string,body:string}|null
 */
function rps_push_event(array $old, array $new, string $id): ?array
{
    if (!isset($old['players'][$id], $new['players'][$id]) || $new['players'][$id]['left']) {
        return null;
    }
    $prev = rps_room_summary($old, 0, $id, 0);
    $next = rps_room_summary($new, 0, $id, 0);
    if (isset($prev['gone']) || isset($next['gone'])) {
        return null;
    }
    $opp = $next['opponent'];
    $tour = $next['type'] === 'tournament';
    if (!$tour && $next['status'] === 'running' && $opp !== null && ($prev['status'] === 'lobby' || $prev['opponent'] === null)) {
        return ['title' => "$opp ist da!", 'body' => "$opp ist da – euer Duell startet!"];
    }
    $started = $tour && $prev['status'] === 'lobby' && $next['status'] === 'running';
    if ($tour && !$next['spectator'] && $next['myMatch'] !== null && $next['myMatch'] !== $prev['myMatch']) {
        if ($started) {
            return ['title' => 'Turnier startet!', 'body' => $opp !== null ? "Das Turnier startet – dein erstes Match gegen $opp!" : 'Das Turnier startet – dein erstes Match beginnt!'];
        }
        return ['title' => 'Dein Match beginnt!', 'body' => $opp !== null ? "Dein Turnier-Match gegen $opp beginnt!" : 'Dein Turnier-Match beginnt!'];
    }
    if ($started) {
        return ['title' => 'Turnier gestartet!', 'body' => $next['spectator'] ? 'Das Turnier hat begonnen – schau zu!' : 'Das Turnier hat begonnen – du hast ein Freilos.'];
    }
    if ($next['rematchWanted'] && !$prev['rematchWanted']) {
        return ['title' => 'Revanche?', 'body' => ($opp ?? 'Dein Gegner') . ' will eine Revanche!'];
    }
    if ($tour && $next['status'] === 'finished' && $prev['status'] !== 'finished') {
        return ['title' => 'Turnier vorbei!', 'body' => $next['champion'] !== null ? "Turnier vorbei – {$next['champion']} gewinnt!" : 'Das Turnier ist vorbei.'];
    }
    return null;
}

/** Nach einer inhaltlichen Änderung: Meldungen für angemeldete Spieler (außer dem Handelnden) vormerken. */
function rps_push_collect(PDO $pdo, string $code, array $old, array $new, ?string $actor): void
{
    foreach (rps_db_push_subs($pdo, $code) as $sub) {
        if ($sub['player'] === $actor) {
            continue;
        }
        $event = rps_push_event($old, $new, $sub['player']);
        if ($event !== null) {
            $GLOBALS['rps_push_queue'][] = ['code' => $code, 'sub' => $sub, 'event' => $event];
        }
    }
}

/** Vorgemerkte Meldungen holen und leeren. @return list<array> */
function rps_push_take(): array
{
    $queue = $GLOBALS['rps_push_queue'];
    $GLOBALS['rps_push_queue'] = [];
    return $queue;
}

// ─── Versand ───

/** @return array{url:string,headers:list<string>,body:string} */
function rps_push_request(array $vapid, array $item, int $now): array
{
    $sub = $item['sub'];
    $payload = json_encode($item['event'] + ['code' => $item['code']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $body = rps_push_encrypt($payload, rps_b64url_decode($sub['p256dh']), rps_b64url_decode($sub['auth']));
    return [
        'url' => $sub['endpoint'],
        'headers' => [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: ' . RPS_PUSH_TTL,
            'Urgency: high',
            'Topic: rps' . $item['code'],
            'Authorization: vapid t=' . rps_push_vapid_jwt($vapid, $sub['endpoint'], $now) . ', k=' . $vapid['public'],
        ],
        'body' => $body,
    ];
}

/**
 * Verschickt alle Meldungen (parallel mit curl, sonst nacheinander). Abgelaufene Anmeldungen
 * (404/410) werden gelöscht. Fehler werden nur gezählt geloggt, ohne Adressen.
 */
function rps_push_send_all(PDO $pdo, array $queue, int $now): void
{
    if ($queue === []) {
        return;
    }
    $vapid = rps_push_vapid($pdo);
    $requests = [];
    foreach ($queue as $item) {
        try {
            $requests[] = [$item, rps_push_request($vapid, $item, $now)];
        } catch (Throwable) {
            error_log('rps push: Meldung konnte nicht verschlüsselt werden');
        }
    }
    $statuses = function_exists('curl_multi_init') ? rps_push_http_curl(array_column($requests, 1)) : rps_push_http_stream(array_column($requests, 1));
    foreach ($requests as $i => [$item]) {
        $status = $statuses[$i] ?? 0;
        if ($status === 404 || $status === 410) {
            rps_db_push_delete($pdo, $item['code'], $item['sub']['player']);
        } elseif ($status < 200 || $status >= 300) {
            error_log(sprintf('rps push: Versand fehlgeschlagen (HTTP %d)', $status));
        }
    }
}

/** @param list<array{url:string,headers:list<string>,body:string}> $requests @return list<int> */
function rps_push_http_curl(array $requests): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $r) {
        $h = curl_init($r['url']);
        curl_setopt_array($h, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $r['body'], CURLOPT_HTTPHEADER => $r['headers'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => RPS_PUSH_TIMEOUT, CURLOPT_CONNECTTIMEOUT => RPS_PUSH_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        curl_multi_add_handle($multi, $h);
        $handles[] = $h;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running && $status === CURLM_OK);
    $codes = [];
    foreach ($handles as $h) {
        $codes[] = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $h);
    }
    curl_multi_close($multi);
    return $codes;
}

/** @param list<array{url:string,headers:list<string>,body:string}> $requests @return list<int> */
function rps_push_http_stream(array $requests): array
{
    $codes = [];
    foreach ($requests as $r) {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $r['headers']), 'content' => $r['body'],
            'timeout' => RPS_PUSH_TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $http_response_header = [];
        @file_get_contents($r['url'], false, $ctx);
        $codes[] = preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) ? (int) $m[1] : 0;
    }
    return $codes;
}
