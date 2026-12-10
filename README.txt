WEBSPIDER – erste Version (PHP 8.x, MySQL/MariaDB, cURL, DOM)

WICHTIG:
- Diese Version crawlt NICHT das gesamte Internet. Sie beginnt bei von dir eingetragenen öffentlichen Startadressen.
- Sie folgt Links nur innerhalb derselben Domain, begrenzt die Tiefe und Seitenzahl und prüft robots.txt.
- MP4-Dateien werden nur gefunden, wenn sie als verlinkte .mp4-Datei in HTML auftauchen. Streaming-Manifeste (HLS/DASH), Login-Bereiche und versteckte Player-Quellen werden nicht durchsucht.
- Lade nur Dateien herunter, für die du die nötigen Rechte bzw. eine Nutzungserlaubnis hast.
- Bitte keine Webseiten mit hoher Last crawlen. Beachte Nutzungsbedingungen und robots.txt.

INSTALLATION IN XAMPP:
1. ZIP nach C:\xampp\htdocs\webspider entpacken.
2. Apache und MySQL im XAMPP Control Panel starten.
3. phpMyAdmin öffnen: http://localhost/phpmyadmin
4. schema.sql importieren.
5. config.example.php nach config.php kopieren und Datenbankzugang sowie Admin-Passwort setzen.
6. In XAMPP prüfen, dass PHP-Erweiterungen curl, dom und pdo_mysql aktiviert sind.
7. http://localhost/webspider/ öffnen und anmelden.
8. Eine Startadresse hinzufügen.
9. Windows-Eingabeaufforderung öffnen:
   cd C:\xampp\htdocs\webspider
   C:\xampp\php\php.exe crawler.php

INSTALLATION AUF WEBSPACE:
- Prüfe beim Provider PHP 8.x, MySQL/MariaDB, PDO MySQL, cURL und DOM.
- Lege Datenbank und Benutzer im Hosting-Panel an und importiere schema.sql (ggf. CREATE DATABASE/USE-Zeilen entfernen, wenn der Provider das verbietet).
- Dateien hochladen, config.php anlegen und Zugangsdaten eintragen.
- Wenn möglich, config.php, downloads/ und data/ außerhalb des öffentlichen Webroots speichern.
- Andernfalls Zugriff auf sensible Dateien/Ordner serverseitig sperren; .htaccess ist für Apache enthalten, nicht für Nginx.
- Crawler über einen Cronjob ausführen, z.B. php /pfad/zum/webspider/crawler.php
- Falls kein CLI-/Cron-Zugriff besteht, muss eine sichere, zeitbegrenzte Jobsteuerung ergänzt werden. Nicht einfach den ganzen Crawl per Browser starten.

SICHERHEIT:
- Vor produktivem Betrieb zusätzlich HTTPS aktivieren, ein starkes Admin-Passwort setzen und downloads/ gegen direkte Ausführung absichern.
- Die SSRF-Prüfung blockiert private/reservierte IPs und Redirects. Für hochsicheren Betrieb sollte DNS-Rebinding-Schutz auf Netzwerk-/Firewall-Ebene ergänzt werden.
- Crawler ist bewusst auf Seed-Host begrenzt. Keine beliebigen externen Domains als Link-Follow-Ziele.
