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

### Development preview

The [feature/keyword-search branch](https://github.com/antiproton/webspider/tree/feature/keyword-search) contains experimental keyword search, search-run filtering, image previews, batch downloads, pagination, sorting, file-size measurement and image-resolution filters. These features are not all release-tested.

### Installation

Requirements: PHP 8.3 recommended, MySQL or MariaDB, PHP PDO MySQL, cURL, DOM and mbstring. XAMPP on Windows is the local development environment.

1. Clone the repository: `git clone https://github.com/antiproton/webspider.git`.
2. Place the project in your local web server directory (e.g. `C:\xampp\htdocs\webspider`).
3. Start Apache and MySQL, then import `schema.sql` using phpMyAdmin.
4. Copy `config.example.php` to `config.php`, adjust database credentials and set a strong administrator password.
5. Open http://localhost/webspider/ and sign in.
6. Add an authorized seed URL and start a crawl.

For an existing database, use the migration files appropriate to the checked-out branch. Back up the database first.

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

Der Entwicklungsbranch enthält zusätzlich Suchwortfilter, Bildvorschau, Mehrfachdownloads, Seitennavigation, Sortierung, Dateigrößen- und Auflösungsermittlung. Nicht alle Funktionen sind abschließend getestet. Bei bestehenden Datenbanken vor Migrationen eine Sicherung erstellen.

Nur eigene oder ausdrücklich freigegebene Webseiten durchsuchen. Urheberrechte, Zugriffsbeschränkungen und Serverlast beachten. Vor öffentlicher Bereitstellung die Konfiguration und Downloadverzeichnisse absichern.

## Author / Autor

Dr. R. Urban — development assistance by ChatGPT.

Copyright (c) 2026 Dr. R. Urban. Licensed under the [MIT License](LICENSE).
