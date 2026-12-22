<?php
/*
 * Meldung „Dein Kuvert wurde geöffnet“ und Bestätigung der Adresse per Code. Mails enthalten nie den Inhalt der Nachricht.
 *
 * Ohne Bestätigung könnte jeder Mails an Fremde auslösen. Der Ablauf kommt ohne gespeicherte Adressen aus:
 *   1. mailcode:   Server schickt einen 6-stelligen Code und gibt dem Browser eine Signatur über Adresse + Code + Ablauf.
 *   2. mailverify: Browser schickt Code und Signatur zurück. Passt beides, bekommt er ein Token für diese Adresse.
 *   3. create:     Eine Adresse wird nur mit gültigem Token angenommen.
 * Transporte: smtp (eigener Mini-Client, SSL/STARTTLS + AUTH LOGIN), mail (PHP mail()), log (Datei, zum Testen).
 */
declare(strict_types=1);

function kv_mail_enabled(): bool
{
    $m = kv_config()['mail'];
    return !empty($m['enabled']) && (string)$m['from'] !== '';
}

const KV_CODE_SECONDS = 900;

function kv_mail_address(string $raw): string
{
    $email = trim($raw);
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new KvError(400, 'bad_email', 'Diese E-Mail-Adresse sieht nicht gültig aus.');
    }
    return $email;
}

/** Für Limits: Groß-/Kleinschreibung und „+Zusatz“ ergeben keine neue Adresse. */
function kv_mail_bucket(string $email): string
{
    [$local, $domain] = explode('@', strtolower($email), 2);
    return explode('+', $local, 2)[0] . '@' . $domain;
}

function kv_mail_signature(string $email, string $code, int $expires): string
{
    return kv_hmac('mail-code', strtolower($email) . '|' . $code . '|' . $expires);
}

function kv_mail_token(string $email, int $expires): string
{
    return $expires . '.' . kv_hmac('mail-token', strtolower($email) . '|' . $expires);
}

function kv_mail_token_valid(string $email, string $token): bool
{
    $expires = (int)explode('.', $token, 2)[0];
    return $expires >= kv_now() && hash_equals(kv_mail_token($email, $expires), $token);
}

function kv_require_mail(): void
{
    if (!kv_mail_enabled()) {
        throw new KvError(400, 'mail_disabled', 'E-Mail-Meldungen sind auf diesem Server nicht eingerichtet.');
    }
}

/** @return array<string,mixed> */
function kv_action_mailcode(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'mailcode');
    kv_require_mail();
    $email = kv_mail_address(kv_str(kv_body(1024), 'email', 254));
    $limits = kv_config()['limits'];
    $day = date('Y-m-d');
    if (kv_bump($db, kv_hmac('mail-address', kv_mail_bucket($email) . '|' . $day), 86400) > (int)$limits['mail_codes_per_address']) {
        throw new KvError(429, 'mail_limit', 'An diese Adresse wurden heute schon mehrere Codes geschickt. Bitte versuch es morgen wieder.');
    }
    if (kv_bump($db, kv_hmac('mail-all', $day), 86400) > (int)$limits['mail_codes_per_day']) {
        throw new KvError(429, 'mail_limit', 'Heute können keine weiteren Codes verschickt werden. Bitte versuch es morgen wieder.');
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expires = kv_now() + KV_CODE_SECONDS;
    $site = rtrim((string)kv_config()['site_url'], '/');
    try {
        kv_mail_send($email, "{$code} ist dein Kuvert-Code", "Hallo,\n\n"
            . "dein Code für E-Mail-Meldungen von Kuvert lautet:\n\n    {$code}\n\n"
            . "Gib ihn in der App ein, in der du ihn angefordert hast. Er gilt 15 Minuten.\n\n"
            . "Du hast nichts angefordert? Dann hat sich wohl jemand vertippt. Ignorier diese Mail einfach,\n"
            . "ohne den Code passiert nichts, und deine Adresse wird nicht gespeichert.\n\n— Kuvert · {$site}\n");
    } catch (Throwable $e) {
        error_log('[kuvert] mailcode: ' . $e->getMessage());
        throw new KvError(503, 'mail_unavailable', 'Der Code konnte gerade nicht verschickt werden. Prüfe die Adresse oder versuch es später noch einmal.');
    }
    return ['expires' => $expires, 'signature' => kv_mail_signature($email, $code, $expires)];
}

/** @return array<string,mixed> */
function kv_action_mailverify(PDO $db, array &$deferred): array
{
    kv_rate_limit($db, 'mailverify');
    kv_require_mail();
    $body = kv_body(1024);
    $email = kv_mail_address(kv_str($body, 'email', 254));
    $code = kv_str($body, 'code', 6);
    $signature = kv_hex64(kv_str($body, 'signature', 64));
    $expires = (int)($body['expires'] ?? 0);
    if ($expires < kv_now() || $expires > kv_now() + KV_CODE_SECONDS) {
        throw new KvError(410, 'code_expired', 'Der Code ist abgelaufen. Bitte fordere einen neuen an.');
    }
    // Gezählt wird pro Adresse und Ablaufzeit, nicht pro Signatur: Die darf der Aufrufer frei wählen.
    if (kv_bump($db, kv_hmac('mail-try', strtolower($email) . '|' . $expires), KV_CODE_SECONDS) > 5) {
        throw new KvError(410, 'code_expired', 'Zu viele falsche Eingaben. Bitte fordere einen neuen Code an.');
    }
    if (!hash_equals(kv_mail_signature($email, $code, $expires), $signature)) {
        throw new KvError(403, 'code_wrong', 'Der Code stimmt nicht. Bitte prüfe ihn noch einmal.');
    }
    return ['token' => kv_mail_token($email, kv_now() + (int)kv_config()['limits']['mail_token_days'] * 86400)];
}

function kv_notify_event(string $to, string $event, string $id, int $when): void
{
    if (!kv_mail_enabled() || $to === '') {
        return;
    }
    $time = date('d.m.Y \u\m H:i \U\h\r', $when);
    $ref = substr($id, 0, 6);
    $site = rtrim((string)kv_config()['site_url'], '/');
    if ($event === 'read') {
        $subject = 'Dein Kuvert wurde geöffnet';
        $body = "Hallo,\n\n"
            . "dein Kuvert (Kennung {$ref}…) wurde am {$time} geöffnet.\n"
            . "Die Nachricht ist jetzt vom Server gelöscht und kann nicht noch einmal gelesen werden.\n\n"
            . "Wenn die Empfängerin oder der Empfänger sagt, sie oder er hat nichts geöffnet,\n"
            . "hat jemand anderes den Link benutzt. Dann solltest du das Geheimnis (z. B. das Passwort) ändern.\n\n";
    } elseif ($event === 'destroyed') {
        $subject = 'Dein Kuvert wurde vernichtet';
        $body = "Hallo,\n\n"
            . "für dein Kuvert (Kennung {$ref}…) wurde am {$time} mehrfach ein falsches Passwort eingegeben.\n"
            . "Zur Sicherheit wurde die Nachricht gelöscht, ohne dass sie gelesen wurde.\n\n"
            . "Falls das nicht die richtige Person war, hat jemand anderes den Link. Schick bei Bedarf ein neues Kuvert.\n\n";
    } else {
        return;
    }
    $body .= "Diese Mail wurde einmalig verschickt, weil beim Erstellen eine Benachrichtigung gewünscht war.\n"
        . "Deine E-Mail-Adresse ist damit vom Server gelöscht.\n\n— Kuvert · {$site}\n";
    kv_mail_send($to, $subject, $body);
}

function kv_mail_send(string $to, string $subject, string $body): void
{
    $m = kv_config()['mail'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
        throw new RuntimeException('invalid recipient');
    }
    $from = (string)$m['from'];
    $fromName = (string)$m['from_name'];
    $transport = (string)$m['transport'];
    $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $encName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);

    $headers = [
        'Date: ' . date('r'),
        "From: {$encName} <{$from}>",
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    $encodedBody = rtrim(chunk_split(base64_encode($body), 76, "\r\n"));

    if ($transport === 'log') {
        $line = date('c') . "\tTo: {$to}\tSubject: {$subject}" . "\n" . $body . "\n---\n";
        file_put_contents(dirname(__DIR__) . '/_data/mail.log', $line, FILE_APPEND | LOCK_EX);
        return;
    }
    if ($transport === 'mail') {
        if (!mail($to, $encSubject, $encodedBody, implode("\r\n", $headers), '-f' . $from)) {
            throw new RuntimeException('mail() failed');
        }
        return;
    }
    $all = array_merge($headers, ["To: <{$to}>", "Subject: {$encSubject}"]);
    kv_smtp_send($m['smtp'], $from, $to, implode("\r\n", $all) . "\r\n\r\n" . $encodedBody . "\r\n");
}

/** @param array<string,mixed> $c */
function kv_smtp_send(array $c, string $from, string $to, string $data): void
{
    $host = (string)$c['host'];
    $port = (int)$c['port'];
    $secure = (string)($c['secure'] ?? 'ssl');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("smtp connect: {$errstr} ({$errno})");
    }
    stream_set_timeout($fp, 15);

    $expect = static function (array $codes) use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 2048)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('smtp: ' . trim($resp));
        }
        return $resp;
    };
    $send = static function (string $line) use ($fp): void {
        fwrite($fp, $line . "\r\n");
    };

    try {
        $expect([220]);
        $ehlo = 'kuvert.' . (substr(strrchr($from, '@') ?: '@localhost', 1));
        $send("EHLO {$ehlo}");
        $expect([250]);
        if ($secure === 'tls') {
            $send('STARTTLS');
            $expect([220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('smtp: starttls failed');
            }
            $send("EHLO {$ehlo}");
            $expect([250]);
        }
        if ((string)$c['user'] !== '') {
            $send('AUTH LOGIN');
            $expect([334]);
            $send(base64_encode((string)$c['user']));
            $expect([334]);
            $send(base64_encode((string)$c['pass']));
            $expect([235]);
        }
        $send("MAIL FROM:<{$from}>");
        $expect([250]);
        $send("RCPT TO:<{$to}>");
        $expect([250, 251]);
        $send('DATA');
        $expect([354]);
        // Dot-Stuffing: Zeilen, die mit "." beginnen, verdoppeln.
        $payload = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $data));
        fwrite($fp, $payload);
        $send('.');
        $expect([250]);
        $send('QUIT');
    } finally {
        fclose($fp);
    }
}
