<?php
/*
 * Einmal-Kuverts – Server-Konfiguration
 *
 * Kopiere diese Datei nach  api/config.php  ODER (sicherer) eine Ebene ÜBER
 * den Web-Ordner als  kuvert-config.php  und trage deine Werte ein.
 * Gesucht wird in dieser Reihenfolge:
 *   1. Pfad aus der Umgebungsvariable KUVERT_CONFIG
 *   2. <Ordner über der Website>/kuvert-config.php
 *   3. api/config.php
 *
 * Nicht gesetzte Werte fallen auf die Standardwerte in api/_lib/bootstrap.php zurück.
 */
return [

    // Lange Zufallszeichenkette (mind. 32 Zeichen). Wird für die Hashes der
    // IP-Adressen genutzt (Schutz vor Missbrauch). Einmal setzen, geheim halten.
    // Erzeugen z. B. mit:  openssl rand -hex 32
    'secret' => 'HIER-EINE-LANGE-ZUFALLSZEICHENKETTE-EINTRAGEN',

    // Öffentliche Adresse der Seite (ohne abschließenden Slash).
    'site_url' => 'https://kuvert.net',

    // Datenbank.
    // Strato: MySQL-Datenbank im Kundenmenü anlegen und die Daten hier eintragen.
    //   'dsn'  => 'mysql:host=rdbms.strato.de;dbname=DBxxxxxxx;charset=utf8mb4',
    //   'user' => 'Uxxxxxxx',
    //   'pass' => '…',
    // Ohne Angabe wird eine SQLite-Datei in api/_data/ verwendet (gut für lokal).
    'db' => [
        // 'dsn'  => 'mysql:host=rdbms.strato.de;dbname=DBxxxxxxx;charset=utf8mb4',
        // 'user' => 'Uxxxxxxx',
        // 'pass' => '',
    ],

    // E-Mail-Meldung „Dein Kuvert wurde geöffnet“ (nur an Adressen, die per Code bestätigt wurden).
    // transport: 'smtp' (Strato: smtp.strato.de:465 ssl), 'mail' (PHP mail()), 'log' (schreibt nur api/_data/mail.log, zum Testen)
    'mail' => [
        'enabled'   => false,
        'transport' => 'smtp',
        'from'      => 'kuvert@kuvert.net',
        'from_name' => 'Kuvert',
        'smtp' => ['host' => 'smtp.strato.de', 'port' => 465, 'secure' => 'ssl', 'user' => 'kuvert@kuvert.net', 'pass' => ''],
    ],

    // Grenzen (optional anpassen).
    // 'limits' => [
    //     'max_message_chars'         => 20000,
    //     'ttl_options'               => [3600, 86400, 604800, 2592000],
    //     'default_ttl'               => 86400,
    //     'max_attempts'              => 5,
    //     'daily_creates_per_ip'      => 50,
    //     'status_retention'          => 604800,
    //     'claim_seconds'             => 600,
    // ],
];
