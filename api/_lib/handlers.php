<?php
/*
 * API-Aktionen. Aufruf: api/index.php?a=<aktion>
 *
 *   GET  config   öffentliche Einstellungen für die App
 *   POST create   {ciphertext, authHash, statusHash, hasPassword, ttl, notifyEmail?, notifyToken?}
 *   POST mailcode   {email}                                    Bestätigungscode an die Adresse schicken (mail.php)
 *   POST mailverify {email, code, expires, signature}          Code prüfen → Token für notifyEmail
 *   POST peek     {id}                                         Zustand für Empfänger (ohne zu öffnen)
 *   POST read     {id, token, claim?}                          einmal abholen (claim: Zufallswert dieses Browsers)
 *   POST ack      {id, claim}                                  Empfang bestätigen → Chiffretext sofort gelöscht
 *   POST status   {id, statusToken}                            Zustand für Absender
 *   POST revoke   {id, statusToken}                            Absender zieht ungelesene Nachricht zurück
 *
 * Zustände einer Nachricht: waiting → read | expired | revoked | destroyed
 */
declare(strict_types=1);

/** @return array<string, array{0:string, 1:callable}> */
function kv_routes(): array
{
    return [
        'config'  => ['GET',  'kv_action_config'],
        'create'  => ['POST', 'kv_action_create'],
        'peek'    => ['POST', 'kv_action_peek'],
        'read'    => ['POST', 'kv_action_read'],
        'ack'     => ['POST', 'kv_action_ack'],
        'status'  => ['POST', 'kv_action_status'],
        'revoke'  => ['POST', 'kv_action_revoke'],
        'mailcode'   => ['POST', 'kv_action_mailcode'],
        'mailverify' => ['POST', 'kv_action_mailverify'],
    ];
}

/** @return array<string,mixed> */
function kv_action_config(PDO $db, array &$deferred): array
{
    $c = kv_config();
    return [
        'version'         => 1,
        'mail'            => kv_mail_enabled(),
        'maxMessageChars' => (int)$c['limits']['max_message_chars'],
        'ttlOptions'      => array_values(array_map('intval', $c['limits']['ttl_options'])),
        'defaultTtl'      => (int)$c['limits']['default_ttl'],
        'maxAttempts'     => (int)$c['limits']['max_attempts'],
    ];
}

/** @return array<string,mixed> */
function kv_action_create(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'create');
    $c = kv_config();
    $maxCt = kv_max_ciphertext_len();
    $body = kv_body($maxCt + 4096);

    // Einmal-Kuverts sind kostenlos und ohne Konto.
    // Gegen Missbrauch zählt ein Tageskontingent pro (gehashter) IP-Adresse.
    $client = kv_hmac('client', kv_client_net());

    $ct = kv_str($body, 'ciphertext', $maxCt);
    $bin = kv_b64url_decode($ct);
    if ($bin === null || strlen($bin) < 12 + 16 + 1) {
        throw new KvError(400, 'bad_ciphertext', 'Ungültige Nachricht.');
    }
    $authHash = kv_hex64(kv_str($body, 'authHash', 64));
    $statusHash = kv_hex64(kv_str($body, 'statusHash', 64));
    $hasPassword = !empty($body['hasPassword']) ? 1 : 0;

    $ttl = (int)($body['ttl'] ?? $c['limits']['default_ttl']);
    if (!in_array($ttl, array_map('intval', $c['limits']['ttl_options']), true)) {
        throw new KvError(400, 'bad_ttl', 'Ungültige Gültigkeitsdauer.');
    }

    // Meldung nur an bestätigte Adressen, sonst ließen sich Mails an Fremde auslösen.
    $email = trim(kv_str($body, 'notifyEmail', 254));
    if ($email !== '') {
        kv_require_mail();
        $email = kv_mail_address($email);
        if (!kv_mail_token_valid($email, kv_str($body, 'notifyToken', 128))) {
            throw new KvError(403, 'mail_unverified', 'Bitte bestätige deine E-Mail-Adresse noch einmal.');
        }
    }

    $quota = (int)($c['limits']['daily_creates_per_ip'] ?? 50);
    if ($quota > 0) {
        $used = kv_bump($db, kv_hmac('quota', $client . '|' . date('Y-m-d')), 86400 + 3600);
        if ($used > $quota) {
            throw new KvError(429, 'quota_exceeded', "Tageslimit erreicht ({$quota} Kuverts pro Tag).");
        }
    }

    $now = kv_now();
    $id = kv_b64url(random_bytes(16));
    $expires = $now + $ttl;
    $st = $db->prepare('INSERT INTO kv_messages
        (id, ciphertext, auth_hash, status_hash, has_password, state, failed_attempts, notify_email, license_hash, created_at, expires_at, read_at, purge_at)
        VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, NULL, ?)');
    $st->execute([
        $id, $ct, $authHash, $statusHash, $hasPassword, 'waiting',
        $email !== '' ? $email : null, '', $now, $expires,   // license_hash: nicht mehr gebraucht
        $expires + (int)$c['limits']['status_retention'],
    ]);

    return ['id' => $id, 'createdAt' => $now, 'expiresAt' => $expires, 'notify' => $email !== ''];
}

/** @return array<string,mixed>|null */
function kv_load(PDO $db, string $id, bool $lock = false): ?array
{
    $st = $db->prepare('SELECT * FROM kv_messages WHERE id = ?' . ($lock && !kv_is_sqlite($db) ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $row = $st->fetch();
    $st->closeCursor();
    if (!$row) {
        return null;
    }
    if ($row['state'] === 'waiting' && (int)$row['expires_at'] < kv_now()) {
        $db->prepare("UPDATE kv_messages SET state = 'expired', ciphertext = NULL, notify_email = NULL WHERE id = ? AND state = 'waiting'")
           ->execute([$id]);
        $row['state'] = 'expired';
        $row['ciphertext'] = null;
        $row['notify_email'] = null;
    }
    return $row;
}

/** @param array<string,mixed>|null $row @return array<string,mixed> */
function kv_public_state(?array $row): array
{
    if (!$row) {
        return ['state' => 'unknown'];
    }
    $out = [
        'state'       => (string)$row['state'],
        'hasPassword' => (bool)(int)$row['has_password'],
        'expiresAt'   => (int)$row['expires_at'],
    ];
    if ($row['read_at'] !== null) {
        $out['readAt'] = (int)$row['read_at'];
    }
    return $out;
}

/** @return array<string,mixed> */
function kv_action_peek(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'peek');
    $body = kv_body(1024);
    $id = kv_message_id(kv_str($body, 'id', 64));
    return kv_public_state(kv_load($db, $id));
}

/**
 * Genau ein Leser bekommt den Inhalt. Damit bei einem Verbindungsabbruch nichts verloren geht, bleibt der Chiffretext
 * noch kurz (limits.claim_seconds) für genau den Browser liegen, der geöffnet hat: Er weist sich mit seinem
 * Zufallswert "claim" aus. Sobald er den Empfang bestätigt (ack), wird sofort gelöscht. Ohne claim: wie früher sofort.
 * @return array<string,mixed>
 */
function kv_action_read(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'read');
    $body = kv_body(1024);
    $id = kv_message_id(kv_str($body, 'id', 64));
    $tokenHash = kv_token_hash(kv_str($body, 'token', 64));
    $claim = kv_str($body, 'claim', 64);
    $claimHash = $claim !== '' ? kv_token_hash($claim) : null;

    // Die Transaktion reiht gleichzeitige Versuche hintereinander: Mehr als max_attempts Passwörter lassen sich nie prüfen.
    // Fehler werden zurückgegeben statt geworfen, damit der Zähler trotzdem gespeichert wird.
    $out = kv_tx($db, static function () use ($db, $id, $tokenHash, $claimHash, &$deferred) {
        return kv_read_locked($db, $id, $tokenHash, $claimHash, $deferred);
    });
    if ($out instanceof KvError) {
        throw $out;
    }
    return $out;
}

/** @return array<string,mixed>|KvError */
function kv_read_locked(PDO $db, string $id, string $tokenHash, ?string $claimHash, array &$deferred)
{
    $limits = kv_config()['limits'];
    $now = kv_now();
    $row = kv_load($db, $id, true);
    $rightToken = $row && hash_equals((string)$row['auth_hash'], $tokenHash);

    // Derselbe Browser fragt nach einem Verbindungsabbruch noch einmal.
    if ($rightToken && $row['state'] === 'read' && $row['ciphertext'] !== null && $claimHash !== null
        && $row['claim_hash'] !== null && hash_equals((string)$row['claim_hash'], $claimHash) && (int)$row['claim_until'] >= $now) {
        return ['ciphertext' => (string)$row['ciphertext'], 'readAt' => (int)$row['read_at']];
    }
    if (!$row || $row['state'] !== 'waiting' || $row['ciphertext'] === null) {
        return new KvError(410, 'gone', 'Diese Nachricht ist nicht mehr verfügbar.', ['status' => kv_public_state($row)]);
    }

    $email = (string)($row['notify_email'] ?? '');
    $purge = $now + (int)$limits['status_retention'];

    if (!$rightToken) {
        $failed = (int)$row['failed_attempts'] + 1;
        $left = max(0, (int)$limits['max_attempts'] - $failed);
        if ($left === 0) {
            $db->prepare("UPDATE kv_messages SET state = 'destroyed', ciphertext = NULL, notify_email = NULL, failed_attempts = ?, read_at = ?, purge_at = ? WHERE id = ?")
               ->execute([$failed, $now, $purge, $id]);
            if ($email !== '') {
                $deferred[] = static fn () => kv_notify_event($email, 'destroyed', $id, $now);
            }
            return new KvError(410, 'destroyed', 'Zu viele falsche Passwörter – die Nachricht wurde zur Sicherheit vernichtet.', ['status' => ['state' => 'destroyed']]);
        }
        $db->prepare('UPDATE kv_messages SET failed_attempts = ? WHERE id = ?')->execute([$failed, $id]);
        $msg = (int)$row['has_password'] === 1
            ? "Falsches Passwort. Noch {$left} " . ($left === 1 ? 'Versuch' : 'Versuche') . ', dann wird die Nachricht vernichtet.'
            : 'Dieser Link ist beschädigt.';
        return new KvError(403, 'wrong_password', $msg, ['attemptsLeft' => $left]);
    }

    $keep = $claimHash !== null;
    $upd = $db->prepare("UPDATE kv_messages SET state = 'read', ciphertext = ?, notify_email = NULL, read_at = ?, purge_at = ?, claim_hash = ?, claim_until = ?
                         WHERE id = ? AND state = 'waiting'");
    $upd->execute([$keep ? $row['ciphertext'] : null, $now, $purge, $claimHash, $keep ? $now + (int)$limits['claim_seconds'] : null, $id]);
    if ($email !== '') {
        $deferred[] = static fn () => kv_notify_event($email, 'read', $id, $now);
    }
    return ['ciphertext' => (string)$row['ciphertext'], 'readAt' => $now];
}

/** Der Empfänger-Browser hat die Nachricht entschlüsselt: Chiffretext jetzt endgültig löschen. @return array<string,mixed> */
function kv_action_ack(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'read');
    $body = kv_body(1024);
    $id = kv_message_id(kv_str($body, 'id', 64));
    $claimHash = kv_token_hash(kv_str($body, 'claim', 64));
    $db->prepare("UPDATE kv_messages SET ciphertext = NULL, claim_hash = NULL, claim_until = NULL WHERE id = ? AND state = 'read' AND claim_hash = ?")
       ->execute([$id, $claimHash]);
    return ['ok' => true];
}

/** @return array<string,mixed> */
function kv_sender_row(PDO $db): array
{
    $body = kv_body(1024);
    $id = kv_message_id(kv_str($body, 'id', 64));
    $hash = kv_token_hash(kv_str($body, 'statusToken', 64));
    $row = kv_load($db, $id);
    if (!$row) {
        return ['id' => $id, 'row' => null];
    }
    if (!hash_equals((string)$row['status_hash'], $hash)) {
        throw new KvError(403, 'forbidden', 'Dieser Status-Link ist ungültig.');
    }
    return ['id' => $id, 'row' => $row];
}

/** @param array<string,mixed> $row @return array<string,mixed> */
function kv_sender_state(array $row): array
{
    return array_merge(kv_public_state($row), [
        'createdAt'      => (int)$row['created_at'],
        'failedAttempts' => (int)$row['failed_attempts'],
        'notify'         => $row['notify_email'] !== null,
    ]);
}

/** @return array<string,mixed> */
function kv_action_status(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'status');
    $r = kv_sender_row($db);
    return $r['row'] ? kv_sender_state($r['row']) : ['state' => 'unknown'];
}

/** @return array<string,mixed> */
function kv_action_revoke(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'revoke');
    $r = kv_sender_row($db);
    if (!$r['row']) {
        return ['state' => 'unknown'];
    }
    $db->prepare("UPDATE kv_messages SET state = 'revoked', ciphertext = NULL, notify_email = NULL WHERE id = ? AND state = 'waiting'")
       ->execute([$r['id']]);
    return kv_sender_state(kv_load($db, $r['id']) ?? $r['row']);
}
