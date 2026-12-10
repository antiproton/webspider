<?php
declare(strict_types=1);

/*
 * PHP WebSpider – Beispielkonfiguration
 * Datei: config.example.php
 * Version: 1.1.0
 * Erstellt: 10.12.2026
 * Geändert: 10.12.2026
 * Autoren: ChatGPT / Dr. R. Urban
 * Copyright (c) 2026 Dr. R. Urban
 * SPDX-License-Identifier: MIT
 *
 * Änderungshistorie:
 * 1.0.0 – Erstfassung.
 * 1.1.0 – Abgleich mit WebSpider 1.2.11.
 *
 * Als config.php kopieren und Zugangsdaten anpassen.
 * Bestehende config.php nicht ungeprüft überschreiben.
 * Im Produktivbetrieb Konfiguration, data/ und downloads/
 * außerhalb des öffentlichen Webverzeichnisses ablegen
 * oder direkten HTTP-Zugriff zuverlässig sperren.
 */
return [
    // Datenbank (lokale XAMPP-Standardwerte).
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=webspider;charset=utf8mb4',
        'user' => 'root',
        'password' => '',
    ],

    // Vor Inbetriebnahme durch ein eigenes sicheres Passwort ersetzen.
    'admin_password' => 'CHANGE-THIS-TO-A-LONG-RANDOM-PASSWORD',

    // Identifikation des Crawlers.
    'user_agent' => 'WebSpider/1.2.11 (+https://github.com/antiproton/webspider)',

    // Standardwerte für Suchläufe.
    'max_pages_per_run' => 30,
    'request_timeout' => 15,
    'delay_ms' => 3000,
    'max_depth' => 2,

    // Downloadgrenzen: Bytes und Sekunden.
    'max_download_bytes' => 250 * 1024 * 1024,
    'download_timeout' => 300,
    'download_dir' => __DIR__ . '/downloads',

    'allowed_extensions' => ['jpg','jpeg','png','gif','webp','avif','pdf','txt','zip','mp4'],

    // Ausgeschlossene Domains einschließlich ihrer Subdomains.
    'excluded_domains' => [
        'facebook.com',
        'instagram.com',
        'linkedin.com',
        'youtube.com',
        'discord.com',
    ],

    // robots.txt, Suchbegriffe, automatische Größen- und
    // Auflösungsermittlung werden über die Weboberfläche eingestellt.
    // Auflösungsfilter sind Anzeigefilter; keine Konfigurationsschlüssel.
];
