<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        lib.php
 * Beschreibung: Zentrale Bibliothek und Sicherheitsfunktionen
 *
 * Erstellt am:  10.12.2026
 * Geändert am:  10.12.2026
 * Version:      1.1.5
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
 * 1.1.1 - 10.12.2026
 *         IP-Prüfung an PHP-Umgebung angepasst
 *
 * 1.1.5 - 10.12.2026
 *         Passwortprüfung, Anmeldelimit und Session-Timeout.
 * 1.1.4 - 10.12.2026
 *         Begrenzter Bilddatenabruf ohne vollständigen Download.
 * 1.1.3 - 10.12.2026
 *         HEAD-Abrufe zur Dateigrößenermittlung.
 * 1.1.2 - 10.12.2026
 *         HTTP-Header und Retry-After erfasst
 *         Optionale kontrollierte Weiterleitungen
 *         Öffentliche IP-Bereiche strenger geprüft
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
        if (!empty($_SESSION['ok'])) {
            $now = time();
            $timeout = max(60, min(86400, (int)(cfg()['session_timeout'] ?? 1800)));
            if ($now - (int)($_SESSION['last_activity'] ?? $now) >= $timeout) {
                $_SESSION = [];
                session_regenerate_id(true);
            } else {
                $_SESSION['last_activity'] = $now;
            }
        }
    }
}


/* ============================================================
 * Anmeldung überprüfen
 * ============================================================ */

// Installationsweites Anmeldelimit, unabhängig von Cookies.
function admin_login_attempt(string $password): string
{
    $c = cfg();
    $dir = __DIR__ . '/data';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return 'Anmeldung derzeit nicht verfügbar.';
    $fp = @fopen($dir . '/login_attempts.json', 'c+');
    if (!$fp) return 'Anmeldung derzeit nicht verfügbar.';
    try {
        if (!flock($fp, LOCK_EX)) return 'Anmeldung derzeit nicht verfügbar.';
        $raw = stream_get_contents($fp);
        $state = json_decode($raw ?: '{}', true);
        if (!is_array($state)) $state = [];
        $now = time();
        $until = (int)($state['until'] ?? 0);
        if ($until > $now) return 'Zu viele Anmeldeversuche. Bitte später erneut versuchen.';
        $count = $now - (int)($state['first'] ?? 0) >= 300 ? 0 : (int)($state['count'] ?? 0);
        $first = $count === 0 ? $now : (int)$state['first'];
        $hash = $c['admin_password_hash'] ?? '';
        $legacy = $c['admin_password'] ?? '';
        $valid = strlen($password) <= 1024 && $password !== '' && (
            is_string($hash) && $hash !== '' ? password_verify($password, $hash) :
            (is_string($legacy) && $legacy !== '' && $legacy !== 'CHANGE-THIS-TO-A-LONG-RANDOM-PASSWORD' && hash_equals($legacy, $password))
        );
        $count++;
        $next = $valid ? [] : ['first'=>$first,'count'=>$count,'until'=>$count >= 5 ? $now+300 : 0];
        $encoded = json_encode($next);
        rewind($fp);
        if (!ftruncate($fp, 0) || fwrite($fp, $encoded) !== strlen($encoded) || !fflush($fp)) return 'Anmeldung derzeit nicht verfügbar.';
        return $valid ? '' : 'Passwort falsch.';
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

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



function ip_in_prefix(string $ip, string $network, int $bits): bool
{
    $a = inet_pton($ip);
    $b = inet_pton($network);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) {
        return false;
    }
    $whole = intdiv($bits, 8);
    $rest = $bits % 8;
    if (substr($a, 0, $whole) !== substr($b, 0, $whole)) {
        return false;
    }
    return $rest === 0 || ((ord($a[$whole]) ^ ord($b[$whole])) & (255 << (8 - $rest))) === 0;
}

function is_public_ip(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        foreach ([['0.0.0.0',8], ['100.64.0.0',10], ['192.0.0.0',24],
            ['192.0.2.0',24], ['192.88.99.0',24], ['198.18.0.0',15],
            ['198.51.100.0',24], ['203.0.113.0',24], ['224.0.0.0',4],
            ['240.0.0.0',4]] as [$network, $bits]) {
            if (ip_in_prefix($ip, $network, $bits)) return false;
        }
        return true;
    }
    // IPv6 wird nur bei der DNS-Prüfung berücksichtigt, nicht verbunden.
    return ip_in_prefix($ip, '2000::', 3)
        && !ip_in_prefix($ip, '2001::', 23)
        && !ip_in_prefix($ip, '2001:db8::', 32)
        && !ip_in_prefix($ip, '2002::', 16)
        && !ip_in_prefix($ip, '3fff::', 20);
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

function safe_fetch_once(
    string $url,
    int $maxBytes = 2_000_000,
    bool $head = false,
    bool $prefix = false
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

    $headers = [];
    $body = '';
    $receivedBytes = 0;
    $limitExceeded = false;

    try {

        $options = [

            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_NOBODY => $head,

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

            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                if (preg_match('~^HTTP/\S+\s+\d{3}~i', $line)) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    if (in_array($name, ['location', 'retry-after', 'content-length', 'content-encoding'], true)) {
                        $headers[$name][] = trim($value);
                    }
                }
                return strlen($line);
            },

            CURLOPT_WRITEFUNCTION =>
                function (
                    $ch,
                    string $chunk
                ) use (
                    &$body,
                    &$receivedBytes,
                    &$limitExceeded,
                    $maxBytes,
                    $prefix
                ): int {

                    $length = strlen($chunk);

                    if (
                        $receivedBytes + $length
                        > $maxBytes
                    ) {
                        $limitExceeded = true;
                        if ($prefix) {
                            $body .= substr($chunk, 0, $maxBytes - $receivedBytes);
                            $receivedBytes = strlen($body);
                        }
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

        if ($limitExceeded && !$prefix) {
            throw new RuntimeException(
                'Maximale Dateigröße überschritten.'
            );
        }

        if ($ok === false && !($prefix && $limitExceeded && curl_errno($ch) === CURLE_WRITE_ERROR)) {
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
            'truncated'    => $limitExceeded,
            'status'       => $status,
            'content_type' => $contentType,
            'size'         => $receivedBytes,
            'url'          => $url,
            'headers'      => $headers,
            'retry_after'  => retry_after_seconds($headers['retry-after'][0] ?? null)
        ];

    } finally {

        curl_close($ch);
    }
}


/* ============================================================
 * Retry-After und kontrollierte Weiterleitungen
 * ============================================================ */

function retry_after_seconds(?string $value, ?int $now = null): ?int
{
    if ($value === null || trim($value) === '') return null;
    $value = trim($value);
    if (ctype_digit($value)) return (int) $value;
    $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $value) return null;
    return max(0, $date->getTimestamp() - ($now ?? time()));
}

/**
 * Ohne Freigabe-Callback keine Weiterleitung. Der Aufrufer muss
 * Domainregeln, robots.txt und Abrufabstände je Ziel durchsetzen.
 */
function safe_fetch(
    string $url,
    int $maxBytes = 2_000_000,
    ?callable $allowRedirect = null,
    int $maxRedirects = 5
): array {
    $url = normalize_url($url) ?? throw new RuntimeException('Ungültige URL.');
    $maxRedirects = max(0, min(5, $maxRedirects));
    $seen = [];
    $chain = [];
    while (true) {
        if (isset($seen[$url])) throw new RuntimeException('Weiterleitungsschleife.');
        $seen[$url] = true;
        $response = safe_fetch_once($url, $maxBytes);
        $response['redirects'] = $chain;
        if ($allowRedirect === null || !in_array($response['status'], [301,302,303,307,308], true)) {
            return $response;
        }
        $locations = $response['headers']['location'] ?? [];
        if (count($locations) !== 1) throw new RuntimeException('Ungültiger Location-Header.');
        if (count($chain) >= $maxRedirects) throw new RuntimeException('Zu viele Weiterleitungen.');
        $location = $locations[0];
        if (preg_match('/[\x00-\x20\x7f]/', $location) || str_contains($location, chr(92))) {
            throw new RuntimeException('Ungültiges Weiterleitungsziel.');
        }
        // HTTP-Header sind keine HTML-Attribute: keine Entity-Dekodierung.
        $next = absolute_url($url, $location, false);
        if ($next === null || isset($seen[$next])) throw new RuntimeException('Ungültiges Ziel oder Weiterleitungsschleife.');
        if (str_starts_with($url, 'https://') && !str_starts_with($next, 'https://')) {
            throw new RuntimeException('HTTPS-Downgrade blockiert.');
        }
        if (!$allowRedirect($url, $next, $response)) return $response;
        $chain[] = ['from' => $url, 'to' => $next, 'status' => $response['status']];
        $url = $next;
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
    string $href,
    bool $decodeHtml = true
): ?string
{
    $href = trim(
        $decodeHtml ? html_entity_decode(
            $href,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        ) : $href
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
 * Version 1.1.5
 * ============================================================
 */