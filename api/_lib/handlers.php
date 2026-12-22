<?php
/*
 * API-Aktionen. Aufruf: api/index.php?a=<aktion>
 *
 *   GET  config   öffentliche Einstellungen für die Pro-Seite
 *   POST license  {key, activationId?, label?}                 Lizenz prüfen bzw. Gerät freischalten
 *   POST deactivate {key, activationId}                         Gerät wieder freigeben
 *   POST create   {ciphertext, authHash, statusHash, hasPassword, ttl}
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
        'license' => ['POST', 'kv_action_license'],
        'deactivate' => ['POST', 'kv_action_deactivate'],
        'inquiry' => ['POST', 'kv_action_inquiry'],
        'create'  => ['POST', 'kv_action_create'],
        'peek'    => ['POST', 'kv_action_peek'],
        'read'    => ['POST', 'kv_action_read'],
        'ack'     => ['POST', 'kv_action_ack'],
        'status'  => ['POST', 'kv_action_status'],
        'revoke'  => ['POST', 'kv_action_revoke'],
    ];
}

/** @return array<string,mixed> */
function kv_action_config(PDO $db, array &$deferred): array
{
    $c = kv_config();
    return [
        'version'         => 1,
        'launched'        => (bool)$c['pro_launched'],
        'buyUrl'          => (string)$c['buy_url'],
        'manageUrl'       => (string)$c['manage_url'],
        'priceLabel'      => (string)$c['price_label'],
        'mail'            => false,   // E-Mail-Meldung abgeschaltet (ließ sich für Mails an Fremde missbrauchen)
        'maxMessageChars' => (int)$c['limits']['max_message_chars'],
        'ttlOptions'      => array_values(array_map('intval', $c['limits']['ttl_options'])),
        'defaultTtl'      => (int)$c['limits']['default_ttl'],
        'maxAttempts'     => (int)$c['limits']['max_attempts'],
    ];
}

/** @return array<string,mixed> */
function kv_action_license(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'license');
    $body = kv_body(2048);
    $key = kv_str($body, 'key', 256);
    $activationId = kv_str($body, 'activationId', 64);
    if ($activationId !== '') {
        // Bereits freigeschaltetes Gerät: nur prüfen.
        $lic = kv_license_check($db, $key, $activationId);
        return ['valid' => true, 'display' => $lic['display'], 'validUntil' => $lic['valid_until'], 'activationId' => $activationId];
    }
    $act = kv_license_activate($db, $key, kv_str($body, 'label', 200));
    return ['valid' => true, 'display' => $act['display'], 'validUntil' => $act['valid_until'], 'activationId' => $act['activation_id']];
}

/** @return array<string,mixed> */
function kv_action_deactivate(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'license');
    $body = kv_body(2048);
    kv_license_deactivate($db, kv_str($body, 'key', 256), kv_str($body, 'activationId', 64));
    return ['ok' => true];
}

/** @return array<string,mixed> */
function kv_action_create(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'create');
    $c = kv_config();
    $maxCt = kv_max_ciphertext_len();
    $body = kv_body($maxCt + 4096);

    // Einmal-Kuverts sind kostenlos: kein Lizenzschlüssel nötig.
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
        null, '', $now, $expires,   // notify_email und license_hash: nicht mehr gebraucht
        $expires + (int)$c['limits']['status_retention'],
    ]);

    return ['id' => $id, 'createdAt' => $now, 'expiresAt' => $expires, 'notify' => false];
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

    $email = (string)($row['notify_email'] ?? '');   // nur noch bei Kuverts von vor dem 22.12.2026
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

/**
 * Anfrage für Kuvert Teams (Formular auf teams.html). Wird per Mail an contact_email geschickt.
 * @return array<string,mixed>
 */
function kv_action_inquiry(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'inquiry');
    $body = kv_body(8192);
    // Honigtopf-Feld: für Menschen unsichtbar. Ist es ausgefüllt, war es ein Bot → so tun, als hätte es geklappt.
    if (trim(kv_str($body, 'website', 200)) !== '') {
        return ['ok' => true];
    }
    $clean = static fn (string $v): string => trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
    $name = $clean(kv_str($body, 'name', 120));
    $company = $clean(kv_str($body, 'company', 160));
    $email = trim(kv_str($body, 'email', 254));
    $size = $clean(kv_str($body, 'size', 40));
    $message = trim(str_replace("\r", '', kv_str($body, 'message', 4000)));
    if ($name === '' || $company === '' || $size === '') {
        throw new KvError(400, 'missing_fields', 'Bitte Name, Unternehmen und Teamgröße angeben.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new KvError(400, 'bad_email', 'Diese E-Mail-Adresse sieht nicht gültig aus.');
    }
    if (empty($body['privacy'])) {
        throw new KvError(400, 'privacy_required', 'Bitte stimme der Verarbeitung deiner Angaben zu.');
    }
    $c = kv_config();
    $to = (string)($c['contact_email'] ?: $c['mail']['from']);
    if (!kv_mail_enabled() || $to === '') {
        throw new KvError(503, 'mail_unavailable', 'Das Formular ist gerade nicht erreichbar.', ['fallback' => true]);
    }
    $text = "Neue Anfrage für Kuvert Teams\n\n"
        . "Name:         {$name}\n"
        . "Unternehmen:  {$company}\n"
        . "E-Mail:       {$email}\n"
        . "Teamgröße:    {$size}\n\n"
        . "Nachricht:\n" . ($message !== '' ? $message : '(keine)') . "\n\n"
        . '— gesendet über ' . rtrim((string)$c['site_url'], '/') . '/teams.html am ' . date('d.m.Y \u\m H:i') . " Uhr\n"
        . "Antworten an diese Mail gehen direkt an {$email}.\n";
    try {
        kv_mail_send($to, "Kuvert Teams – Anfrage von {$company}", $text, $email);
    } catch (Throwable $e) {
        error_log('[kuvert] inquiry mail: ' . $e->getMessage());
        throw new KvError(503, 'mail_unavailable', 'Die Anfrage konnte gerade nicht verschickt werden.', ['fallback' => true]);
    }
    return ['ok' => true];
}

