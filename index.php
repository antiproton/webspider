<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
start_session();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    if (hash_equals((string)cfg()['admin_password'], (string)($_POST['password'] ?? ''))) {
        session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['csrf'] = bin2hex(random_bytes(32));
        header('Location: index.php'); exit;
    } else $error = 'Passwort falsch.';
}
if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: index.php'); exit; }
if (empty($_SESSION['ok'])):
?>
<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebSpider Login</title>
<style>body{font:16px Arial;background:#f3f5f8;display:grid;place-items:center;min-height:90vh}.box{background:white;padding:28px;border-radius:12px;width:min(360px,90%);box-shadow:0 4px 24px #0001}input,button{box-sizing:border-box;width:100%;padding:12px;margin-top:12px}</style>
<div class="box"><h2>WebSpider</h2><p>Administrator-Anmeldung</p><?= $error ? '<p style="color:#b00">'.e($error).'</p>' : '' ?><form method="post"><input type="password" name="password" placeholder="Admin-Passwort" required><button name="login" value="1">Anmelden</button></form></div>
<?php exit; endif;
require_login();
$pdo = db(); $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (isset($_POST['add_seed'])) {
        $url = normalize_url((string)($_POST['url'] ?? ''));
        if (!$url) $msg = 'Bitte eine gültige http://- oder https://-Adresse eingeben.';
        else {
            try {
                $host = strtolower((string)parse_url($url, PHP_URL_HOST)); assert_public_host($host);
                $st=$pdo->prepare('INSERT IGNORE INTO seeds(url,host) VALUES(?,?)'); $st->execute([$url,$host]);
                $msg='Startadresse gespeichert. Den Crawler anschließend per CLI starten.';
            } catch(Throwable $e) { $msg='Fehler: '.$e->getMessage(); }
        }
    }
}
$q = trim((string)($_GET['q'] ?? ''));
$type = (string)($_GET['type'] ?? '');
$sql = 'SELECT * FROM media WHERE 1=1'; $args=[];
if ($q !== '') { $sql .= ' AND (filename LIKE ? OR media_url LIKE ? OR page_url LIKE ?)'; $like='%'.$q.'%'; array_push($args,$like,$like,$like); }
if (in_array($type,['Bild','Datei','MP4'],true)) { $sql .= ' AND media_type=?'; $args[]=$type; }
$sql .= ' ORDER BY discovered_at DESC LIMIT 300';
$st=$pdo->prepare($sql); $st->execute($args); $items=$st->fetchAll();
$seeds=$pdo->query('SELECT * FROM seeds ORDER BY id DESC')->fetchAll();
?><!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebSpider</title>
<style>
body{font:15px Arial;margin:0;background:#f4f6f9;color:#20242a}.wrap{max-width:1100px;margin:28px auto;padding:0 16px}.top,.panel{background:#fff;padding:20px;border-radius:12px;margin-bottom:16px;box-shadow:0 2px 12px #0000000a}.top{display:flex;justify-content:space-between;align-items:center}input,select,button{padding:10px;border:1px solid #ccd2da;border-radius:7px}button{background:#185abc;color:#fff;border:0;cursor:pointer}form.inline{display:flex;gap:8px;flex-wrap:wrap}form.inline input[type=url]{flex:1;min-width:240px}.msg{color:#14532d}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:10px;border-bottom:1px solid #eee;vertical-align:top}a{color:#185abc;overflow-wrap:anywhere}.small{color:#687080;font-size:12px}
</style><div class="wrap">
<div class="top"><div><h1>WebSpider</h1><div class="small">Öffentliche Medien finden – kontrollierter, domainbegrenzter Crawler</div></div><a href="?logout=1">Abmelden</a></div>
<div class="panel"><h2>Startadresse hinzufügen</h2><p>Eine öffentliche Webseite eintragen. Der Spider folgt Links nur innerhalb derselben Domain.</p>
<?php if($msg): ?><p class="msg"><?=e($msg)?></p><?php endif; ?>
<form class="inline" method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="url" name="url" placeholder="https://example.org/" required><button name="add_seed" value="1">Hinzufügen</button></form>
<h3>Startadressen</h3><?php if(!$seeds): ?><p>Noch keine Startadresse vorhanden.</p><?php else: ?><ul><?php foreach($seeds as $s): ?><li><?=e($s['url'])?></li><?php endforeach; ?></ul><?php endif; ?>
<p><b>Crawler starten:</b> Im Server-Terminal im Projektordner <code>php crawler.php</code> ausführen. Auf Webhosting ggf. als Cronjob, sofern CLI-PHP erlaubt ist.</p>
</div>
<div class="panel"><h2>Gefundene Medien</h2><form class="inline" method="get"><input name="q" value="<?=e($q)?>" placeholder="Suchbegriff oder Dateiname"><select name="type"><option value="">Alle Typen</option><?php foreach(['Bild','Datei','MP4'] as $t): ?><option <?= $type===$t?'selected':'' ?>><?=e($t)?></option><?php endforeach; ?></select><button>Suchen</button></form>
<div class="tablewrap"><table><thead><tr><th>Typ</th><th>Datei</th><th>Fundseite</th><th>Aktion</th></tr></thead><tbody>
<?php foreach($items as $it): ?><tr><td><?=e($it['media_type'])?></td><td><?=e($it['filename'])?><div class="small"><?=e(strtoupper($it['extension']))?></div></td><td><a href="<?=e($it['page_url'])?>" target="_blank" rel="noopener noreferrer">Fundseite</a></td><td><a href="download.php?id=<?=(int)$it['id']?>">Download</a></td></tr><?php endforeach; ?>
<?php if(!$items): ?><tr><td colspan="4">Keine Treffer. Erst Startadresse hinzufügen und Crawler starten.</td></tr><?php endif; ?>
</tbody></table></div></div></div></html>
