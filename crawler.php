<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

/*
 * CLI only: php crawler.php
 * Seeds are explicitly supplied by the administrator. The crawler stays on
 * each seed's hostname and obeys robots.txt Disallow rules for the user-agent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Nur über CLI ausführbar.\n"); }

$pdo = db();
$c = cfg();
$seeds = $pdo->query('SELECT url, host FROM seeds ORDER BY id')->fetchAll();
$queue = [];
foreach ($seeds as $s) $queue[] = ['url'=>$s['url'], 'host'=>$s['host'], 'depth'=>0];
$seen = [];
$pages = 0;

function robots_allows(string $url): bool {
    static $cache = [];
    $p = parse_url($url); $origin = $p['scheme'].'://'.$p['host'].(isset($p['port'])?':'.$p['port']:'');
    if (!array_key_exists($origin, $cache)) {
        try {
            $r = safe_fetch($origin . '/robots.txt', 256_000);
            $cache[$origin] = $r['status'] === 200 ? $r['body'] : '';
        } catch (Throwable $e) { $cache[$origin] = ''; }
    }
    $ua = strtolower(parse_url(cfg()['user_agent'], PHP_URL_HOST) ?: 'webspider');
    $active = false;
    foreach (preg_split('/\r\n|\r|\n/', $cache[$origin]) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if (preg_match('/^user-agent:\s*(.*)$/i', $line, $m)) { $active = ($m[1] === '*' || str_contains(strtolower(cfg()['user_agent']), strtolower($m[1]))); continue; }
        if ($active && preg_match('/^disallow:\s*(.*)$/i', $line, $m) && $m[1] !== '' && str_starts_with((string)parse_url($url, PHP_URL_PATH), $m[1])) return false;
    }
    return true;
}

while ($queue && $pages < (int)$c['max_pages_per_run']) {
    $item = array_shift($queue); $url = $item['url'];
    if (isset($seen[$url])) continue;
    $seen[$url] = true;
    if ((string)parse_url($url, PHP_URL_HOST) !== $item['host']) continue;
    if (!robots_allows($url)) { echo "robots.txt blockiert: $url\n"; continue; }
    try {
        $r = safe_fetch($url, 2_000_000);
        if ($r['status'] < 200 || $r['status'] >= 300 || !str_contains(strtolower($r['content_type']), 'text/html')) continue;
        $dom = new DOMDocument();
        @$dom->loadHTML($r['body']);
        $xp = new DOMXPath($dom);
        $title = trim($xp->evaluate('string(//title)'));
        $st = $pdo->prepare('INSERT INTO pages(url,host,title,status_code) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),status_code=VALUES(status_code),crawled_at=CURRENT_TIMESTAMP');
        $st->execute([$url,$item['host'],mb_substr($title,0,500),$r['status']]);
        $pages++;

        $links = $xp->query('//*[@href]/@href | //*[@src]/@src');
        foreach ($links as $node) {
            $found = absolute_url($url, $node->nodeValue);
            if (!$found) continue;
            $ext = ext_of($found); $kind = media_kind($ext);
            if ($kind && in_array($ext, $c['allowed_extensions'], true)) {
                $filename = basename((string)parse_url($found, PHP_URL_PATH)) ?: 'download.' . $ext;
                $ins = $pdo->prepare('INSERT IGNORE INTO media(page_url,media_url,filename,extension,media_type) VALUES(?,?,?,?,?)');
                $ins->execute([$url,$found,mb_substr($filename,0,255),$ext,$kind]);
            } elseif ($item['depth'] < (int)$c['max_depth'] && (string)parse_url($found, PHP_URL_HOST) === $item['host'] && str_contains(strtolower((string)parse_url($found, PHP_URL_PATH)), '.php') === false) {
                $queue[] = ['url'=>$found,'host'=>$item['host'],'depth'=>$item['depth']+1];
            }
        }
        echo "OK $url\n";
        usleep((int)$c['delay_ms'] * 1000);
    } catch (Throwable $e) { echo "FEHLER $url: ".$e->getMessage()."\n"; }
}
echo "Fertig. Seiten verarbeitet: $pages\n";
