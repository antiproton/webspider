<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require_login();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('Ungültige ID.'); }
$st=db()->prepare('SELECT * FROM media WHERE id=?'); $st->execute([$id]); $m=$st->fetch();
if (!$m) { http_response_code(404); exit('Datei nicht gefunden.'); }
$c=cfg();
if (!in_array($m['extension'], $c['allowed_extensions'], true)) { http_response_code(403); exit('Dateityp nicht erlaubt.'); }
try {
    $r=safe_fetch($m['media_url'], (int)$c['max_download_bytes']);
    if ($r['status'] < 200 || $r['status'] >= 300) throw new RuntimeException('HTTP-Status '.$r['status']);
    $dir=$c['download_dir'];
    if (!is_dir($dir) && !mkdir($dir,0750,true)) throw new RuntimeException('Download-Ordner konnte nicht angelegt werden.');
    $name=preg_replace('/[^A-Za-z0-9._-]/','_',basename($m['filename']));
    if ($name==='' || $name==='.' || $name==='..') $name='download.'.$m['extension'];
    $path=$dir.'/'.$id.'_'.$name;
    if (file_put_contents($path,$r['body'],LOCK_EX)===false) throw new RuntimeException('Speichern fehlgeschlagen.');
    $up=db()->prepare('UPDATE media SET downloaded=1,file_size=? WHERE id=?'); $up->execute([strlen($r['body']),$id]);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="'.basename($path).'"');
    header('Content-Length: '.filesize($path));
    readfile($path);
} catch(Throwable $e) { http_response_code(502); echo 'Download fehlgeschlagen: '.e($e->getMessage()); }
