<?php
declare(strict_types=1);

function cfg(): array {
    static $c = null;
    if ($c === null) {
        $path = __DIR__ . '/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit('Bitte zuerst config.example.php nach config.php kopieren und konfigurieren.');
        }
        $c = require $path;
    }
    return $c;
}

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $d = cfg()['db'];
        $pdo = new PDO($d['dsn'], $d['user'], $d['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function start_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['httponly'=>true, 'samesite'=>'Strict', 'secure'=>!empty($_SERVER['HTTPS'])]);
        session_start();
    }
}

function require_login(): void {
    start_session();
    if (empty($_SESSION['ok'])) {
        header('Location: index.php');
        exit;
    }
}

function csrf_token(): string {
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function check_csrf(): void {
    start_session();
    $t = (string)($_POST['csrf'] ?? '');
    if (!$t || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        http_response_code(400); exit('Ungültige Anfrage (CSRF).');
    }
}

function normalize_url(string $url): ?string {
    $url = trim($url);
    if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
    $p = parse_url($url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true) || empty($p['host'])) return null;
    if (isset($p['user']) || isset($p['pass'])) return null;
    return $url;
}

/* Prevent requests to localhost, private, link-local and reserved IP ranges. */
function assert_public_host(string $host): void {
    $host = strtolower(rtrim($host, '.'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        throw new RuntimeException('Lokale Hostnamen sind nicht erlaubt.');
    }
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips[] = $host;
    else {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (($records ?: []) as $r) {
            if (!empty($r['ip'])) $ips[] = $r['ip'];
            if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
    }
    if (!$ips) throw new RuntimeException('Host konnte nicht aufgelöst werden.');
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('Private oder reservierte IP-Adresse blockiert.');
        }
    }
}

function safe_fetch(string $url, int $maxBytes = 2_000_000): array {
    $url = normalize_url($url) ?? throw new RuntimeException('Ungültige URL.');
    $host = (string)parse_url($url, PHP_URL_HOST);
    assert_public_host($host);

    $ch = curl_init($url);
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false, // no redirects: prevents redirect-based SSRF
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => (int)cfg()['request_timeout'],
        CURLOPT_USERAGENT => cfg()['user_agent'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$body, $maxBytes) {
            if (strlen($body) + strlen($chunk) > $maxBytes) return 0;
            $body .= $chunk; return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($ok === false) throw new RuntimeException('Abruf fehlgeschlagen: ' . $err);
    return ['body'=>$body, 'status'=>$status, 'content_type'=>$type];
}

function absolute_url(string $base, string $href): ?string {
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || str_starts_with($href, '#') || preg_match('~^(javascript:|mailto:|data:|tel:)~i', $href)) return null;
    if (str_starts_with($href, '//')) $href = (string)parse_url($base, PHP_URL_SCHEME) . ':' . $href;
    elseif (str_starts_with($href, '/')) {
        $p = parse_url($base); $href = $p['scheme'].'://'.$p['host'].(isset($p['port'])?':'.$p['port']:'').$href;
    } elseif (!preg_match('~^https?://~i', $href)) {
        $dir = preg_replace('~/[^/]*$~', '/', $base);
        $href = $dir . $href;
    }
    $p = parse_url($href);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true)) return null;
    return $href;
}

function ext_of(string $url): string {
    $path = (string)parse_url($url, PHP_URL_PATH);
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

function media_kind(string $ext): ?string {
    if (in_array($ext, ['jpg','jpeg','png','gif','webp','avif'], true)) return 'Bild';
    if ($ext === 'mp4') return 'MP4';
    if (in_array($ext, ['pdf','txt','zip'], true)) return 'Datei';
    return null;
}
