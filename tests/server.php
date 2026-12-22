<?php
// Prüft, was sich über die API schlecht testen lässt: Umbau älterer Tabellen, Aufräumen, IPv6, Meldungen für alte Kuverts.
// Läuft gegen die Test-Datenbank aus tests/run.sh (KUVERT_CONFIG) und legt deren Nachrichten-Tabelle neu an.
declare(strict_types=1);
if (!str_contains((string)getenv('KUVERT_CONFIG'), 'tests/.tmp/')) {
    fwrite(STDERR, "Nur über tests/run.sh starten.\n");
    exit(1);
}
require dirname(__DIR__) . '/api/_lib/bootstrap.php';

function check(bool $ok, string $what): void
{
    echo ($ok ? 'ok   ' : 'FEHLER ') . $what . "\n";
    if (!$ok) {
        exit(1);
    }
}

// Tabelle wie in Version 1 anlegen und umbauen lassen
$db = kv_db();
$db->exec('DROP TABLE kv_messages');
$int = kv_is_sqlite($db) ? 'INTEGER' : 'INT UNSIGNED';
$db->exec("CREATE TABLE kv_messages (id VARCHAR(32) NOT NULL PRIMARY KEY, ciphertext TEXT NULL, auth_hash CHAR(64) NOT NULL,
    status_hash CHAR(64) NOT NULL, has_password INT NOT NULL DEFAULT 0, state VARCHAR(12) NOT NULL, failed_attempts INT NOT NULL DEFAULT 0,
    notify_email VARCHAR(254) NULL, license_hash CHAR(64) NOT NULL, created_at $int NOT NULL, expires_at $int NOT NULL, read_at $int NULL, purge_at $int NOT NULL)");
$now = kv_now();
$token = random_bytes(32);
$insert = static function (string $id, string $state, int $expires, ?string $mail = null) use ($db, $now, $token): void {
    $db->prepare('INSERT INTO kv_messages (id, ciphertext, auth_hash, status_hash, state, notify_email, license_hash, created_at, expires_at, purge_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$id, 'abc', hash('sha256', $token), '', $state, $mail, '', $now, $expires, $now + 99999]);
};
$get = static fn (string $id): array => $db->query("SELECT * FROM kv_messages WHERE id = '$id'")->fetch();
$old = str_repeat('a', 22);
$insert($old, 'waiting', $now + 500, 'alt@example.test');
kv_migrate($db);
kv_migrate($db);   // zweimal schadet nicht
check(array_key_exists('claim_hash', $get($old)) && $get($old)['ciphertext'] === 'abc', 'alte Tabelle umgebaut, Kuvert erhalten');

// Kuvert von vor der Umstellung: versprochene Mail kommt noch, Adresse ist danach weg
$deferred = [];
$claim = hash('sha256', 'claim');
$r = kv_tx($db, static function () use ($db, $old, $token, $claim, &$deferred) { return kv_read_locked($db, $old, hash('sha256', $token), $claim, $deferred); });
check(is_array($r) && $r['ciphertext'] === 'abc' && count($deferred) === 1, 'altes Kuvert lesbar, Meldung vorgemerkt');
$deferred[0]();
check(str_contains((string)file_get_contents(dirname(__DIR__) . '/api/_data/mail.log'), 'alt@example.test') && $get($old)['notify_email'] === null, 'Meldung verschickt, Adresse gelöscht');

// Aufräumen
kv_maintain($db);
check($get($old)['ciphertext'] === 'abc', 'Reserve bleibt innerhalb der Frist');
$db->exec("UPDATE kv_messages SET claim_until = " . ($now - 1));
$insert(str_repeat('b', 22), 'waiting', $now - 1, 'x@example.test');
kv_maintain($db);
$b = $get(str_repeat('b', 22));
check($get($old)['ciphertext'] === null && $get($old)['claim_hash'] === null, 'Reserve nach der Frist gelöscht');
check($b['state'] === 'expired' && $b['ciphertext'] === null && $b['notify_email'] === null, 'Abgelaufenes gelöscht');

// IPv6: ein Anschluss zählt als einer
$net = static function (string $ip): string { $_SERVER['REMOTE_ADDR'] = $ip; return kv_client_net(); };
check($net('2001:db8:1:2::1') === $net('2001:db8:1:2:ffff::9') && $net('2001:db8:1:2::1') !== $net('2001:db8:1:3::1'), 'IPv6 je /64-Netz');
check($net('::ffff:192.0.2.7') === '192.0.2.7' && $net('192.0.2.7') === '192.0.2.7', 'IPv4 unverändert');
$db->exec('DROP TABLE kv_messages');
foreach (glob(dirname(__DIR__) . '/api/_data/.schema-v*') ?: [] as $f) {
    unlink($f);
}
