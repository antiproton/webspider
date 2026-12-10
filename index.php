<?php
/**
 * Projekt: PHP WebSpider | Datei: index.php
 * Beschreibung: Browsersteuerung und Medienverwaltung
 * Erstellt am: 10.12.2026 | Geändert am: 10.12.2026
 * Version: 1.2.15 | Ersteller: ChatGPT / Dr. R. Urban
 * Copyright (c) 2026 Dr. R. Urban | Lizenz: MIT
 * SPDX-License-Identifier: MIT
 * Repository: https://github.com/antiproton/webspider
 * 1.0.0: Ersterstellung; 1.1.0: Browsersteuerung.
 * 1.1.1: Einstellbare Suchparameter, Statuswiederherstellung.
 * 1.2.0: Suchbegriffe, UND/ODER und Medientypfilter.
 * 1.2.2: Suchlaufansicht und Datenbankbereinigung.
 * 1.2.3: Expliziter Suchmodus ohne Suchwortfilter.
 * 1.2.4: Automatische AJAX-Aktualisierung der Medien und Statistik.
 * 1.2.5: Bildvorschau mit verzögertem Laden und vergrößerter Ansicht.
 * 1.2.6: Mehrfachauswahl und sequenzielle Sammeldownloads.
 * 1.2.7: Seitennavigation und neutrale Suchbegriffeingabe.
 * 1.2.8: Sortierung und Filter nach Dateiendung.
 * 1.2.9: Optionale Dateigrößenermittlung.
 * 1.2.10: Optionale robots.txt-Prüfung.
 * 1.2.11: Bildauflösung und Auflösungsfilter.
 * 1.2.12: Stabilitätsverbesserungen und Messstatus.
 * 1.2.13: ZIP-Mehrfachdownload.
 * 1.2.14: Gruppierte Medienverwaltung mit responsivem Layout.
 * 1.2.15: HTTP-Sicherheitsheader, Anmeldeschutz, Session-Timeout und Passwortanzeige.
 */
declare(strict_types=1);
require_once __DIR__.'/lib.php';
start_session();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' http: https:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$error = ''; $msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf();
    if (isset($_POST['login'])) {
        $error = admin_login_attempt(is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
        if ($error === '') {
            session_regenerate_id(true); $_SESSION['ok']=true; $_SESSION['last_activity']=time(); $_SESSION['csrf']=bin2hex(random_bytes(32));
            header('Location: index.php'); exit;
        }
    }
    if (isset($_POST['logout'])) { $_SESSION=[]; session_destroy(); header('Location: index.php'); exit; }
}
$logged = !empty($_SESSION['ok']);
$csrf=csrf_token();
if ($logged) {
    try { $pdo=db(); } catch(PDOException $ex) { error_log($ex->getMessage()); http_response_code(503); exit('Datenbankserver nicht erreichbar. MySQL in XAMPP überprüfen.'); }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        try {
            if (isset($_POST['clear_media']) || isset($_POST['clear_pages'])) {
                if (!empty($_SESSION['crawler']['running']) || ($_SESSION['measurement_until'] ?? 0)>time()) {
                    throw new RuntimeException('Bitte zuerst den Spider oder die Messung stoppen.');
                }
                if (isset($_POST['clear_media'])) {
                    $pdo->exec('DELETE FROM media');
                    $msg = 'Medieneinträge gelöscht. Heruntergeladene Dateien bleiben erhalten.';
                } else {
                    $pdo->exec('DELETE FROM pages');
                    $msg = 'Gespeicherte Webseiten gelöscht.';
                }
            }
            if (isset($_POST['add_seed'])) {
                $url=normalize_url((string)($_POST['url']??''));
                if (!$url) throw new RuntimeException('Ungültige Internetadresse.');
                $host=(string)parse_url($url,PHP_URL_HOST); assert_public_host($host);
                $st=$pdo->prepare('INSERT IGNORE INTO seeds(url,host) VALUES(?,?)'); $st->execute([$url,$host]);
                $msg=$st->rowCount()?'Startadresse gespeichert.':'Startadresse bereits vorhanden.';
            }
            if (isset($_POST['delete_seed'])) {
                $id=filter_var($_POST['delete_seed'],FILTER_VALIDATE_INT); if ($id>0) { $st=$pdo->prepare('DELETE FROM seeds WHERE id=?'); $st->execute([$id]); $msg='Startadresse gelöscht.'; }
            }
        } catch(Throwable $ex) { $msg=$ex->getMessage(); }
    }
    $q=is_string($_GET['q']??null)?trim($_GET['q']):''; $type=is_string($_GET['type']??null)?$_GET['type']:'';
    $scope = ($_GET['scope'] ?? '') === 'latest' ? 'latest' : 'all';
    $sql='SELECT * FROM media WHERE 1=1'; $args=[];
    if ($scope === 'latest') {
        $sql .= ' AND id IN (SELECT media_id FROM search_run_media WHERE run_id = (SELECT MAX(id) FROM search_runs))';
    }
    if ($q!=='') { $sql.=' AND (filename LIKE ? OR media_url LIKE ? OR page_url LIKE ?)'; $args=array_fill(0,3,'%'.$q.'%'); }
    if (in_array($type,['Bild','Datei','MP4'],true)) { $sql.=' AND media_type=?'; $args[]=$type; }
    $extensions = $pdo->query('SELECT DISTINCT extension FROM media ORDER BY extension')->fetchAll(PDO::FETCH_COLUMN);
    $extension = is_string($_GET['extension'] ?? null) ? $_GET['extension'] : '';
    if ($extension !== '' && in_array($extension, $extensions, true)) {
        $sql .= ' AND extension=?'; $args[] = $extension;
    } else { $extension = ''; }
    $minWidth=max(0,min(100000,(int)($_GET['min_width']??0)));
    $minHeight=max(0,min(100000,(int)($_GET['min_height']??0)));
    $excludeSmall=($_GET['exclude_small']??'')==='1';
    $landscape=($_GET['landscape']??'')==='1';
    if ($excludeSmall) { $sql.=" AND (media_type<>'Bild' OR (image_width>=? AND image_height>=?))"; $args[]=$minWidth; $args[]=$minHeight; }
    if ($landscape) $sql.=" AND media_type='Bild' AND image_width>image_height";
    $sortOptions = ['date'=>'discovered_at','name'=>'filename','size'=>'file_size'];
    $sort = is_string($_GET['sort'] ?? null) && isset($sortOptions[$_GET['sort']]) ? $_GET['sort'] : 'date';
    $direction = ($_GET['direction'] ?? '') === 'asc' ? 'asc' : 'desc';
    $order = ($sort === 'size' ? 'file_size IS NULL ASC, ' : '') . $sortOptions[$sort] . ' ' . strtoupper($direction) . ', id DESC';
    $perPage = filter_var($_GET['per_page'] ?? 50, FILTER_VALIDATE_INT);
    if (!in_array($perPage, [25,50,100], true)) $perPage = 50;
    $page = max(1, (int) filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT));
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM ('.$sql.') AS filtered_media');
    $countStmt->execute($args);
    $totalMatches = (int)$countStmt->fetchColumn();
    $pageCount = max(1, (int)ceil($totalMatches / $perPage));
    $page = min($page, $pageCount);
    $offset = ($page - 1) * $perPage;
    $st=$pdo->prepare($sql.' ORDER BY '.$order.' LIMIT '.$perPage.' OFFSET '.$offset); $st->execute($args); $items=$st->fetchAll();
    $seeds=$pdo->query('SELECT * FROM seeds ORDER BY id DESC')->fetchAll();
    $stats=$pdo->query("SELECT COUNT(*) total, COALESCE(SUM(media_type='Bild'),0) images, COALESCE(SUM(media_type='MP4'),0) videos, COALESCE(SUM(media_type='Datei'),0) files FROM media")->fetch();
}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PHP WebSpider 1.2.15</title>
<style>
*{box-sizing:border-box}body{font:15px Arial,sans-serif;background:#f0f3f7;color:#20242a;margin:0}.wrap{max-width:1250px;margin:25px auto;padding:0 16px}.panel{background:white;padding:22px;border-radius:10px;margin-bottom:18px;box-shadow:0 2px 12px #0001}h1{color:#185abc;margin:0}h2{margin-top:0;font-size:20px}.inline,.top{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.top{justify-content:space-between}input,select,button{padding:10px;border:1px solid #ccd2da;border-radius:6px;font:inherit}button{background:#185abc;color:white;border:0;cursor:pointer}button:disabled{opacity:.45;cursor:not-allowed}.start{background:#218838}.stop{background:#bd303d}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:12px;margin:15px 0}.stat{background:#f8fafc;border:1px solid #e0e5eb;border-radius:8px;padding:15px}.stat strong{display:block;color:#185abc;font-size:28px}.small{color:#687080;font-size:13px}.status{background:#eef3f8;padding:12px;border-radius:6px;overflow-wrap:anywhere}progress{width:100%;height:24px}pre{background:#17212b;color:#a6e3a1;padding:15px;height:240px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}fieldset{border:1px solid #ddd;border-radius:8px;margin:12px 0;padding:14px}fieldset label{display:grid;gap:5px}input[type=url]{flex:1;min-width:220px}table{width:100%;border-collapse:collapse}td,th{padding:12px;border-bottom:1px solid #eee;text-align:left}a{color:#185abc;overflow-wrap:anywhere}.tablewrap{overflow:auto}.login{max-width:400px;margin:10vh auto}footer{text-align:center;color:#687080;padding:15px}
.thumb{width:100px;height:76px;object-fit:contain;background:#eef3f8;border-radius:4px}.previewButton{background:transparent;padding:0;color:#185abc}.previewDialog{max-width:95vw;max-height:95vh;border:0;border-radius:10px;padding:18px}.previewDialog::backdrop{background:#000b}.previewDialog img{display:block;max-width:85vw;max-height:75vh;object-fit:contain;margin:12px auto}.previewDialog p{overflow-wrap:anywhere}

.mediaTools{display:grid;gap:8px;margin:16px 0 10px}
.toolGroup{display:grid;grid-template-columns:175px minmax(0,1fr);align-items:center;gap:8px 14px;padding:12px 14px;background:#f8fafc;border:1px solid #dce3eb;border-radius:8px}
.toolGroup h3{font-size:14px;margin:0;color:#34465b}
.toolActions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.toolActions button{min-height:38px;padding:8px 12px;border:1px solid transparent;font-size:14px}
.toolActions .secondary{background:white;color:#185abc;border-color:#b9c9dd}
.toolActions .secondary:not(:disabled):hover{background:#e8f0fe}
.toolActions button:disabled{background:#e8edf3;color:#697586;border-color:#dce3eb;opacity:1}
.toolActions button:focus-visible{outline:2px solid #185abc;outline-offset:3px}
.selectionInfo{font-size:13px;color:#46566b;margin-left:4px}
.toolStatus{grid-column:2;margin:0;overflow-wrap:anywhere}
.toolStatus:empty{display:none}
@media(max-width:700px){.toolGroup{grid-template-columns:1fr}.toolStatus{grid-column:1}.selectionInfo{margin-left:0}}
</style></head><body><main class="wrap">
<?php if (!$logged): ?>
<section class="panel login"><h1>PHP WebSpider</h1><p>Administrator-Anmeldung</p><p><?=e($error)?></p><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="password" id="loginPassword" name="password" autocomplete="current-password" required><label style="display:flex;align-items:center;gap:8px;margin:10px 0"><input type="checkbox" style="width:auto" onchange="document.getElementById('loginPassword').type=this.checked?'text':'password'"> Passwort anzeigen</label><button name="login" value="1">Anmelden</button></form></section>
<?php else: ?>
<section class="panel top"><div><h1>PHP WebSpider</h1><span class="small">Media Search Engine – Version 1.2.15</span></div><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><button name="logout" value="1">Abmelden</button></form></section>
<section class="panel" id="databaseStats"><h2>Datenbankstatistik</h2><div class="stats"><?php foreach(['total'=>'Medien insgesamt','images'=>'Bilder','videos'=>'MP4-Videos','files'=>'Dateien'] as $k=>$label): ?><div class="stat"><strong><?=(int)$stats[$k]?></strong><?=e($label)?></div><?php endforeach;?></div></section>
<section class="panel"><h2>Crawler-Steuerung</h2><div class="status" id="crawlerStatus">Spider bereit.</div><div class="stats"><?php foreach(['pages'=>'Webseiten','images'=>'Neue Bilder','videos'=>'Neue MP4-Videos','files'=>'Neue Dateien','errors'=>'Fehler','blocked'=>'Blockiert','pending'=>'Warteschlange'] as $k=>$label): ?><div class="stat"><strong id="<?=$k?>">0</strong><?=e($label)?></div><?php endforeach;?></div>
<strong>Suchfortschritt <span id="percent">0 %</span></strong><progress id="progressBar" max="100" value="0"></progress><p>Laufzeit: <strong id="elapsed">00:00:00</strong></p><p>Zuletzt bearbeitete Webseite:</p><div class="status" id="currentUrl">Keine</div>
<fieldset id="settings"><legend>Suchparameter</legend>
<label>Suchbegriffe (durch Komma getrennt)<input id="keywords" disabled type="text" maxlength="500" placeholder="Suchbegriffe eingeben"></label>
<p class="small">Ohne Suchbegriffe werden alle ausgewählten Medientypen erfasst.</p>
<div class="inline"><label>Suchmodus<select id="keyword_mode"><option value="none">KEIN – ohne Suchwortfilter</option><option value="or">ODER – mindestens ein Begriff</option><option value="and">UND – alle Begriffe</option></select></label>
<label style="display:block"><input type="checkbox" id="type_image" checked> Bilder</label>
<label style="display:block"><input type="checkbox" id="type_video" checked> MP4-Videos</label>
<label style="display:block"><input type="checkbox" id="type_file" checked> Dateien</label></div><hr><div class="inline">
<label>Maximale Seitenanzahl<input id="max_pages_per_run" type="number" min="1" max="1000" required value="<?=(int)cfg()['max_pages_per_run']?>"></label>
<label>Suchtiefe<input id="max_depth" type="number" min="0" max="5" required value="<?=(int)cfg()['max_depth']?>"></label>
<label>Wartezeit (Millisekunden)<input id="delay_ms" type="number" min="1000" max="10000" step="1" required value="<?=(int)cfg()['delay_ms']?>"></label>
<label><input type="checkbox" id="respect_robots" checked> robots.txt berücksichtigen</label><label><input type="checkbox" id="measure_dimensions"> Bildauflösung automatisch ermitteln</label><label><input type="checkbox" id="measure_size"> Dateigröße automatisch ermitteln</label><label style="display:block"><input type="checkbox" id="external"> Domainübergreifende Suche</label></div></fieldset>
<div class="inline"><button class="start" id="startButton" disabled>▶ Spider starten</button><button class="stop" id="stopButton" disabled>■ Spider stoppen</button><button id="refreshButton">Ergebnisse aktualisieren</button></div><h3>Live-Protokoll</h3><pre id="log">Spider bereit.</pre></section>
<section class="panel"><h2>Startadressen</h2><?php if($msg):?><p class="status"><?=e($msg)?></p><?php endif;?><form class="inline" method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="url" name="url" required placeholder="https://example.com/"><button name="add_seed" value="1">Hinzufügen</button></form><?php foreach($seeds as $s):?><div class="top" style="padding:10px 0"><span><?=e($s['url'])?></span><form method="post" class="delete-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><button class="stop" name="delete_seed" value="<?=(int)$s['id']?>">Löschen</button></form></div><?php endforeach;?></section>
<section class="panel"><h2>Datenbankverwaltung</h2>
<form method="post" class="inline" id="cleanupForm"><input type="hidden" name="csrf" value="<?=e($csrf)?>">
<button class="stop" name="clear_media" value="1" disabled>Medieneinträge löschen</button>
<button class="stop" name="clear_pages" value="1" disabled>Webseiten zurücksetzen</button></form>
<p class="small">Startadressen und heruntergeladene Dateien bleiben erhalten. Gelöschte Medieneinträge können nicht wiederhergestellt werden.</p></section>
<section class="panel" id="mediaPanel"><h2>Gefundene Medien</h2><form id="mediaFilters" method="get" class="inline"><select name="scope"><option value="all" <?= $scope==='all'?'selected':''?>>Alle Ergebnisse</option><option value="latest" <?= $scope==='latest'?'selected':''?>>Letzter Suchlauf</option></select><input name="q" value="<?=e($q)?>" placeholder="Suchbegriff oder Dateiname"><select name="type"><option value="">Alle Dateitypen</option><?php foreach(['Bild','Datei','MP4'] as $t):?><option <?= $type===$t?'selected':''?>><?=e($t)?></option><?php endforeach;?></select><label>Dateiendung <select name="extension"><option value="">Alle Endungen</option><?php foreach($extensions as $ext):?><option value="<?=e($ext)?>" <?=$extension===$ext?'selected':''?>><?=e(strtoupper($ext))?></option><?php endforeach;?></select></label><label>Sortieren nach <select name="sort"><?php foreach(['date'=>'Funddatum','name'=>'Dateiname','size'=>'Dateigröße'] as $key=>$label):?><option value="<?=$key?>" <?=$sort===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><label>Reihenfolge <select name="direction"><option value="desc" <?=$direction==='desc'?'selected':''?>>Absteigend</option><option value="asc" <?=$direction==='asc'?'selected':''?>>Aufsteigend</option></select></label><label>Medien pro Seite <select name="per_page"><?php foreach([25,50,100] as $n):?><option value="<?=$n?>" <?=$perPage===$n?'selected':''?>><?=$n?></option><?php endforeach;?></select></label><label>Mindestbreite <input type="number" name="min_width" min="0" max="100000" value="<?=$minWidth?>"></label><label>Mindesthöhe <input type="number" name="min_height" min="0" max="100000" value="<?=$minHeight?>"></label><label><input type="checkbox" name="exclude_small" value="1" <?=$excludeSmall?'checked':''?>> Kleine und unbekannte Bilder ausblenden</label><label><input type="checkbox" name="landscape" value="1" <?=$landscape?'checked':''?>> Nur Querformat</label><button>Suchen</button><a id="resetMediaFilters" href="index.php">Filter zurücksetzen</a></form><div class="mediaTools" aria-label="Medienverwaltung">
<section class="toolGroup" aria-labelledby="selectionHeading">
<h3 id="selectionHeading">Auswahl</h3>
<div class="toolActions"><button type="button" class="secondary" id="selectAllMedia" title="Alle auf dieser Seite angezeigten Dateien auswählen">✓ Alle angezeigten auswählen</button><button type="button" class="secondary" id="clearSelection">Auswahl aufheben</button><span id="selectionCount" class="selectionInfo" role="status">0 ausgewählt</span></div>
</section>
<section class="toolGroup" aria-labelledby="downloadHeading">
<h3 id="downloadHeading">Downloads</h3>
<div class="toolActions"><button type="button" id="batchDownload" disabled>↓ Einzeldownload</button><button type="button" id="zipDownload" disabled>↓ ZIP-Download</button><button type="button" class="stop" id="batchStop" disabled>Abbrechen</button></div>
<p id="batchStatus" class="small toolStatus" role="status"></p>
</section>
<section class="toolGroup" aria-labelledby="infoHeading">
<h3 id="infoHeading">Medieninformationen</h3>
<div class="toolActions"><button id="measureMissing" class="secondary" type="button" disabled>Dateigrößen ermitteln</button><button id="measureDimensions" class="secondary" type="button" disabled>Bildauflösungen ermitteln</button><button id="stopMeasure" class="stop" type="button" disabled>Messung stoppen</button></div>
<span id="sizeStatus" class="small toolStatus" role="status"></span>
</section>
</div><p id="mediaRefreshStatus" class="small" role="status"></p><p id="mediaCount" class="small">Treffer insgesamt: <?=$totalMatches?> | Angezeigt: <?=$totalMatches ? $offset+1 : 0?>–<?=$offset+count($items)?></p><div class="tablewrap"><table><thead><tr><th>Auswahl</th><th>Vorschau</th><th>Typ</th><th>Dateiname</th><th>Größe</th><th>Auflösung</th><th>Fundseite</th><th>Status</th><th>Aktion</th></tr></thead><tbody id="mediaRows"><?php foreach($items as $it):?><tr><td><input type="checkbox" class="mediaSelect" value="<?=(int)$it['id']?>" aria-label="Datei auswählen"></td><td><?php if($it['media_type']==='Bild' && ($previewUrl=normalize_url($it['media_url']))):?><button type="button" class="previewButton" data-preview="<?=e($previewUrl)?>" data-filename="<?=e($it['filename'])?>" title="Bild vergrößern"><img class="thumb" loading="lazy" decoding="async" referrerpolicy="no-referrer" src="<?=e($previewUrl)?>" alt="Vorschau"></button><?php else:?>–<?php endif;?></td><td><?=e($it['media_type'])?></td><td><?=e($it['filename'])?></td><td><?= $it['file_size']===null?'Unbekannt':number_format((float)$it['file_size']/1048576,2,',','.').' MiB'?></td><td><?= $it['media_type']!=='Bild'?'–':($it['image_width']===null?'Unbekannt':(int)$it['image_width'].' × '.(int)$it['image_height'])?></td><td><?php if($u=normalize_url($it['page_url'])):?><a href="<?=e($u)?>" target="_blank" rel="noopener noreferrer">Öffnen</a><?php endif;?></td><td><?=(int)$it['downloaded']===1?'Gespeichert':'Gefunden'?></td><td><a href="download.php?id=<?=(int)$it['id']?>">Download</a></td></tr><?php endforeach;?><?php if(!$items):?><tr><td colspan="9">Keine Medien gefunden.</td></tr><?php endif;?></tbody></table></div><nav id="mediaPagination" class="inline" style="margin-top:16px" aria-label="Seitennavigation" data-page="<?=$page?>"><?php foreach(['Erste Seite'=>1,'Zurück'=>max(1,$page-1),'Weiter'=>min($pageCount,$page+1),'Letzte Seite'=>$pageCount] as $label=>$target):?><?php if($label==='Weiter'):?><strong>Seite <?=$page?> von <?=$pageCount?></strong><?php endif;?><button type="button" data-page="<?=$target?>" <?=$target===$page?'disabled':''?>><?=e($label)?></button><?php endforeach;?></nav></section>
<dialog id="previewDialog" class="previewDialog"><div class="top"><strong id="previewFilename"></strong><button type="button" id="closePreview">Schließen</button></div><img id="previewImage" referrerpolicy="no-referrer" alt="Bildvorschau"><p id="previewError" role="status"></p></dialog>
<footer>PHP WebSpider 1.2.15 | Copyright 2026 Dr. R. Urban | MIT | <a href="https://github.com/antiproton/webspider">GitHub</a></footer>
<script>
'use strict';
const csrf=<?=json_encode($csrf,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
const $=id=>document.getElementById(id), keys=['max_pages_per_run','max_depth','delay_ms'];
let running=false,busy=false,stopRequested=false,timer=null,known=false;
let measuring=false, measureStop=false, sizePending=0, dimensionPending=0;
function buttons(){ $('measureDimensions').disabled=!known||running||busy||measuring; $('measureMissing').disabled=!known||running||busy||measuring; $('stopMeasure').disabled=!measuring; $('keywords').disabled=$('keyword_mode').value==='none'; for(const b of document.querySelectorAll('#cleanupForm button'))b.disabled=!known||running||busy||stopRequested||measuring||batchRunning; $('startButton').disabled=!known||running||busy||stopRequested||measuring; $('stopButton').disabled=!running||stopRequested; $('settings').disabled=!known||running||busy||stopRequested||measuring; }
async function request(action,params={}){const r=await fetch('crawler.php',{method:'POST',credentials:'same-origin',cache:'no-store',body:new URLSearchParams({csrf,action,...params})});let j;try{j=await r.json()}catch{throw Error('Keine gültige JSON-Antwort. HTTP '+r.status)}if(!r.ok||!j.success)throw Error(j.error||'HTTP '+r.status);return j.status;}
function render(s){known=true;running=!!s?.running;sizePending=s?.size_pending??0;dimensionPending=s?.dimension_pending??0;if(!s){$('crawlerStatus').textContent='Spider bereit.';return;}for(const k of ['pages','images','videos','files','errors','blocked','pending'])$(k).textContent=s[k]??0;const p=Math.min(100,Math.max(0,Number(s.progress)||0));$('progressBar').value=p;$('percent').textContent=p+' %';const t=Math.max(0,Number(s.elapsed)||0);$('elapsed').textContent=[Math.floor(t/3600),Math.floor(t/60)%60,Math.floor(t)%60].map(n=>String(n).padStart(2,'0')).join(':');$('currentUrl').textContent=s.current_url||'Keine';$('crawlerStatus').textContent=stopRequested?'Spider wird gestoppt ...':running?'Spider läuft ...':'Suchvorgang beendet.';if(s.settings){$('measure_dimensions').checked=!!s.settings.measure_dimensions;$('respect_robots').checked=s.settings.respect_robots!==false;$('measure_size').checked=!!s.settings.measure_size;for(const k of keys)$(k).value=s.settings[k];$('keywords').value=s.settings.keywords??'';$('keyword_mode').value=s.settings.keyword_mode??'or';const types=(s.settings.media_types??'Bild,MP4,Datei').split(',');for(const [id,type] of Object.entries({type_image:'Bild',type_video:'MP4',type_file:'Datei'}))$(id).checked=types.includes(type);}if(typeof s.external==='boolean')$('external').checked=s.external;if(Array.isArray(s.log)){$('log').textContent=s.log.map(x=>'['+x.time+'] '+x.message).join('\n');$('log').scrollTop=$('log').scrollHeight;}}
$('mediaRows').addEventListener('click',e=>{
    const b=e.target.closest('button[data-preview]');
    if(!b)return;
    $('previewFilename').textContent=b.dataset.filename;
    $('previewError').textContent='';
    $('previewImage').src=b.dataset.preview;
    $('previewDialog').showModal();
});
$('previewImage').onerror=()=>{$('previewError').textContent='Bild konnte nicht geladen werden. Der Download kann separat versucht werden.';};
$('closePreview').onclick=()=>$('previewDialog').close();
$('previewDialog').addEventListener('close',()=>{$('previewImage').removeAttribute('src');});
const selectedMedia=new Set();
let batchRunning=false,batchCancelled=false,batchController=null;
function syncSelection(){
    for(const c of $('mediaRows').querySelectorAll('.mediaSelect'))c.checked=selectedMedia.has(c.value);
    $('selectionCount').textContent=selectedMedia.size+' ausgewählt';
    $('batchDownload').disabled=batchRunning||!selectedMedia.size;
    $('zipDownload').disabled=batchRunning||!selectedMedia.size;
    $('batchStop').disabled=!batchRunning;
}
$('mediaRows').addEventListener('change',e=>{
    if(!e.target.matches('.mediaSelect'))return;
    if(e.target.checked)selectedMedia.add(e.target.value);else selectedMedia.delete(e.target.value);
    syncSelection();
});
$('selectAllMedia').onclick=()=>{for(const c of $('mediaRows').querySelectorAll('.mediaSelect'))selectedMedia.add(c.value);syncSelection();};
$('clearSelection').onclick=()=>{selectedMedia.clear();syncSelection();};
$('zipDownload').onclick=()=>{
    if(batchRunning||!selectedMedia.size)return;
    const ids=[...selectedMedia];
    if(!confirm(ids.length+' Dateien als ZIP herunterladen? Die Erstellung kann einige Minuten dauern.'))return;
    const form=document.createElement('form');form.method='POST';form.action='download_zip.php';form.target='_blank';
    for(const [name,value] of Object.entries({csrf,ids:JSON.stringify(ids)})){const i=document.createElement('input');i.type='hidden';i.name=name;i.value=value;form.append(i);}
    document.body.append(form);form.submit();form.remove();
    $('batchStatus').textContent='ZIP-Erstellung angefordert. Download oder Fehlermeldung im neuen Tab.';
};
$('batchStop').onclick=()=>{batchCancelled=true;batchController?.abort();};
$('batchDownload').onclick=async()=>{
    if(batchRunning||!selectedMedia.size)return;
    const ids=[...selectedMedia];
    if(!confirm(ids.length+' Dateien einzeln herunterladen? Der Browser kann eine Freigabe für mehrere Downloads verlangen.'))return;
    batchRunning=true;batchCancelled=false;syncSelection();buttons();
    let ok=0,failed=0;
    try{
        for(let i=0;i<ids.length&&!batchCancelled;i++){
            const id=ids[i];
            $('batchStatus').textContent='Download '+(i+1)+' / '+ids.length+' – erfolgreich: '+ok+', Fehler: '+failed;
            batchController=new AbortController();
            try{
                const r=await fetch('download.php?id='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store',signal:batchController.signal});
                const disposition=r.headers.get('Content-Disposition')||'';
                if(!r.ok||!disposition.toLowerCase().startsWith('attachment'))throw Error('HTTP '+r.status);
                const blob=await r.blob();
                if(batchCancelled)break;
                const name=disposition.match(/filename="([^"]+)"/i)?.[1]||('download_'+id);
                const url=URL.createObjectURL(blob);
                const a=document.createElement('a');a.href=url;a.download=name;document.body.append(a);a.click();a.remove();
                setTimeout(()=>URL.revokeObjectURL(url),1000);
                selectedMedia.delete(id);ok++;
            }catch(e){if(!batchCancelled)failed++;}
            finally{batchController=null;syncSelection();}
            if(!batchCancelled)await new Promise(resolve=>setTimeout(resolve,1500));
        }
    }finally{
        batchRunning=false;syncSelection();buttons();
        $('batchStatus').textContent=(batchCancelled?'Abgebrochen':'Beendet')+': '+ok+' Downloads ausgelöst, '+failed+' Fehler. Nicht abgeschlossene Dateien bleiben ausgewählt.';
        refreshMedia(true);
    }
};
let mediaBusy=false, mediaPending=false, lastMediaRefresh=0;
let activeFilters=new URLSearchParams(new FormData($('mediaFilters')));
activeFilters.set('page',$('mediaPagination').dataset.page);
$('mediaPagination').addEventListener('click',e=>{const b=e.target.closest('button[data-page]');if(!b||b.disabled)return;activeFilters.set('page',b.dataset.page);refreshMedia(true);});
async function refreshMedia(force=false){
    if(mediaBusy){if(force)mediaPending=true;return;}
    if(!force && Date.now()-lastMediaRefresh<3000)return;
    mediaBusy=true;
    const filters=activeFilters.toString();
    try{
        const r=await fetch('index.php?'+filters,{credentials:'same-origin',cache:'no-store'});
        if(!r.ok)throw Error('HTTP '+r.status);
        const doc=new DOMParser().parseFromString(await r.text(),'text/html');
        for(const id of ['databaseStats','mediaCount','mediaRows','mediaPagination'])if(!doc.getElementById(id))throw Error('Keine gültige Ergebnisantwort');
        if(filters===activeFilters.toString()){
            for(const id of ['databaseStats','mediaCount','mediaRows','mediaPagination'])$(id).replaceChildren(...Array.from(doc.getElementById(id).childNodes).map(n=>document.importNode(n,true)));
            $('mediaPagination').dataset.page=doc.getElementById('mediaPagination').dataset.page;
            activeFilters.set('page',$('mediaPagination').dataset.page);
            const extSelect=$('mediaFilters').elements.extension;
            const pendingExt=extSelect.value;
            const freshExt=doc.getElementById('mediaFilters').elements.extension;
            extSelect.replaceChildren(...Array.from(freshExt.options).map(n=>document.importNode(n,true)));
            extSelect.value=pendingExt;
            if(extSelect.selectedIndex<0)extSelect.value='';
            syncSelection();
            $('mediaRefreshStatus').textContent='Aktualisiert: '+new Date().toLocaleTimeString('de-DE');
            lastMediaRefresh=Date.now();
        }
    }catch(e){$('mediaRefreshStatus').textContent='Aktualisierung fehlgeschlagen: '+e.message;}
    finally{mediaBusy=false;if(mediaPending){mediaPending=false;refreshMedia(true);}}
}
async function measureSizes(manual,dimensions=false){
 if(measuring)return;if(manual&&!$('respect_robots').checked&&!confirm('robots.txt nur bei eigenen oder ausdrücklich freigegebenen Webseiten ignorieren. Fortfahren?'))return;measuring=true;measureStop=false;buttons();let n=0,ok=0;
 try{while(!measureStop){const r=await fetch('crawler.php',{method:'POST',credentials:'same-origin',body:new URLSearchParams({csrf,action:dimensions?'dimension_step':'size_step',manual:manual?'1':'0',respect_robots:$('respect_robots').checked?'1':'0',reset:n===0?'1':'0'})});const j=await r.json();if(!r.ok||!j.success)throw Error('HTTP '+r.status);if(!j.more){$('sizeStatus').textContent='Beendet: '+n+' geprüft, '+ok+' ermittelt.';if(!manual){if(dimensions)dimensionPending=0;else sizePending=0;}break;}n++;if(j.measured)ok++;$('sizeStatus').textContent=n+' geprüft, '+ok+(dimensions?' Auflösungen ermittelt':' Größen ermittelt');refreshMedia();}}catch(e){$('sizeStatus').textContent='Fehler: '+e.message;}finally{try{await fetch('crawler.php',{method:'POST',credentials:'same-origin',body:new URLSearchParams({csrf,action:'measurement_stop'})});}catch(e){}measuring=false;buttons();refreshMedia(true);}
}
$('measureMissing').onclick=()=>measureSizes(true);
$('measureDimensions').onclick=()=>measureSizes(true,true);
$('stopMeasure').onclick=()=>{measureStop=true;};
function schedule(){clearTimeout(timer);if(known&&running&&!stopRequested)timer=setTimeout(()=>run('step'),100);}
async function run(action,params={}){if(busy)return;busy=true;buttons();try{render(await request(action,params));refreshMedia(!running||action==='start'||action==='stop');if(action==='stop'){stopRequested=false;$('crawlerStatus').textContent='Spider gestoppt.';}}catch(e){known=false;running=false;stopRequested=false;$('crawlerStatus').textContent='Fehler: '+e.message+' – Seite neu laden.';$('log').textContent+='\nFEHLER: '+e.message;}finally{busy=false;buttons();if(stopRequested&&known){run('stop');}else {schedule();if(!running&&action!=='stop'&&known){(async()=>{if(sizePending)await measureSizes(false);if(dimensionPending&&!measureStop)await measureSizes(false,true);})();}}}}
$('keyword_mode').onchange=buttons;
$('startButton').onclick=()=>{if(!$('respect_robots').checked&&!confirm('robots.txt nur bei eigenen oder ausdrücklich freigegebenen Webseiten ignorieren. Fortfahren?'))return;for(const k of keys)if(!$(k).reportValidity())return;const types=Object.entries({type_image:'Bild',type_video:'MP4',type_file:'Datei'}).filter(([id])=>$(id).checked).map(([,type])=>type);if(!types.length){alert('Bitte mindestens einen Medientyp auswählen.');return;}if($('keyword_mode').value!=='none' && $('keywords').value.split(',').filter(x=>x.trim()).length>20){alert('Maximal 20 Suchbegriffe eingeben.');return;}run('start',{...Object.fromEntries(keys.map(k=>[k,$(k).value])),keywords:$('keyword_mode').value==='none'?'':$('keywords').value,keyword_mode:$('keyword_mode').value,media_types:types.join(','),respect_robots:$('respect_robots').checked?'1':'0',measure_dimensions:$('measure_dimensions').checked?'1':'0',measure_size:$('measure_size').checked?'1':'0',external:$('external').checked?'1':'0'});};
$('stopButton').onclick=()=>{stopRequested=true;clearTimeout(timer);$('crawlerStatus').textContent='Spider wird gestoppt ...';buttons();if(!busy)run('stop');};
$('refreshButton').onclick=()=>refreshMedia(true);
$('mediaFilters').onsubmit=e=>{e.preventDefault();activeFilters=new URLSearchParams(new FormData($('mediaFilters')));refreshMedia(true);};
$('resetMediaFilters').onclick=e=>{e.preventDefault();const f=$('mediaFilters');f.elements.scope.value='all';f.elements.q.value='';f.elements.type.value='';f.elements.per_page.value='50';f.elements.extension.value='';f.elements.sort.value='date';f.elements.direction.value='desc';f.elements.min_width.value='0';f.elements.min_height.value='0';f.elements.exclude_small.checked=false;f.elements.landscape.checked=false;activeFilters=new URLSearchParams(new FormData(f));refreshMedia(true);};$('cleanupForm').onsubmit=e=>confirm(e.submitter?.name==='clear_media'?'Wirklich alle Medieneinträge löschen?':'Wirklich alle gespeicherten Webseiten löschen?');document.querySelectorAll('.delete-form').forEach(f=>f.onsubmit=()=>confirm('Startadresse wirklich löschen?'));run('status');
</script><?php endif;?></main></body></html>
