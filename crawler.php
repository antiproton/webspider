<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        crawler.php
 * Beschreibung: Webcrawler mit CLI- und Browsersteuerung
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
 * PHP 8.3, PDO, MySQL, cURL, DOM, mbstring
 * ============================================================
 *
 * Änderungshistorie:
 *
 * 1.0.0 - 10.12.2026
 *         Ersterstellung
 *
 * 1.1.0 - 10.12.2026
 *         Browsersteuerung ergänzt
 *         Start- und Stoppfunktion
 *         Fortschrittsanzeige vorbereitet
 *         Medienzähler ergänzt
 *         Fehlerprotokollierung
 *         Domainübergreifende Suche vorbereitet
 *
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';


/* ============================================================
 * Neuen Suchvorgang initialisieren
 * ============================================================ */

function crawler_init(
    bool $external = false
): array
{
    $pdo = db();

    $seeds = $pdo->query(
        'SELECT url, host FROM seeds ORDER BY id LIMIT 500'
    )->fetchAll();

    $queue = [];
    $queued = [];

    foreach ($seeds as $seed) {

        $url = normalize_url($seed['url']);

        if ($url === null || isset($queued[$url])) {
            continue;
        }

        $queue[] = [
            'url'   => $url,
            'host'  => parse_url($url, PHP_URL_HOST),
            'depth' => 0
        ];

        $queued[$url] = true;
    }

    return [
        'running'     => count($queue) > 0,
        'started_at'  => time(),
        'finished_at' => null,
        'external'    => $external,
        'current_url' => '',
        'queue'       => $queue,
        'queued'      => $queued,
        'seen'        => [],
        'robots'      => [],
        'last_request'=> 0.0,
        'pages'       => 0,
        'processed'   => 0,
        'images'      => 0,
        'videos'      => 0,
        'files'       => 0,
        'errors'      => 0,
        'blocked'     => 0,
        'log'         => []
    ];
}


/* ============================================================
 * Protokolleintrag erstellen
 * ============================================================ */

function crawler_log(
    array &$state,
    string $message
): void
{
    $state['log'][] = [
        'time'    => date('H:i:s'),
        'message' => $message
    ];

    // Nur die letzten 100 Meldungen speichern.

    if (count($state['log']) > 100) {
        array_shift($state['log']);
    }
}


/* ============================================================
 * HTTP-Abruf mit Wartezeit
 * ============================================================ */

function crawler_fetch(
    array &$state,
    string $url,
    int $maxBytes
): array
{
    $delay = max(
        1000,
        (int) cfg()['delay_ms']
    ) / 1000;

    $elapsed =
        microtime(true) - $state['last_request'];

    if ($elapsed < $delay) {

        usleep(
            (int) (($delay - $elapsed) * 1000000)
        );
    }

    try {

        return safe_fetch($url, $maxBytes);

    } finally {

        $state['last_request'] = microtime(true);
    }
}


/* ============================================================
 * robots.txt überprüfen
 * ============================================================ */

function robots_allows(
    string $url,
    array &$state
): bool
{
    $p = parse_url($url);

    if (!$p || empty($p['host'])) {
        return false;
    }

    $origin = $p['scheme'] . '://' . $p['host'];

    if (!array_key_exists(
        $origin,
        $state['robots']
    )) {

        try {

            $response = crawler_fetch(
                $state,
                $origin . '/robots.txt',
                512000
            );

            $status = $response['status'];

            if ($status === 200) {

                $state['robots'][$origin] =
                    $response['body'];

            } elseif (
                $status === 404 ||
                $status === 410
            ) {

                $state['robots'][$origin] = '';

            } else {

                $state['robots'][$origin] = false;
            }

        } catch (Throwable $e) {

            // Bei nicht erreichbarer robots.txt
            // wird vorsichtshalber nicht gecrawlt.

            $state['robots'][$origin] = false;
        }
    }

    $robots = $state['robots'][$origin];

    if ($robots === false) {
        return false;
    }

    $path = $p['path'] ?? '/';

    if (isset($p['query'])) {
        $path .= '?' . $p['query'];
    }

    $agent = strtolower(
        explode('/', cfg()['user_agent'], 2)[0]
    );

    $agents = [];
    $rules = [];
    $groups = [];

    foreach (
        preg_split('/\r\n|\r|\n/', $robots)
        as $line
    ) {

        $line = trim(
            preg_replace('/#.*/', '', $line)
        );

        if (preg_match(
            '/^user-agent:\s*(.*)$/i',
            $line,
            $match
        )) {

            if ($rules) {

                $groups[] = [
                    'agents' => $agents,
                    'rules'  => $rules
                ];

                $agents = [];
                $rules = [];
            }

            $agents[] = strtolower(trim($match[1]));

        } elseif (
            $agents &&
            preg_match(
                '/^(allow|disallow):\s*(.*)$/i',
                $line,
                $match
            )
        ) {

            $rules[] = [
                'type' => strtolower($match[1]),
                'path' => trim($match[2])
            ];
        }
    }

    if ($agents) {

        $groups[] = [
            'agents' => $agents,
            'rules'  => $rules
        ];
    }

    $specific = [];
    $generic = [];

    foreach ($groups as $group) {

        if (in_array(
            $agent,
            $group['agents'],
            true
        )) {

            $specific = array_merge(
                $specific,
                $group['rules']
            );

        } elseif (in_array(
            '*',
            $group['agents'],
            true
        )) {

            $generic = array_merge(
                $generic,
                $group['rules']
            );
        }
    }

    $rules = $specific ?: $generic;

    $bestLength = -1;
    $allowed = true;

    foreach ($rules as $rule) {

        $pattern = $rule['path'];

        if ($pattern === '') {
            continue;
        }

        $end = str_ends_with($pattern, '$');

        if ($end) {
            $pattern = substr($pattern, 0, -1);
        }

        $regex = preg_quote($pattern, '~');

        $regex = str_replace(
            '\*',
            '.*',
            $regex
        );

        $regex = '~^' . $regex .
                 ($end ? '$' : '') . '~';

        if (preg_match($regex, $path)) {

            $length = strlen(
                str_replace('*', '', $pattern)
            );

            if (
                $length > $bestLength ||
                (
                    $length === $bestLength &&
                    $rule['type'] === 'allow'
                )
            ) {

                $bestLength = $length;

                $allowed =
                    $rule['type'] === 'allow';
            }
        }
    }

    return $allowed;
}


/* ============================================================
 * Gefundene Mediendatei speichern
 * ============================================================ */

function crawler_save_media(
    array &$state,
    string $pageUrl,
    string $mediaUrl
): void
{
    $extension = ext_of($mediaUrl);

    $kind = media_kind($extension);

    if ($kind === null) {
        return;
    }

    if (!in_array(
        $extension,
        cfg()['allowed_extensions'],
        true
    )) {
        return;
    }

    $filename = basename(
        (string) parse_url(
            $mediaUrl,
            PHP_URL_PATH
        )
    );

    if ($filename === '') {
        $filename = 'download.' . $extension;
    }

    $statement = db()->prepare(
        'INSERT IGNORE INTO media
        (
            page_url,
            media_url,
            filename,
            extension,
            media_type
        )
        VALUES (?, ?, ?, ?, ?)'
    );

    $statement->execute([
        $pageUrl,
        $mediaUrl,
        mb_substr($filename, 0, 255),
        $extension,
        $kind
    ]);

    // Nur neu hinzugekommene Dateien zählen.

    if ($statement->rowCount() > 0) {

        switch ($kind) {

            case 'Bild':
                $state['images']++;
                break;

            case 'MP4':
                $state['videos']++;
                break;

            case 'Datei':
                $state['files']++;
                break;
        }

        crawler_log(
            $state,
            $kind . ' gefunden: ' . $filename
        );
    }
}


/* ============================================================
 * Webseite zur Warteschlange hinzufügen
 * ============================================================ */

function crawler_enqueue(
    array &$state,
    string $url,
    array $item
): void
{
    if ($item['depth'] >= (int) cfg()['max_depth']) {
        return;
    }

    if (isset($state['queued'][$url])) {
        return;
    }

    // Warteschlange begrenzen.

    if (count($state['queued']) >= 2000) {
        return;
    }

    $host = parse_url($url, PHP_URL_HOST);

    if (!$host) {
        return;
    }

    if (
        !$state['external'] &&
        $host !== $item['host']
    ) {
        return;
    }

    $state['queue'][] = [
        'url'   => $url,
        'host'  => $host,
        'depth' => $item['depth'] + 1
    ];

    $state['queued'][$url] = true;
}


/* ============================================================
 * Einzelne Webseite verarbeiten
 * ============================================================ */

function crawler_step(array &$state): void
{
    if (!$state['running']) {
        return;
    }

    $limit = max(
        1,
        (int) cfg()['max_pages_per_run']
    );

    if (
        !$state['queue'] ||
        $state['processed'] >= $limit
    ) {

        crawler_finish($state);
        return;
    }

    $item = array_shift($state['queue']);

    $url = $item['url'];

    $state['current_url'] = $url;

    $state['processed']++;

    $state['seen'][$url] = true;

    try {

        if (!robots_allows($url, $state)) {

            $state['blocked']++;

            crawler_log(
                $state,
                'robots.txt blockiert: ' . $url
            );

            return;
        }

        $response = crawler_fetch(
            $state,
            $url,
            2000000
        );

        $status = $response['status'];

        if ($status < 200 || $status >= 300) {

            throw new RuntimeException(
                'HTTP-Status: ' . $status
            );
        }

        $contentType = strtolower(
            $response['content_type']
        );

        if (!str_contains(
            $contentType,
            'text/html'
        )) {

            crawler_log(
                $state,
                'Keine HTML-Seite: ' . $url
            );

            return;
        }

        $dom = new DOMDocument();

        $previous = libxml_use_internal_errors(true);

        try {

            $loaded = $dom->loadHTML(
                $response['body'],
                LIBXML_NONET
            );

        } finally {

            libxml_clear_errors();

            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {

            throw new RuntimeException(
                'HTML konnte nicht verarbeitet werden.'
            );
        }

        $xpath = new DOMXPath($dom);

        $title = trim(
            $xpath->evaluate('string(//title)')
        );

        $statement = db()->prepare(
            'INSERT INTO pages
            (
                url,
                host,
                title,
                status_code
            )
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                status_code = VALUES(status_code),
                crawled_at = CURRENT_TIMESTAMP'
        );

        $statement->execute([
            $url,
            $item['host'],
            mb_substr($title, 0, 500),
            $status
        ]);

        $state['pages']++;

        // HTML-Links und Medienquellen ermitteln.

        $links = $xpath->query(
            '//*[@href]/@href |
             //*[@src]/@src |
             //*[@data-src]/@data-src |
             //*[@poster]/@poster'
        );

        if ($links !== false) {

            foreach ($links as $node) {

                $found = absolute_url(
                    $url,
                    $node->nodeValue
                );

                if ($found === null) {
                    continue;
                }

                $extension = ext_of($found);

                $kind = media_kind($extension);

                if ($kind !== null) {

                    crawler_save_media(
                        $state,
                        $url,
                        $found
                    );

                } elseif (
                    in_array(
                        strtolower(
                            $node->ownerElement->tagName
                        ),
                        ['a', 'area'],
                        true
                    ) &&
                    $node->nodeName === 'href'
                ) {

                    crawler_enqueue(
                        $state,
                        $found,
                        $item
                    );
                }
            }
        }

        crawler_log(
            $state,
            'OK: ' . $url
        );

    } catch (Throwable $e) {

        $state['errors']++;

        crawler_log(
            $state,
            'FEHLER: ' . $url .
            ' - ' . $e->getMessage()
        );

    } finally {

        if (
            !$state['queue'] ||
            $state['processed'] >= $limit
        ) {

            crawler_finish($state);
        }
    }
}


/* ============================================================
 * Suchvorgang beenden
 * ============================================================ */

function crawler_finish(array &$state): void
{
    $state['running'] = false;

    $state['finished_at'] = time();

    $state['current_url'] = '';

    crawler_log(
        $state,
        'Suchvorgang beendet.'
    );
}


/* ============================================================
 * Statusinformationen zusammenstellen
 * ============================================================ */

function crawler_status(array $state): array
{
    $end = $state['finished_at'] ?? time();

    $limit = max(
        1,
        (int) cfg()['max_pages_per_run']
    );

    $total = max(
        1,
        min(
            $limit,
            $state['processed'] +
            count($state['queue'])
        )
    );

    $progress = min(
        100,
        (int) round(
            $state['processed'] / $total * 100
        )
    );

    return [
        'running'     => $state['running'],
        'current_url' => $state['current_url'],
        'pages'       => $state['pages'],
        'processed'   => $state['processed'],
        'pending'     => count($state['queue']),
        'images'      => $state['images'],
        'videos'      => $state['videos'],
        'files'       => $state['files'],
        'errors'      => $state['errors'],
        'blocked'     => $state['blocked'],
        'elapsed'     => max(
            0,
            $end - $state['started_at']
        ),
        'progress'    => $progress,
        'log'         => $state['log']
    ];
}


/* ============================================================
 * Kommandozeilenbetrieb
 * ============================================================ */

if (PHP_SAPI === 'cli') {

    echo "PHP WebSpider 1.1.0\n";
    echo "===================\n\n";

    $state = crawler_init(
        in_array('--external', $argv, true)
    );

    while ($state['running']) {

        $previous = $state['processed'];

        crawler_step($state);

        if ($state['processed'] > $previous) {

            $status = crawler_status($state);

            echo sprintf(
                "Seiten: %d | Bilder: %d | MP4: %d | Dateien: %d | Fehler: %d\n",
                $status['pages'],
                $status['images'],
                $status['videos'],
                $status['files'],
                $status['errors']
            );

            $last = end($state['log']);

            if ($last) {
                echo $last['message'] . "\n";
            }
        }
    }

    echo "\nSuchvorgang beendet.\n";

    echo 'Besuchte HTML-Seiten: ' .
         $state['pages'] . "\n";

    echo 'Neue Bilder: ' .
         $state['images'] . "\n";

    echo 'Neue MP4-Videos: ' .
         $state['videos'] . "\n";

    echo 'Neue Dateien: ' .
         $state['files'] . "\n";

    echo 'Fehler: ' .
         $state['errors'] . "\n";

    echo 'Blockiert: ' .
         $state['blocked'] . "\n";

    exit;
}


/* ============================================================
 * Browserbetrieb – AJAX-Schnittstelle
 * ============================================================ */

require_login();

header(
    'Content-Type: application/json; charset=utf-8'
);

header('Cache-Control: no-store');

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        http_response_code(405);

        throw new RuntimeException(
            'Nur POST-Anfragen erlaubt.'
        );
    }

    check_csrf();

    $action = $_POST['action'] ?? '';

    switch ($action) {

        case 'start':

            if (
                !empty(
                    $_SESSION['crawler']['running']
                )
            ) {

                throw new RuntimeException(
                    'Der Spider läuft bereits.'
                );
            }

            $external =
                ($_POST['external'] ?? '') === '1';

            $_SESSION['crawler'] =
                crawler_init($external);

            crawler_log(
                $_SESSION['crawler'],
                'Spider gestartet.'
            );

            break;


        case 'step':

            if (!isset($_SESSION['crawler'])) {

                throw new RuntimeException(
                    'Spider wurde noch nicht gestartet.'
                );
            }

            crawler_step($_SESSION['crawler']);

            break;


        case 'stop':

            if (isset($_SESSION['crawler'])) {

                crawler_finish(
                    $_SESSION['crawler']
                );

                crawler_log(
                    $_SESSION['crawler'],
                    'Manuell gestoppt.'
                );
            }

            break;


        case 'status':

            break;


        default:

            http_response_code(400);

            throw new RuntimeException(
                'Unbekannte Aktion.'
            );
    }

    $status = isset($_SESSION['crawler'])
        ? crawler_status($_SESSION['crawler'])
        : null;

    echo json_encode(
        [
            'success' => true,
            'status'  => $status
        ],
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

} catch (Throwable $e) {

    if (http_response_code() < 400) {
        http_response_code(400);
    }

    error_log($e->getMessage());

    echo json_encode(
        [
            'success' => false,
            'error'   => 'Crawler-Anfrage fehlgeschlagen.'
        ],
        JSON_UNESCAPED_UNICODE
    );
}

/* ============================================================
 * Ende der Datei crawler.php
 * Version 1.1.0
 * ============================================================
 */