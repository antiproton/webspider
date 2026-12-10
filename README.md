# PHP WebSpider – Web Crawler & Media Finder

Open-source, self-hosted PHP web crawler for discovering images, MP4 videos and downloadable files on authorized websites. Uses MySQL/MariaDB and a browser-based administration interface.

[English](#english) · [Deutsch](#deutsch) · [Changelog](CHANGELOG.md) · [MIT License](LICENSE)

## English

### Features

- Manage seed URLs and crawl linked HTML pages.
- Discover images, MP4 videos and files such as PDF and ZIP.
- Store discovered media and page metadata in MySQL.
- Browser-based administration, crawl progress and individual downloads.
- Configurable crawl depth, request delay and download limits.

### Version 1.2.14

Includes keyword search, search-run filtering, image previews, individual and ZIP batch downloads, pagination, sorting, file-size and image-resolution measurement, and grouped media controls. Local functionality tested with XAMPP/PHP 8.0.28; comprehensive security and integration testing remains outstanding. Intended for local or trusted private use, not unrestricted public deployment.

### Installation

Requirements: PHP 8.0 compatibility target (use a currently supported PHP version), MySQL or MariaDB, PHP PDO MySQL, cURL, DOM, mbstring and zip for ZIP downloads. XAMPP on Windows is the local development environment.

1. Clone the repository: `git clone https://github.com/antiproton/webspider.git`.
2. Place the project in your local web server directory (e.g. `C:\xampp\htdocs\webspider`).
3. Start Apache and MySQL, then import `schema.sql` using phpMyAdmin.
4. Copy `config.example.php` to `config.php`, adjust database credentials and set a strong administrator password.
5. Open http://localhost/webspider/ and sign in.
6. Add an authorized seed URL and start a crawl.

For an existing database, back up first and apply migration_1_2_2.sql and migration_1_2_11.sql if their changes are not already present. The latter uses MariaDB ADD COLUMN IF NOT EXISTS syntax; on MySQL add the missing columns individually. Fresh installations only need schema.sql.

### Responsible use and security

Crawl only websites you own or have permission to access. Respect copyright, site terms, robots.txt and rate limits. Do not circumvent access restrictions. Keep configuration and downloaded files outside the public web root or deny direct HTTP access. Review security before internet-facing deployment. This project is under active development.

## Deutsch

PHP WebSpider ist ein selbst gehosteter Webcrawler zur Suche nach Bildern, MP4-Videos und Dateien auf freigegebenen Webseiten. Gefundene Medien und Webseiten werden in einer MySQL-/MariaDB-Datenbank gespeichert.

### Installation unter XAMPP

1. Repository klonen und im Verzeichnis `C:\xampp\htdocs\webspider` ablegen.
2. Apache und MySQL starten.
3. `schema.sql` in phpMyAdmin importieren.
4. `config.example.php` nach `config.php` kopieren, Zugangsdaten anpassen und ein sicheres Administratorpasswort vergeben.
5. http://localhost/webspider/ öffnen, anmelden und eine freigegebene Startadresse hinzufügen.

Version 1.2.14 enthält Suchwortfilter, Bildvorschau, ZIP-Mehrfachdownloads, Seitennavigation, Sortierung, Dateigrößen- und Auflösungsermittlung sowie gruppierte Bedienelemente. Lokale Funktionen wurden unter XAMPP/PHP 8.0.28 getestet; eine vollständige Sicherheits- und Integrationsprüfung steht aus. Nur für lokale oder vertrauenswürdige private Nutzung vorgesehen. Für ZIP muss die PHP-Erweiterung zip aktiv sein. Bei bestehenden Datenbanken vor Migrationen eine Sicherung erstellen und fehlende Änderungen aus migration_1_2_2.sql und migration_1_2_11.sql übernehmen (letztere verwendet MariaDB-Syntax).

Nur eigene oder ausdrücklich freigegebene Webseiten durchsuchen. Urheberrechte, Zugriffsbeschränkungen und Serverlast beachten. Vor öffentlicher Bereitstellung die Konfiguration und Downloadverzeichnisse absichern.

## Author / Autor

ChatGPT / Dr. R. Urban.

Copyright (c) 2026 Dr. R. Urban. Licensed under the [MIT License](LICENSE).
