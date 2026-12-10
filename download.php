<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        download.php
 * Beschreibung: Speicherschonender Download gefundener Medien
 *
 * Erstellt am:  10.12.2026
 * Geändert am:  10.12.2026
 * Version:      1.1.0
 * Ersteller:    ChatGPT / Dr. R. Urban
 * Copyright:    (c) 2026 Dr. R. Urban
 * Lizenz:       MIT
 *
 * SPDX-License-Identifier: MIT
 *
 * Repository:
 * https://github.com/antiproton/webspider
 *
 * Voraussetzungen:
 * PHP 8.3, PDO, MySQL, cURL
 *
 * ============================================================
 * Änderungshistorie:
 *
 * 1.0.0 - 10.12.2026
 *         Ersterstellung
 *
 * 1.1.0 - 10.12.2026
 *         Streaming-Download mittels cURL
 *         Unterstützung großer Dateien
 *         Temporäre Download-Dateien
 *         Dateigrößenüberwachung
 *         Wiederverwendung vorhandener Dateien
 *         Dateisperren
 *         Erweiterte Sicherheitsprüfung
 *         Verbesserte Fehlerbehandlung
 *
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

start_session();
require_login();

// Andere Browseranfragen während des Downloads ermöglichen.
session_write_close();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');


/* ============================================================
 * 1. Download-ID überprüfen
 * ============================================================ */

$id = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$id || $id < 1) {

    http_response_code(400);

    exit('Ungültige Download-ID.');
}


/* ============================================================
 * 2. Hilfsfunktion: Streaming-Download
 * ============================================================ */

function stream_media_download(
    string $url,
    string $target,
    int $maxBytes,
    int $timeout,
    string $userAgent
): int {

    $url = normalize_url($url);

    if (!$url) {

        throw new RuntimeException(
            'Ungültige Download-Adresse.'
        );
    }

    $host = strtolower(
        (string) parse_url($url, PHP_URL_HOST)
    );

    $scheme = strtolower(
        (string) parse_url($url, PHP_URL_SCHEME)
    );

    $port = $scheme === 'https' ? 443 : 80;


    /* --------------------------------------------------------
     * Öffentliche IP-Adresse ermitteln
     * -------------------------------------------------------- */

    $ip = resolve_public_host($host);

    if (
        !is_string($ip) ||
        !filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4
        ) ||
        !is_public_ip($ip)
    ) {

        throw new RuntimeException(
            'Nicht erlaubte Zieladresse.'
        );
    }


    /* --------------------------------------------------------
     * Temporäre Datei öffnen
     * -------------------------------------------------------- */

    $file = fopen($target, 'xb');

    if ($file === false) {

        throw new RuntimeException(
            'Temporäre Datei konnte nicht geöffnet werden.'
        );
    }

    $curl = null;

    $bytes = 0;
    $tooLarge = false;
    $writeError = false;
    $success = false;

    try {

        $curl = curl_init($url);

        if ($curl === false) {

            throw new RuntimeException(
                'cURL konnte nicht initialisiert werden.'
            );
        }


        /* ----------------------------------------------------
         * HTTP- und Sicherheitseinstellungen
         * ---------------------------------------------------- */

        $options = [

            CURLOPT_RETURNTRANSFER => false,

            CURLOPT_HEADER => false,

            CURLOPT_FOLLOWLOCATION => false,

            CURLOPT_MAXREDIRS => 0,

            CURLOPT_PROTOCOLS =>
                CURLPROTO_HTTP | CURLPROTO_HTTPS,

            CURLOPT_CONNECTTIMEOUT => 15,

            CURLOPT_TIMEOUT => $timeout,

            CURLOPT_LOW_SPEED_LIMIT => 1024,

            CURLOPT_LOW_SPEED_TIME => 30,

            CURLOPT_USERAGENT => $userAgent,

            CURLOPT_SSL_VERIFYPEER => true,

            CURLOPT_SSL_VERIFYHOST => 2,

            CURLOPT_PROXY => '',

            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,

            CURLOPT_RESOLVE => [
                $host . ':' . $port . ':' . $ip
            ],

            CURLOPT_MAXFILESIZE => $maxBytes,

            CURLOPT_HTTPHEADER => [
                'Accept: */*',
                'Accept-Encoding: identity'
            ],


            /* ------------------------------------------------
             * Empfangene Daten direkt speichern
             * ------------------------------------------------ */

            CURLOPT_WRITEFUNCTION =>

                static function (
                    $handle,
                    string $data
                ) use (
                    $file,
                    $maxBytes,
                    &$bytes,
                    &$tooLarge,
                    &$writeError
                ): int {

                    $length = strlen($data);

                    if ($length > $maxBytes - $bytes) {

                        $tooLarge = true;

                        return 0;
                    }

                    $written = fwrite($file, $data);

                    if (
                        $written === false ||
                        $written !== $length
                    ) {

                        $writeError = true;

                        return 0;
                    }

                    $bytes += $written;

                    return $written;
                }

        ];

        if (!curl_setopt_array($curl, $options)) {

            throw new RuntimeException(
                'cURL-Konfiguration fehlgeschlagen.'
            );
        }


        /* ----------------------------------------------------
         * Download ausführen
         * ---------------------------------------------------- */

        $result = curl_exec($curl);

        $curlError = curl_error($curl);

        $curlErrno = curl_errno($curl);

        $httpStatus = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        $primaryIp = (string) curl_getinfo(
            $curl,
            CURLINFO_PRIMARY_IP
        );

        $expectedSize = curl_getinfo(
            $curl,
            CURLINFO_CONTENT_LENGTH_DOWNLOAD
        );


        /* ----------------------------------------------------
         * Download überprüfen
         * ---------------------------------------------------- */

        if (
            $tooLarge ||
            $curlErrno === CURLE_FILESIZE_EXCEEDED
        ) {

            throw new RuntimeException(
                'Maximale Downloadgröße überschritten.'
            );
        }

        if ($writeError) {

            throw new RuntimeException(
                'Fehler beim Schreiben der Datei.'
            );
        }

        if ($result === false) {

            throw new RuntimeException(
                'Übertragungsfehler: ' . $curlError
            );
        }

        if (
            $primaryIp !== $ip ||
            !is_public_ip($primaryIp)
        ) {

            throw new RuntimeException(
                'Unerwartete Ziel-IP-Adresse.'
            );
        }

        if ($httpStatus !== 200) {

            throw new RuntimeException(
                'HTTP-Status: ' . $httpStatus
            );
        }

        if ($bytes === 0) {

            throw new RuntimeException(
                'Die empfangene Datei ist leer.'
            );
        }

        if (
            $expectedSize >= 0 &&
            $bytes !== (int) $expectedSize
        ) {

            throw new RuntimeException(
                'Download unvollständig.'
            );
        }

        if (!fflush($file)) {

            throw new RuntimeException(
                'Datei konnte nicht vollständig gespeichert werden.'
            );
        }

        $success = true;

        return $bytes;

    } finally {

        if ($curl instanceof CurlHandle) {

            curl_close($curl);
        }

        fclose($file);

        // Unvollständige Dateien entfernen.

        if (!$success && is_file($target)) {

            @unlink($target);
        }
    }
}


/* ============================================================
 * 3. Hilfsfunktion: Datei an Browser übertragen
 * ============================================================ */

function send_media_file(
    string $path,
    string $filename
): void {

    clearstatcache(true, $path);

    $size = filesize($path);

    if ($size === false || $size < 1) {

        throw new RuntimeException(
            'Dateigröße konnte nicht ermittelt werden.'
        );
    }

    $file = fopen($path, 'rb');

    if ($file === false) {

        throw new RuntimeException(
            'Datei konnte nicht gelesen werden.'
        );
    }

    // PHP-Ausgabepuffer entfernen.

    while (ob_get_level() > 0) {

        if (!ob_end_clean()) {
            break;
        }
    }

    header('Content-Type: application/octet-stream');

    header(
        'Content-Disposition: attachment; filename="' .
        $filename . '"'
    );

    header('Content-Length: ' . $size);

    header('X-Content-Type-Options: nosniff');

    try {

        while (!feof($file)) {

            // Datenblöcke von jeweils 1 MiB übertragen.

            $buffer = fread($file, 1024 * 1024);

            if ($buffer === false) {

                error_log(
                    'WebSpider: Lesefehler bei Download.'
                );

                break;
            }

            echo $buffer;

            flush();

            if (connection_aborted()) {

                break;
            }
        }

    } finally {

        fclose($file);
    }
}


/* ============================================================
 * 4. Download vorbereiten
 * ============================================================ */

$lock = null;
$tempPath = null;

try {

    $pdo = db();

    $c = cfg();

    $statement = $pdo->prepare(
        'SELECT * FROM media WHERE id = ?'
    );

    $statement->execute([$id]);

    $media = $statement->fetch();

    if (!$media) {

        http_response_code(404);

        exit('Datei nicht gefunden.');
    }


    /* --------------------------------------------------------
     * Dateiendung überprüfen
     * -------------------------------------------------------- */

    $extension = strtolower(
        (string) $media['extension']
    );

    if (
        !preg_match('/^[a-z0-9]{1,10}$/D', $extension) ||
        !in_array(
            $extension,
            $c['allowed_extensions'],
            true
        )
    ) {

        http_response_code(403);

        exit('Dateityp nicht erlaubt.');
    }


    /* --------------------------------------------------------
     * Downloadparameter
     * -------------------------------------------------------- */

    $maxBytes = (int) $c['max_download_bytes'];

    $timeout = (int) (
        $c['download_timeout'] ?? 300
    );

    if ($maxBytes < 1 || $timeout < 1) {

        throw new RuntimeException(
            'Ungültige Download-Konfiguration.'
        );
    }

    // PHP-Ausführungszeit für große Downloads erweitern.

    set_time_limit($timeout + 120);


    /* --------------------------------------------------------
     * Downloadverzeichnis überprüfen
     * -------------------------------------------------------- */

    $dir = rtrim(
        (string) $c['download_dir'],
        '/\\'
    );

    if (
        !is_dir($dir) &&
        !mkdir($dir, 0750, true) &&
        !is_dir($dir)
    ) {

        throw new RuntimeException(
            'Downloadverzeichnis konnte nicht angelegt werden.'
        );
    }

    if (!is_writable($dir)) {

        throw new RuntimeException(
            'Downloadverzeichnis ist nicht beschreibbar.'
        );
    }


    /* --------------------------------------------------------
     * Sicheren Dateinamen erzeugen
     * -------------------------------------------------------- */

    $originalName = basename(
        str_replace(
            '\\',
            '/',
            (string) $media['filename']
        )
    );

    $name = pathinfo(
        $originalName,
        PATHINFO_FILENAME
    );

    $name = preg_replace(
        '/[^A-Za-z0-9_-]/',
        '_',
        $name
    );

    $name = trim(
        substr((string) $name, 0, 120),
        '_-'
    );

    if ($name === '') {

        $name = 'download';
    }

    $filename =
        $id . '_' . $name . '.' . $extension;

    $path =
        $dir . DIRECTORY_SEPARATOR . $filename;

    $lockPath =
        $dir . DIRECTORY_SEPARATOR . $id . '.lock';


    /* --------------------------------------------------------
     * Gleichzeitige Downloads verhindern
     * -------------------------------------------------------- */

    $lock = fopen($lockPath, 'c');

    if ($lock === false) {

        throw new RuntimeException(
            'Dateisperre konnte nicht erstellt werden.'
        );
    }

    if (!flock($lock, LOCK_EX | LOCK_NB)) {

        http_response_code(409);

        exit(
            'Diese Datei wird bereits heruntergeladen.'
        );
    }


    /* ========================================================
     * 5. Vorhandene Datei wiederverwenden
     * ======================================================== */

    clearstatcache(true, $path);

    $cachedSize = is_file($path)
        ? filesize($path)
        : false;

    $cached =

        (int) $media['downloaded'] === 1 &&

        $cachedSize !== false &&

        $cachedSize > 0 &&

        $cachedSize <= $maxBytes &&

        $media['file_size'] !== null &&

        $cachedSize === (int) $media['file_size'];


    /* ========================================================
     * 6. Datei herunterladen
     * ======================================================== */

    if (!$cached) {

        $tempPath =

            $path . '.' .

            bin2hex(random_bytes(8)) .

            '.part';

        $size = stream_media_download(

            (string) $media['media_url'],

            $tempPath,

            $maxBytes,

            $timeout,

            (string) $c['user_agent']

        );


        /* ----------------------------------------------------
         * Temporäre Datei überprüfen
         * ---------------------------------------------------- */

        clearstatcache(true, $tempPath);

        if (filesize($tempPath) !== $size) {

            throw new RuntimeException(
                'Gespeicherte Dateigröße stimmt nicht überein.'
            );
        }


        /* ----------------------------------------------------
         * Temporäre Datei endgültig speichern
         * ---------------------------------------------------- */

        if (is_file($path) && !unlink($path)) {

            throw new RuntimeException(
                'Alte Datei konnte nicht ersetzt werden.'
            );
        }

        if (!rename($tempPath, $path)) {

            throw new RuntimeException(
                'Datei konnte nicht endgültig gespeichert werden.'
            );
        }

        $tempPath = null;


        /* ----------------------------------------------------
         * Datenbank aktualisieren
         * ---------------------------------------------------- */

        $update = $pdo->prepare(

            'UPDATE media
             SET downloaded = 1,
                 file_size = ?
             WHERE id = ?'

        );

        $update->execute([
            $size,
            $id
        ]);
    }


    /* ========================================================
     * 7. Datei an den Browser senden
     * ======================================================== */

    send_media_file(
        $path,
        $filename
    );


/* ============================================================
 * 8. Fehlerbehandlung
 * ============================================================ */

} catch (Throwable $exception) {

    error_log(

        'WebSpider Download ID ' .

        $id . ': ' .

        $exception->getMessage()

    );

    if (!headers_sent()) {

        http_response_code(502);

        header(
            'Content-Type: text/html; charset=UTF-8'
        );

        echo '<h2>Download fehlgeschlagen</h2>';

        echo '<p>' .
            e($exception->getMessage()) .
            '</p>';

        echo '<p><a href="index.php">' .
            'Zurück zum WebSpider</a></p>';
    }


/* ============================================================
 * 9. Aufräumarbeiten
 * ============================================================ */

} finally {

    if (
        $tempPath !== null &&
        is_file($tempPath)
    ) {

        @unlink($tempPath);
    }

    if (is_resource($lock)) {

        flock($lock, LOCK_UN);

        fclose($lock);
    }
}


/**
 * ============================================================
 * Ende der Datei download.php
 * Version 1.1.0
 * ============================================================
 */