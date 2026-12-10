<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        lib.php
 * Beschreibung: Zentrale Bibliothek und Sicherheitsfunktionen
 *
 * Erstellt am:  10.12.2026
 * Geändert am:  10.12.2026
 * Version:      1.1.0
 * Ersteller:    Dr. R. Urban / ChatGPT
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
 * ============================================================
 *
 * Änderungshistorie:
 *
 * 1.0.0 - 10.12.2026
 *         Ersterstellung
 *
 * 1.1.0 - 10.12.2026
 *         Dokumentationskopf ergänzt
 *         URL-Verarbeitung verbessert
 *         DNS-Rebinding-Schutz ergänzt
 *         HTTP-Abrufe abgesichert
 *         Session-Sicherheit verbessert
 *
 * ============================================================
 */

declare(strict_types=1);


/* ============================================================
 * Konfiguration laden
 * ============================================================ */

function cfg(): array
{
    static $c = null;

    if ($c === null) {

        $path = __DIR__ . '/config.php';

        if (!is_file($path)) {
            http_response_code(500);
            exit('Die Datei config.php fehlt.');
        }

        $c = require $path;

        if (!is_array($c)) {
            throw new RuntimeException(
                'Ungültige Konfiguration.'
            );
        }
    }

    return $c;
}


/* ============================================================
 * Datenbankverbindung
 * ============================================================ */

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {

        $d = cfg()['db'];

        $pdo = new PDO(
            $d['dsn'],
            $d['user'],
            $d['password'],
            [
                PDO::ATTR_ERRMODE =>
                    PDO::ERRMODE_EXCEPTION,

                PDO::ATTR_DEFAULT_FETCH_MODE =>
                    PDO::FETCH_ASSOC,

                PDO::ATTR_EMULATE_PREPARES =>
                    false
            ]
        );
    }

    return $pdo;
}


/* ============================================================
 * HTML-Ausgabe absichern
 * ============================================================ */

function e(string $s): string
{
    return htmlspecialchars(
        $s,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}


/* ============================================================
 * Session starten
 * ============================================================ */

function start_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        $https =
            !empty($_SERVER['HTTPS']) &&
            strtolower((string) $_SERVER['HTTPS']) !== 'off';

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => $https
        ]);

        session_start();
    }
}


/* ============================================================
 * Anmeldung überprüfen
 * ============================================================ */

function require_login(): void
{
    start_session();

    if (empty($_SESSION['ok'])) {
        header('Location: index.php');
        exit;
    }
}


/* ============================================================
 * CSRF-Sicherheit
 * ============================================================ */

function csrf_token(): string
{
    start_session();

    if (empty($_SESSION['csrf'])) {

        $_SESSION['csrf'] =
            bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}


function check_csrf(): void
{
    start_session();

    $token = $_POST['csrf'] ?? '';

    if (
        !is_string($token) ||
        $token === '' ||
        !hash_equals(
            $_SESSION['csrf'] ?? '',
            $token
        )
    ) {
        http_response_code(400);
        exit('Ungültige Anfrage (CSRF).');
    }
}


/* ============================================================
 * URL überprüfen und normalisieren
 * ============================================================ */

function normalize_url(string $url): ?string
{
    $url = trim($url);

    if ($url === '' || strlen($url) > 2048) {
        return null;
    }

    // Steuerzeichen und Backslashes verhindern.

    if (
        preg_match('/[\x00-\x20\x7f]/', $url) ||
        str_contains($url, '\\')
    ) {
        return null;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }

    $p = parse_url($url);

    if (!$p || empty($p['host'])) {
        return null;
    }

    $scheme = strtolower($p['scheme'] ?? '');

    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    // Zugangsdaten innerhalb der URL verhindern.

    if (isset($p['user']) || isset($p['pass'])) {
        return null;
    }

    // Nur Standardports erlauben.

    $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);

    if ($port !== ($scheme === 'https' ? 443 : 80)) {
        return null;
    }

    $host = strtolower(rtrim($p['host'], '.'));

    // Direkte IP-Adressen und ungewöhnliche Hostnamen
    // werden bewusst nicht unterstützt.

    if (
        filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ||
        !preg_match(
            '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*$/iD',
            $host
        )
    ) {
        return null;
    }

    // URL ohne Fragment zusammensetzen.

    $result = $scheme . '://' . $host;

    $result .= $p['path'] ?? '/';

    if (isset($p['query'])) {
        $result .= '?' . $p['query'];
    }

    return $result;
}


/* ============================================================
 * Öffentliche IP-Adresse überprüfen
 * ============================================================ */

function is_public_ip(string $ip): bool
{
    // PHP 8.3: ausschließlich global erreichbare IP-Adressen.

    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_GLOBAL_RANGE
    ) !== false;
}


/* ============================================================
 * Öffentliche IPv4-Adresse ermitteln
 * ============================================================ */

function resolve_public_host(string $host): string
{
    $host = strtolower(rtrim($host, '.'));

    if (
        $host === 'localhost' ||
        str_ends_with($host, '.localhost') ||
        str_ends_with($host, '.local') ||
        str_ends_with($host, '.internal')
    ) {
        throw new RuntimeException(
            'Lokaler Hostname nicht erlaubt.'
        );
    }

    $records = @dns_get_record(
        $host,
        DNS_A | DNS_AAAA
    );

    if (!$records) {
        throw new RuntimeException(
            'DNS-Auflösung fehlgeschlagen: ' . $host
        );
    }

    $ipv4 = [];

    foreach ($records as $record) {

        $ip = $record['ip'] ??
              $record['ipv6'] ??
              null;

        if ($ip === null) {
            continue;
        }

        if (!is_public_ip($ip)) {

            throw new RuntimeException(
                'Private oder reservierte IP blockiert.'
            );
        }

        if (filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4
        )) {
            $ipv4[] = $ip;
        }
    }

    if (!$ipv4) {

        throw new RuntimeException(
            'Keine öffentliche IPv4-Adresse gefunden.'
        );
    }

    return $ipv4[0];
}


/* ============================================================
 * Öffentlichen Host überprüfen
 * Kompatibilität mit Version 1.0.0
 * ============================================================ */

function assert_public_host(string $host): void
{
    resolve_public_host($host);
}


/* ============================================================
 * Sicherer HTTP-Abruf
 * ============================================================ */

function safe_fetch(
    string $url,
    int $maxBytes = 2_000_000
): array
{
    $url = normalize_url($url)
        ?? throw new RuntimeException('Ungültige URL.');

    if ($maxBytes <= 0) {
        throw new RuntimeException(
            'Ungültige maximale Dateigröße.'
        );
    }

    $host = (string) parse_url(
        $url,
        PHP_URL_HOST
    );

    $scheme = (string) parse_url(
        $url,
        PHP_URL_SCHEME
    );

    $port = $scheme === 'https' ? 443 : 80;

    // DNS-Auflösung vor dem HTTP-Abruf.

    $ip = resolve_public_host($host);

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException(
            'cURL konnte nicht initialisiert werden.'
        );
    }

    $body = '';
    $receivedBytes = 0;
    $limitExceeded = false;

    try {

        $options = [

            CURLOPT_RETURNTRANSFER => false,

            // Keine automatischen Weiterleitungen.

            CURLOPT_FOLLOWLOCATION => false,

            CURLOPT_MAXREDIRS => 0,

            CURLOPT_CONNECTTIMEOUT => 8,

            CURLOPT_TIMEOUT =>
                (int) cfg()['request_timeout'],

            CURLOPT_USERAGENT =>
                cfg()['user_agent'],

            CURLOPT_SSL_VERIFYPEER => true,

            CURLOPT_SSL_VERIFYHOST => 2,

            // Keine automatisch konfigurierten Proxys.

            CURLOPT_PROXY => '',

            // Ausschließlich IPv4 verwenden.

            CURLOPT_IPRESOLVE =>
                CURL_IPRESOLVE_V4,

            // DNS-Rebinding verhindern:
            // Verbindung an geprüfte IP binden.

            CURLOPT_RESOLVE => [
                $host . ':' . $port . ':' . $ip
            ],

            CURLOPT_WRITEFUNCTION =>
                function (
                    $ch,
                    string $chunk
                ) use (
                    &$body,
                    &$receivedBytes,
                    &$limitExceeded,
                    $maxBytes
                ): int {

                    $length = strlen($chunk);

                    if (
                        $receivedBytes + $length
                        > $maxBytes
                    ) {
                        $limitExceeded = true;
                        return 0;
                    }

                    $receivedBytes += $length;
                    $body .= $chunk;

                    return $length;
                }
        ];

        // Erlaubte Netzwerkprotokolle festlegen.

        if (defined('CURLOPT_PROTOCOLS_STR')) {

            $options[CURLOPT_PROTOCOLS_STR] =
                'HTTP,HTTPS';

        } else {

            $options[CURLOPT_PROTOCOLS] =
                CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if (!curl_setopt_array($ch, $options)) {
            throw new RuntimeException(
                'cURL-Konfiguration fehlgeschlagen.'
            );
        }

        $ok = curl_exec($ch);

        $error = curl_error($ch);

        $status = (int) curl_getinfo(
            $ch,
            CURLINFO_RESPONSE_CODE
        );

        $contentType = (string) curl_getinfo(
            $ch,
            CURLINFO_CONTENT_TYPE
        );

        $primaryIp = (string) curl_getinfo(
            $ch,
            CURLINFO_PRIMARY_IP
        );

        if ($limitExceeded) {
            throw new RuntimeException(
                'Maximale Dateigröße überschritten.'
            );
        }

        if ($ok === false) {
            throw new RuntimeException(
                'HTTP-Abruf fehlgeschlagen: ' . $error
            );
        }

        // Tatsächlich verwendete IP kontrollieren.

        if (
            $primaryIp !== $ip ||
            !is_public_ip($primaryIp)
        ) {
            throw new RuntimeException(
                'Unerwartete Ziel-IP-Adresse.'
            );
        }

        return [
            'body'         => $body,
            'status'       => $status,
            'content_type' => $contentType,
            'size'         => $receivedBytes,
            'url'          => $url
        ];

    } finally {

        curl_close($ch);
    }
}


/* ============================================================
 * Pfadbestandteile normalisieren
 * ============================================================ */

function normalize_path(string $path): string
{
    $segments = explode('/', $path);
    $result = [];

    foreach ($segments as $segment) {

        if ($segment === '.') {
            continue;
        }

        if ($segment === '..') {

            if (count($result) > 1) {
                array_pop($result);
            }

            continue;
        }

        $result[] = $segment;
    }

    $normalized = implode('/', $result);

    if (!str_starts_with($normalized, '/')) {
        $normalized = '/' . $normalized;
    }

    if (
        str_ends_with($path, '/') ||
        str_ends_with($path, '/.') ||
        str_ends_with($path, '/..')
    ) {
        if (!str_ends_with($normalized, '/')) {
            $normalized .= '/';
        }
    }

    return $normalized;
}


/* ============================================================
 * Relative URL in absolute URL umwandeln
 * ============================================================ */

function absolute_url(
    string $base,
    string $href
): ?string
{
    $href = trim(
        html_entity_decode(
            $href,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )
    );

    if (
        $href === '' ||
        str_starts_with($href, '#')
    ) {
        return null;
    }

    // Bereits vollständige URL.

    if (preg_match(
        '~^[a-z][a-z0-9+.-]*:~i',
        $href
    )) {
        return normalize_url($href);
    }

    $base = normalize_url($base);

    if ($base === null) {
        return null;
    }

    $p = parse_url($base);

    $origin = $p['scheme'] .
              '://' .
              $p['host'];

    // Protokollrelative URL.

    if (str_starts_with($href, '//')) {

        return normalize_url(
            $p['scheme'] . ':' . $href
        );
    }

    $relative = parse_url($href);

    if ($relative === false) {
        return null;
    }

    $basePath = $p['path'] ?? '/';

    $relativePath = $relative['path'] ?? '';

    // Nur Query-Parameter vorhanden.

    if ($relativePath === '') {

        $path = $basePath;

    } elseif (str_starts_with(
        $relativePath,
        '/'
    )) {

        $path = $relativePath;

    } else {

        $directory = substr(
            $basePath,
            0,
            strrpos($basePath, '/') + 1
        );

        $path = $directory . $relativePath;
    }

    $path = normalize_path($path);

    $url = $origin . $path;

    if (isset($relative['query'])) {

        $url .= '?' . $relative['query'];

    } elseif (
        $relativePath === '' &&
        isset($p['query'])
    ) {

        $url .= '?' . $p['query'];
    }

    return normalize_url($url);
}


/* ============================================================
 * Dateiendung einer URL ermitteln
 * ============================================================ */

function ext_of(string $url): string
{
    $path = (string) parse_url(
        $url,
        PHP_URL_PATH
    );

    $path = rawurldecode($path);

    return strtolower(
        pathinfo($path, PATHINFO_EXTENSION)
    );
}


/* ============================================================
 * Medientyp bestimmen
 * ============================================================ */

function media_kind(string $ext): ?string
{
    $ext = strtolower($ext);

    $images = [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'avif'
    ];

    $files = [
        'pdf',
        'txt',
        'zip'
    ];

    if (in_array($ext, $images, true)) {
        return 'Bild';
    }

    if ($ext === 'mp4') {
        return 'MP4';
    }

    if (in_array($ext, $files, true)) {
        return 'Datei';
    }

    return null;
}

/* ============================================================
 * Ende der Datei lib.php
 * Version 1.1.0
 * ============================================================
 */