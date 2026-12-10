<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        crawler.php
 * Beschreibung: Webcrawler mit CLI- und Browsersteuerung
 *
 * Erstellt am:  10.12.2026
 * Geändert am:  10.12.2026
 * Version:      1.2.12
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
 * PHP 8.3, PDO, MySQL, cURL, DOM, mbstring
 * ============================================================
 *
 * Änderungshistorie:
 *
 * 1.2.12 - 10.12.2026
 *          Begrenzte Bilddaten, Messsitzung und Statusmeldungen.
 * 1.2.11 - 10.12.2026
 *          Bildauflösung ermitteln.
 * 1.2.10 - 10.12.2026
 *          Optionale robots.txt-Prüfung für autorisierte Webseiten.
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
 * 1.1.1 - 10.12.2026
 *         HTTP 429: Host für den Suchlauf sperren
 *         robots.txt-Abruffehler genauer protokollieren
 *         CLI-Fortschritt und Protokoll verbessert
 *
 * 1.2.9 - 10.12.2026
 *         Optionale Dateigrößenermittlung.
 * 1.2.3 - 10.12.2026
 *         Suchmodus ohne Suchwortfilter.
 *
 * 1.2.2 - 10.12.2026
 *         Suchlaufzuordnung auch für bekannte Medien.
 *
 * 1.2.1 - 10.12.2026
 *         Sichere robots.txt-Weiterleitungen bis zu fünf Sprüngen.
 *         Fehlende robots.txt (404/410) erlaubt Crawling.
 *
 * 1.2.0 - 10.12.2026
 *         Suchbegriffe, UND/ODER und Medientypfilter.
 *
 * 1.1.3 - 10.12.2026
 *         Validierte Suchparameter pro Suchlauf.
 *
 * 1.1.2 - 10.12.2026
 *         Kontrollierte Weiterleitungen und Retry-After
 *         HTTP 429/503 und Host-Ausschlussliste
 *
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';


/* ============================================================
 * Neuen Suchvorgang initialisieren
 * ============================================================ */

function crawler_settings(array $input = []): array
{
    $settings = [];
    foreach (['max_pages_per_run' => [1,1000], 'max_depth' => [0,5], 'delay_ms' => [1000,10000]] as $key => [$min,$max]) {
        $value = filter_var($input[$key] ?? cfg()[$key], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            throw new InvalidArgumentException('Ungültiger Suchparameter: ' . $key);
        }
        $settings[$key] = $value;
    }
    $raw = $input['keywords'] ?? '';
    $mode = $input['keyword_mode'] ?? 'none';
    $types = $input['media_types'] ?? 'Bild,MP4,Datei';
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8') ||
        mb_strlen($raw) > 500 || !in_array($mode, ['and','or','none'], true) ||
        !is_string($types)) {
        throw new InvalidArgumentException('Ungültige Suchfilter.');
    }
    $terms = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== '')));
    $types = array_values(array_unique(explode(',', $types)));
    if (count($terms) > 20 || array_diff($types, ['Bild','MP4','Datei'])) {
        throw new InvalidArgumentException('Ungültige Suchbegriffe oder Medientypen.');
    }
    $settings['respect_robots'] = ($input['respect_robots'] ?? '1') !== '0';
    $settings['measure_dimensions'] = ($input['measure_dimensions'] ?? '') === '1';
    $settings['measure_size'] = ($input['measure_size'] ?? '') === '1';
    $settings['keywords'] = implode(', ', $terms);
    $settings['keyword_mode'] = $mode;
    $settings['media_types'] = implode(',', $types);
    return $settings;
}

function crawler_init(
    bool $external = false, array $input = []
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

    $settings = crawler_settings($input);
    $pdo->exec('INSERT INTO search_runs () VALUES ()');
    $runId = $pdo->lastInsertId();

    return [
        'run_id'      => $runId,
        'settings'    => $settings,
        'running'     => count($queue) > 0,
        'started_at'  => time(),
        'finished_at' => null,
        'external'    => $external,
        'current_url' => '',
        'queue'       => $queue,
        'queued'      => $queued,
        'seen'        => [],
        'robots'      => [],
        'rate_limited_hosts' => [],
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

function crawler_excluded(string $host): bool
{
    $host = strtolower(rtrim($host, '.'));
    foreach ((array) (cfg()['excluded_domains'] ?? []) as $entry) {
        $entry = strtolower(trim((string) $entry, " .\t\r\n"));
        if ($entry !== '' && ($host === $entry || str_ends_with($host, '.' . $entry))) {
            return true;
        }
    }
    return false;
}

class CrawlerBlocked extends RuntimeException {}

function crawler_fetch(
    array &$state,
    string $url,
    int $maxBytes,
    bool $head = false,
    bool $prefix = false
): array
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));

    if (crawler_excluded($host) || isset($state['rate_limited_hosts'][$host])) {
        throw new CrawlerBlocked('Host ausgeschlossen oder vorübergehend gesperrt: ' . $host);
    }

    $delay = max(
        1000,
        (int) ($state['settings']['delay_ms'] ?? cfg()['delay_ms'])
    ) / 1000;

    $elapsed =
        microtime(true) - $state['last_request'];

    if ($elapsed < $delay) {

        usleep(
            (int) (($delay - $elapsed) * 1000000)
        );
    }

    try {

        $response = ($head || $prefix) ? safe_fetch_once($url, $maxBytes, $head, $prefix) : safe_fetch($url, $maxBytes);

        $code = (int) $response['status'];
        if (in_array($code, [429, 503], true)) {
            $state['rate_limited_hosts'][$host] = $code;
            $retry = $response['retry_after'] ?? null;
            crawler_log($state, 'HTTP ' . $code . ': Host für diesen Suchlauf gesperrt: ' . $host .
                ($retry === null ? '' : ' | Retry-After: ' . $retry . ' Sekunden'));
        }

        return $response;

    } finally {

        $state['last_request'] = microtime(true);
    }
}


/* Weiterleitungen einzeln abrufen, damit jeder Abruf gedrosselt wird. */
function crawler_fetch_page(array &$state, string $url, int $maxBytes): array
{
    $seen = [];
    $initialHost = parse_url($url, PHP_URL_HOST);
    for ($hop = 0; $hop <= 5; $hop++) {
        if (isset($seen[$url])) {
            throw new RuntimeException('Weiterleitungsschleife.');
        }
        $seen[$url] = true;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (crawler_excluded($host) || isset($state['rate_limited_hosts'][$host]) ||
            (!$state['external'] && $host !== $initialHost)) {
            throw new CrawlerBlocked('Weiterleitungsziel nicht erlaubt: ' . $url);
        }
        if (!robots_allows($url, $state)) {
            throw new CrawlerBlocked('robots.txt blockiert oder nicht verfügbar: ' . $url);
        }
        $response = crawler_fetch($state, $url, $maxBytes);
        if (!in_array((int) $response['status'], [301,302,303,307,308], true)) {
            return $response;
        }
        if ($hop === 5) throw new RuntimeException('Zu viele Weiterleitungen.');
        $locations = $response['headers']['location'] ?? [];
        if (count($locations) !== 1) throw new RuntimeException('Ungültiger Location-Header.');
        $location = $locations[0];
        if (preg_match('/[\x00-\x20\x7f]/', $location) || str_contains($location, chr(92))) {
            throw new RuntimeException('Ungültiges Weiterleitungsziel.');
        }
        $next = absolute_url($url, $location, false);
        if ($next === null || (str_starts_with($url, 'https://') && !str_starts_with($next, 'https://'))) {
            throw new CrawlerBlocked('Unsicheres Weiterleitungsziel.');
        }
        crawler_log($state, 'HTTP ' . $response['status'] . ' Weiterleitung: ' . $url . ' -> ' . $next);
        $url = $next;
    }
    throw new RuntimeException('Zu viele Weiterleitungen.');
}

/* ============================================================
 * robots.txt überprüfen
 * ============================================================ */

function robots_allows(
    string $url,
    array &$state
): bool
{
    if (($state['settings']['respect_robots'] ?? true) === false) return true;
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

            $robotsUrl = $origin . '/robots.txt';
            $visited = [];
            for ($hop = 0; ; $hop++) {
                if (isset($visited[$robotsUrl])) {
                    throw new RuntimeException('robots.txt: Weiterleitungsschleife.');
                }
                $visited[$robotsUrl] = true;
                $response = crawler_fetch($state, $robotsUrl, 512000);
                if (!in_array((int) $response['status'], [301,302,303,307,308], true)) {
                    break;
                }
                if ($hop >= 5) {
                    throw new RuntimeException('robots.txt: Zu viele Weiterleitungen.');
                }
                $locations = $response['headers']['location'] ?? [];
                if (count($locations) !== 1 ||
                    preg_match('/[\x00-\x20\x7f]/', $locations[0]) ||
                    str_contains($locations[0], chr(92))) {
                    throw new RuntimeException('robots.txt: Ungültiger Location-Header.');
                }
                $next = absolute_url($robotsUrl, $locations[0], false);
                if ($next === null ||
                    (str_starts_with($robotsUrl, 'https://') && !str_starts_with($next, 'https://'))) {
                    throw new CrawlerBlocked('robots.txt: Unsicheres Weiterleitungsziel.');
                }
                crawler_log($state, 'robots.txt: HTTP ' . $response['status'] . ' Weiterleitung: ' . $robotsUrl . ' -> ' . $next);
                $robotsUrl = $next;
            }

            $status = $response['status'];

            if ($status === 200) {

                $state['robots'][$origin] =
                    $response['body'];

            } elseif (
                $status === 404 ||
                $status === 410
            ) {

                $state['robots'][$origin] = '';
                crawler_log($state, 'robots.txt nicht vorhanden (HTTP ' . $status . '): Suche erlaubt - ' . $origin);

            } else {

                $state['robots'][$origin] = false;
                crawler_log($state, 'robots.txt: HTTP ' . $status . ' - ' . $origin);
            }

        } catch (Throwable $e) {

            // Bei nicht erreichbarer robots.txt
            // wird vorsichtshalber nicht gecrawlt.

            $state['robots'][$origin] = false;
            crawler_log($state, 'robots.txt nicht abrufbar: ' . $origin . ' - ' . $e->getMessage());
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

function crawler_matches(string $text, array $settings): bool
{
    if (($settings['keyword_mode'] ?? 'or') === 'none') return true;
    $terms = array_filter(array_map('trim', explode(',', $settings['keywords'] ?? '')), static fn($v) => $v !== '');
    if (!$terms) return true;
    $and = ($settings['keyword_mode'] ?? 'or') === 'and';
    foreach ($terms as $term) {
        $found = mb_stripos($text, $term, 0, 'UTF-8') !== false;
        if ($and && !$found) return false;
        if (!$and && $found) return true;
    }
    return $and;
}

function crawler_measure_dimensions(array &$state, string $url): bool
{
    $st=db()->prepare("SELECT id FROM media WHERE BINARY media_url=BINARY ? AND media_type='Bild' AND image_width IS NULL");
    $st->execute([$url]); $id=$st->fetchColumn();
    if (!$id) return false;
    try {
        $url=normalize_url($url);
        if (!$url || crawler_excluded((string)parse_url($url, PHP_URL_HOST)) || !robots_allows($url,$state)) return false;
        $limit=max(65536,min(8*1024*1024,(int)(cfg()['image_probe_bytes'] ?? 1024*1024)));
        $r=crawler_fetch($state,$url,$limit,false,true);
        if ($r['status']!==200) return false;
        $info=@getimagesizefromstring($r['body']);
        if (!$info || $info[0]<1 || $info[1]<1) return false;
        $st=db()->prepare('UPDATE media SET image_width=?, image_height=? WHERE id=? AND image_width IS NULL');
        $st->execute([$info[0],$info[1],$id]);
        return $st->rowCount()>0;
    } catch (Throwable $e) { crawler_log($state,'Bildauflösung nicht ermittelbar: '.$e->getMessage()); return false; }
}

function crawler_measure_size(array &$state, string $url): bool
{
    $st = db()->prepare('SELECT id FROM media WHERE BINARY media_url=BINARY ? AND file_size IS NULL');
    $st->execute([$url]);
    $id = $st->fetchColumn();
    if (!$id) return false;
    try {
        $url = normalize_url($url);
        if (!$url || crawler_excluded((string)parse_url($url, PHP_URL_HOST)) || !robots_allows($url, $state)) return false;
        $r = crawler_fetch($state, $url, 1024, true);
        $length = $r['headers']['content-length'] ?? [];
        $encoding = $r['headers']['content-encoding'] ?? [];
        if ($r['status'] !== 200 || count($length)!==1 || !ctype_digit($length[0]) ||
            ($encoding && $encoding !== ['identity'])) return false;
        $size = filter_var($length[0], FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if ($size === false) return false;
        $st = db()->prepare('UPDATE media SET file_size=? WHERE id=? AND file_size IS NULL');
        $st->execute([$size,$id]);
        return $st->rowCount()>0;
    } catch (Throwable $e) {
        crawler_log($state, 'Dateigröße nicht ermittelbar: '.$e->getMessage());
        return false;
    }
}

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

    $isNew = $statement->rowCount() > 0;
    if (!empty($state['run_id'])) {
        $link = db()->prepare('INSERT IGNORE INTO search_run_media (run_id, media_id)
            SELECT ?, id FROM media WHERE BINARY media_url = BINARY ?');
        $link->execute([$state['run_id'], $mediaUrl]);
    }

    if (!empty($state['settings']['measure_size'])) {
        $state['size_queue'][$mediaUrl] = true;
    }

    if ($kind === 'Bild' && !empty($state['settings']['measure_dimensions'])) $state['dimension_queue'][$mediaUrl]=true;
    // Nur neu hinzugekommene Dateien zählen.

    if ($isNew) {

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
    if ($item['depth'] >= (int) ($state['settings']['max_depth'] ?? cfg()['max_depth'])) {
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

    if (!$host || crawler_excluded($host)) {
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
        (int) ($state['settings']['max_pages_per_run'] ?? cfg()['max_pages_per_run'])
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
    $host = strtolower((string) $item['host']);

    try {
        $response = crawler_fetch_page($state, $url, 2000000);
        $url = $response['url'];
        $item['host'] = (string) parse_url($url, PHP_URL_HOST);
        $state['current_url'] = $url;
        $status = (int) $response['status'];
        if (in_array($status, [429, 503], true)) {
            throw new CrawlerBlocked('HTTP ' . $status . ': ' . $url);
        }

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

        // Sichtbaren Text und Metadaten einmal pro Seite erfassen.
        $context = [$title, rawurldecode($url)];
        foreach ($xpath->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::noscript or ancestor::template)] | //meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]/@content') as $part) {
            $context[] = $part->nodeValue;
        }
        $pageText = implode(' ', $context);
        $settings = $state['settings'] ?? [];
        $types = explode(',', $settings['media_types'] ?? 'Bild,MP4,Datei');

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

                if (crawler_excluded((string) parse_url($found, PHP_URL_HOST))) {
                    continue;
                }

                $extension = ext_of($found);

                $kind = media_kind($extension);

                if ($kind !== null) {

                    $element = $node->ownerElement;
                    $mediaText = implode(' ', [
                        rawurldecode($found),
                        $element->getAttribute('alt'),
                        $element->getAttribute('title'),
                        $element->textContent,
                        $pageText
                    ]);
                    if (in_array($kind, $types, true) && crawler_matches($mediaText, $settings)) {
                        crawler_save_media($state, $url, $found);
                    }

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

    } catch (CrawlerBlocked $e) {
        $state['blocked']++;
        crawler_log($state, 'Übersprungen: ' . $e->getMessage());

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
        (int) ($state['settings']['max_pages_per_run'] ?? cfg()['max_pages_per_run'])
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
        'settings'    => $state['settings'] ?? crawler_settings(),
        'dimension_pending' => count($state['dimension_queue'] ?? []),
        'size_pending' => count($state['size_queue'] ?? []),
        'external'    => $state['external'],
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

    echo "PHP WebSpider 1.2.11\n";
    echo "===================\n\n";

    $state = crawler_init(
        in_array('--external', $argv, true)
    );

    while ($state['running']) {

        $previous = $state['processed'];
        $previousLog = $state['log'];
        $next = $state['queue'][0]['url'] ?? '';
        if ($next !== '') {
            echo 'Bearbeite: ' . $next . "\n";
        }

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

            // Überlappung mit dem begrenzten Protokoll bestimmen.
            $overlap = min(count($previousLog), count($state['log']));
            while ($overlap > 0 &&
                array_slice($previousLog, -$overlap) !== array_slice($state['log'], 0, $overlap)) {
                $overlap--;
            }
            foreach (array_slice($state['log'], $overlap) as $entry) {
                echo $entry['time'] . ' ' . $entry['message'] . "\n";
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
            if (($_SESSION['measurement_until'] ?? 0)>time()) throw new RuntimeException('Messung zuerst stoppen.');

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
                crawler_init($external, $_POST);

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


        case 'measurement_stop':
            unset($_SESSION['measurement_until']);
            echo json_encode(['success'=>true]);
            exit;

        case 'dimension_step':
        case 'size_step':
            $dimensions = $action === 'dimension_step';
            $stateKey = $dimensions ? 'dimension_state' : 'size_state';
            $queueKey = $dimensions ? 'dimension_queue' : 'size_queue';
            $measure = $dimensions ? 'crawler_measure_dimensions' : 'crawler_measure_size';
            $manual = ($_POST['manual'] ?? '') === '1';
            if (!empty($_SESSION['crawler']['running'])) throw new RuntimeException('Spider zuerst stoppen.');
            if ($manual && ($_POST['reset'] ?? '') === '1') {
                $_SESSION[$stateKey] = ['settings'=>crawler_settings(['respect_robots'=>$_POST['respect_robots'] ?? '1']), 'robots'=>[], 'rate_limited_hosts'=>[], 'last_request'=>0.0, 'log'=>[], 'cursor'=>0];
            }
            if ($manual) {
                if (!isset($_SESSION[$stateKey])) throw new RuntimeException('Größenermittlung nicht gestartet.');
                $ms =& $_SESSION[$stateKey];
                $st=db()->prepare('SELECT id,media_url FROM media WHERE '.($dimensions ? "media_type='Bild' AND image_width IS NULL" : 'file_size IS NULL').' AND id>? ORDER BY id LIMIT 1');
                $st->execute([$ms['cursor']]);
                $row=$st->fetch();
                if ($row) { $ms['cursor']=$row['id']; $ok=$measure($ms,$row['media_url']); }
            } else {
                $ms =& $_SESSION['crawler'];
                $url=array_key_first($ms[$queueKey] ?? []);
                $row=$url!==null;
                if ($row) { unset($ms[$queueKey][$url]); $ok=$measure($ms,$url); }
            }
            if ($row) $_SESSION['measurement_until']=time()+60; else unset($_SESSION['measurement_until']);
            echo json_encode(['success'=>true,'more'=>(bool)$row,'measured'=>$ok??false]);
            exit;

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
 * Version 1.2.12
 * ============================================================
 */