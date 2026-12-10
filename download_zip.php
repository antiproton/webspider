<?php
/**
 * PHP WebSpider – ZIP-Mehrfachdownload
 * Version: 1.0.1 | Erstellt/Geändert: 10.12.2026
 * Ersteller: ChatGPT / Dr. R. Urban
 * Copyright (c) 2026 Dr. R. Urban
 * SPDX-License-Identifier: MIT
 * 1.0.1: Kompatible Array-Prüfung ohne array_is_list().
 * 1.0.0: Begrenzter ZIP-Download mit Fehlerbericht.
 */
declare(strict_types=1);
require_once __DIR__.'/download_lib.php';
start_session();
require_login();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Nur POST erlaubt.'); }
check_csrf();
session_write_close();
if (!class_exists('ZipArchive')) { http_response_code(503); exit('PHP-Erweiterung zip fehlt.'); }
$c=cfg();
$maxFiles=max(1,min(200,(int)($c['zip_max_files']??50)));
$maxBytes=max(1,min(1024*1024*1024,(int)($c['zip_max_bytes']??500*1024*1024)));
$ids=json_decode(is_string($_POST['ids']??null)?$_POST['ids']:'',true);
if (!is_array($ids)||array_keys($ids)!==range(0,count($ids)-1)||!count($ids)||count($ids)>$maxFiles) { http_response_code(400); exit('Ungültige Auswahl oder zu viele Dateien.'); }
foreach($ids as $id) if (!is_string($id)||!ctype_digit($id)||!filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])) { http_response_code(400); exit('Ungültige Datei-ID.'); }
$ids=array_unique($ids);
$dir=null;$zip=null;$opened=false;$files=[];$locks=[];$errors=[];$total=0;$added=0;
ignore_user_abort(true);
try {
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'webspider_'.bin2hex(random_bytes(16));
    if (!mkdir($dir,0700)) throw new RuntimeException('Temporäres Verzeichnis nicht verfügbar.');
    $archive=$dir.DIRECTORY_SEPARATOR.'archive.zip';
    $zip=new ZipArchive();
    if ($zip->open($archive,ZipArchive::CREATE|ZipArchive::EXCL)!==true) throw new RuntimeException('ZIP konnte nicht erstellt werden.');
    $opened=true;
    $st=db()->prepare('SELECT * FROM media WHERE id=?');
    $deadline=microtime(true)+max(30,min(900,(int)($c['zip_timeout']??300)));
    foreach($ids as $id) {
        if (microtime(true)>=$deadline || connection_aborted()) { $errors[]='ID '.$id.': Zeitlimit oder Abbruch.'; continue; }
        $lock=null;
        try {
            $st->execute([$id]);$m=$st->fetch();
            if (!$m) throw new RuntimeException('Nicht gefunden.');
            $ext=strtolower((string)$m['extension']);
            if (!preg_match('/^[a-z0-9]{1,10}$/D',$ext)||!in_array($ext,$c['allowed_extensions'],true)) throw new RuntimeException('Dateityp nicht erlaubt.');
            $name=trim(substr((string)preg_replace('/[^A-Za-z0-9_-]/','_',pathinfo(basename(str_replace(chr(92),'/',(string)$m['filename'])),PATHINFO_FILENAME)),0,120),'_-');
            $name=$id.'_'.($name===''?'download':$name).'.'.$ext;
            $remaining=min((int)$c['max_download_bytes'],$maxBytes-$total);
            if ($remaining<1) throw new RuntimeException('Archivgrenze erreicht.');
            $cache=rtrim((string)$c['download_dir'],'/'.chr(92)).DIRECTORY_SEPARATOR;
            $path=$cache.$name;
            if (is_dir($cache)) {
                $lock=fopen($cache.$id.'.lock','c');
                if (!$lock||!flock($lock,LOCK_SH|LOCK_NB)) throw new RuntimeException('Datei wird gerade verarbeitet.');
            }
            clearstatcache(true,$path);
            $size=is_file($path)?filesize($path):false;
            if ((int)$m['downloaded']===1 && $size!==false && $size>0 && $m['file_size']!==null && $size===(int)$m['file_size']) {
                if ($size>$remaining) throw new RuntimeException('Archivgrenze erreicht.');
            } else {
                if (is_resource($lock)) {flock($lock,LOCK_UN);fclose($lock);$lock=null;}
                $url=normalize_url((string)$m['media_url']);
                if (!$url) throw new RuntimeException('Ungültige URL.');
                $host=strtolower((string)parse_url($url,PHP_URL_HOST));
                foreach(($c['excluded_domains']??[]) as $domain) if ($host===$domain||str_ends_with($host,'.'.$domain)) throw new RuntimeException('Domain ausgeschlossen.');
                $path=$dir.DIRECTORY_SEPARATOR.$name;$files[]=$path;
                $timeout=max(1,min((int)($c['download_timeout']??300),(int)ceil($deadline-microtime(true))));
                set_time_limit($timeout+60);
                $size=stream_media_download($url,$path,$remaining,$timeout,(string)$c['user_agent']);
                usleep(max(1000,min(10000,(int)($c['delay_ms']??3000)))*1000);
            }
            if (!$zip->addFile($path,$name)) throw new RuntimeException('ZIP-Eintrag fehlgeschlagen.');
            if (is_resource($lock)) {$locks[]=$lock;$lock=null;}
            $total+=$size;$added++;
        } catch(Throwable $ex) { $errors[]='ID '.$id.': '.$ex->getMessage(); }
        finally { if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);} }
    }
    if (!$added) throw new RuntimeException('Keine Datei verfügbar. '.implode(' | ',$errors));
    if ($errors&&!$zip->addFromString('download_report.txt',implode(PHP_EOL,$errors))) throw new RuntimeException('Fehlerbericht konnte nicht gespeichert werden.');
    set_time_limit(120);
    $ok=$zip->close();$opened=false;
    if (!$ok) throw new RuntimeException('ZIP konnte nicht abgeschlossen werden.');
    clearstatcache(true,$archive);
    if (filesize($archive)>$maxBytes) throw new RuntimeException('ZIP überschreitet die Archivgrenze.');
    send_media_file($archive,'webspider_'.date('Ymd_His').'.zip');
} catch(Throwable $ex) {
    error_log('WebSpider ZIP: '.$ex->getMessage());
    if(!headers_sent()){http_response_code(502);header('Content-Type: text/plain; charset=UTF-8');echo $ex->getMessage();}
} finally {
    if($opened) $zip->close();
    foreach($locks as $lock){flock($lock,LOCK_UN);fclose($lock);}
    foreach($files as $file) if(is_file($file)) @unlink($file);
    if(isset($archive)&&is_file($archive)) @unlink($archive);
    if($dir!==null&&is_dir($dir)) @rmdir($dir);
}
