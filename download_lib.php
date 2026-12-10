<?php
/**
 * PHP WebSpider – Gemeinsame Downloadfunktionen
 * Version: 1.0.0 | Erstellt/Geändert: 10.12.2026
 * Ersteller: ChatGPT / Dr. R. Urban
 * Copyright (c) 2026 Dr. R. Urban
 * SPDX-License-Identifier: MIT
 * 1.0.0: Aus download.php ausgelagerte Streamingfunktionen.
 */
declare(strict_types=1);
require_once __DIR__.'/lib.php';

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


