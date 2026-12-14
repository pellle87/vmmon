<?php
require 'config.php';
require 'lib.php';
need_login();
track_user();
csrf_check();
if(!is_admin()){
    http_response_code(403);
    exit(t('Endast administratörer.','Administrators only.'));
}
$APP=__DIR__;
if(vm_container()){
    top(t('Uppdatera','Update'));
    echo '<h2>'.h(t('Uppdatera','Update')).'</h2><div class="card"><p>'.h(t('VM Monitor körs i en container. Uppdatera genom att hämta den nya imagen och skapa om containern (till exempel docker compose pull && docker compose up -d). Data och inställningar ligger kvar på volymerna.','VM Monitor is running in a container. Update by pulling the new image and recreating the container (for example docker compose pull && docker compose up -d). Data and settings stay on the volumes.')).'</p><p class="mut">'.h(sprintf(t('Installerad version: %s. Sätt miljövariabeln VMMON_CONTAINER=0 om detta är fel.','Installed version: %s. Set the environment variable VMMON_CONTAINER=0 if this is wrong.'),VMMON_VERSION)).'</p></div>';
    bottom();
    exit;
}
// ---- helper functions -------------------------------------------------------------------------
function upd_bdir(){
    // a folder chosen on the update page (setting backup_dir) is used first; if it cannot be used the default places below are tried
    $c=rtrim(trim((string)setting('backup_dir','')),'/\\');
    if($c!==''){
        if(!is_dir($c)) @mkdir($c,0750,true);
        if(is_dir($c)&&is_writable($c)){
            upd_guard_dir($c);
            return $c;
        }
        $GLOBALS['BDIR_BAD']=$c;
    }
    $p=dirname(__DIR__).'/vmmon-backups';
    if((is_dir($p)||@mkdir($p,0750))&&is_writable($p)) return $p;
    $p=__DIR__.'/backups';
    if(!is_dir($p)) @mkdir($p,0750);
    if(is_dir($p)) upd_guard_dir($p);
    return is_dir($p)&&is_writable($p)?$p:null;
}
// A folder inside the web root gets an .htaccess (Apache) and an empty index.html; nginx needs its own rule
function upd_guard_dir($p){
    $r=str_replace('\\','/',(string)realpath($p)).'/';
    $w=str_replace('\\','/',(string)realpath(__DIR__)).'/';
    if(strpos($r,$w)!==0) return;
    if(!is_file($p.'/.htaccess')) @file_put_contents($p.'/.htaccess',"Require all denied\nDeny from all\n");
    if(!is_file($p.'/index.html')) @file_put_contents($p.'/index.html','');
}
// files that are never replaced/backed up: downloaded icons, local configuration, backups, logs
function upd_skip($rel){
    return $rel==='maintenance.flag'||strpos($rel,'assets/icons/')===0||strpos($rel,'assets/chkicons/lib/')===0||$rel==='config.local.php'||$rel==='secret.php'||strpos($rel,'backups/')===0||strpos($rel,'update_tmp/')===0||substr($rel,-4)==='.log';
}
// Folders that only hold release code: files in them that are not in the release are removed on update/restore.
// (Top-level *.php files count too. Everything upd_skip() covers is never touched.)
function upd_code_rel($rel){
    if(strpos($rel,'/')===false) return substr($rel,-4)==='.php';
    return in_array(strstr($rel,'/',true),['api','assets','extras','mibs','sql','themes'],true);
}
// Removes installed code files that the zip does not contain. Returns the removed paths.
function upd_clean_files($zf,$prefix,$app){
    $z=new ZipArchive;
    if($z->open($zf)!==true) throw new Exception(t('Kan inte öppna zip-filen','Cannot open the zip file'));
    $have=[];
    for($i=0;$i<$z->numFiles;$i++){
        $nm=$z->getNameIndex($i);
        if($prefix!==''&&strpos($nm,$prefix)!==0) continue;
        $have[substr($nm,strlen($prefix))]=1;
    }
    $z->close();
    // safety: a list that does not look like a release (wrong prefix, empty zip) must never lead to deletions
    if(count($have)<20||!isset($have['config.php'])||!isset($have['update.php'])) return [];
    $gone=[];
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app,FilesystemIterator::SKIP_DOTS));
    foreach($it as $p){
        if($p->isLink()||!$p->isFile()) continue;
        $rel=ltrim(str_replace('\\','/',substr($p->getPathname(),strlen($app))),'/');
        if(upd_skip($rel)||!upd_code_rel($rel)||strpos($rel,'.upd')!==false||isset($have[$rel])) continue;
        $gone[]=$rel;
    }
    foreach($gone as $rel){
        if(!@unlink($app.'/'.$rel)) throw new Exception(t('Kan inte ta bort ','Cannot remove ').$rel);
        // empty folders left behind are removed as well (rmdir only succeeds on empty folders)
        for($d=dirname($rel);$d!=='.'&&$d!=='';$d=dirname($d)){
            if(upd_skip($d.'/')||!@rmdir($app.'/'.$d)) break;
        }
    }
    return $gone;
}
// New folders and files inherit the permissions of the folder they are created in (including setgid), instead of fixed modes.
function upd_mkdir($dir){
    if(is_dir($dir)) return true;
    $parent=dirname($dir);
    if(!upd_mkdir($parent)) return false;
    $pm=@fileperms($parent);
    $pg=@filegroup($parent);
    if(!@mkdir($dir,0777)&&!is_dir($dir)) return false;
    if($pm!==false) @chmod($dir,$pm&07777);
    if($pg!==false&&$pg!==@filegroup($dir)) @chgrp($dir,$pg);
    return true;
}
function upd_new_file_mode($dst){
    $pm=@fileperms(dirname($dst));
    return $pm===false?0664:($pm&0666);
}
function upd_ver($zf,&$prefix,&$err){
    $err='';
    $prefix='';
    if(!class_exists('ZipArchive')){
        $err=t('PHP-tillägget zip (ZipArchive) saknas på servern.','The PHP zip extension (ZipArchive) is missing on the server.');
        return null;
    }
    $z=new ZipArchive;
    if($z->open($zf)!==true){
        $err=t('Filen är ingen giltig zip-fil.','The file is not a valid zip file.');
        return null;
    }
    for($i=0;$i<$z->numFiles;$i++) if(preg_match('~^([^/]+/)?config\.php$~',$z->getNameIndex($i),$m)){
        $prefix=$m[1]??'';
        $c=$z->getFromIndex($i);
        if(preg_match("~VMMON_VERSION'\s*,\s*'([0-9][0-9.]*)'~",(string)$c,$v)){
            $z->close();
            return $v[1];
        }
    }
    $z->close();
    $err=t('Filen verkar inte vara en VM Monitor-release (config.php med version saknas).','The file does not look like a VM Monitor release (config.php with a version is missing).');
    return null;
}
function upd_entry($zf,$name){
    $z=new ZipArchive;
    if($z->open($zf)!==true) return null;
    $c=$z->getFromName($name);
    $z->close();
    return $c===false?null:$c;
}
function upd_sqlfiles($zf,$prefix,$old,$new){
    $z=new ZipArchive;
    $z->open($zf);
    $o=[];
    for($i=0;$i<$z->numFiles;$i++){
        if(preg_match('~^'.preg_quote($prefix,'~').'sql/(\d+\.\d+)\.sql$~',$z->getNameIndex($i),$m)&&version_compare($m[1],$old,'>')&&version_compare($m[1],$new,'<=')) $o[$m[1]]=$z->getNameIndex($i);
    }
    $z->close();
    uksort($o,'version_compare');
    $k=array_slice($o,-1,1,true);
    return $k;
}
function upd_exec_sql($sql,&$log){
    $pdo=db();
    $sql=preg_replace('/^\s*--.*$/m','',$sql);
    foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $st){
        $st=trim($st);
        if($st==='') continue;
        if(preg_match('/^EXECUTE\s+st/i',$st)){
            try{
                $sv=(string)$pdo->query('SELECT @s')->fetchColumn();
                if($sv!==''&&$sv!=='DO 0') upd_prog(t('Kör: ','Running: ').mb_substr($sv,0,90).(mb_strlen($sv)>90?'…':'').' ('.t('kan ta en stund på stora tabeller','can take a while on large tables').')');
            }catch(Throwable $e){}
        }
        try{
            $pdo->exec($st);
        }catch(PDOException $e){
            $c=(int)($e->errorInfo[1]??0);
            if(in_array($c,[1050,1060,1061,1062,1068,1091],true)){
                $log[]='  ↷ '.t('hoppade över (finns redan): ','skipped (already exists): ').substr(preg_replace('/\s+/',' ',$st),0,70);
                continue;
            }
            throw $e;
        }
    }
}
function upd_extract($zf,$prefix,$app){
    $z=new ZipArchive;
    if($z->open($zf)!==true) throw new Exception(t('Kan inte öppna zip-filen','Cannot open the zip file'));
    $n=0;
    for($i=0;$i<$z->numFiles;$i++){
        $nm=$z->getNameIndex($i);
        if($prefix!==''&&strpos($nm,$prefix)!==0) continue;
        $rel=substr($nm,strlen($prefix));
        if($rel===''||substr($rel,-1)==='/') continue;
        if(strpos($rel,'..')!==false||$rel[0]==='/'||strpos($rel,"\0")!==false||upd_skip($rel)) continue;
        $dst=$app.'/'.$rel;
        $dir=dirname($dst);
        if(!is_dir($dir)&&!upd_mkdir($dir)) throw new Exception(t('Kan inte skapa mappen ','Cannot create folder ').dirname($rel));
        $d=$z->getFromIndex($i);
        if($d===false) throw new Exception('zip: '.$rel);
        $tf=$dst.'.upd'.getmypid();
        $mode=is_file($dst)?(@fileperms($dst)&0777):upd_new_file_mode($dst);
        if(@file_put_contents($tf,$d)===false){
            @unlink($tf);
            if(@file_put_contents($dst,$d)===false) throw new Exception(t('Kan inte skriva ','Cannot write ').$rel);
        } else {
            @chmod($tf,$mode?:0664);
            if(!@rename($tf,$dst)){
                @unlink($tf);
                if(@file_put_contents($dst,$d)===false) throw new Exception(t('Kan inte skriva ','Cannot write ').$rel);
            }
        }
        $n++;
    }
    $z->close();
    return $n;
}
// Database dump as plain SQL (one statement per line, so it can be restored row by row without an SQL parser).
require_once __DIR__.'/dump_lib.php';
function upd_dump_db($file){
    return vm_dump_db($file,'upd_prog');
}
function upd_restore_db($zipf,&$log,$dropExtra=false){
    $z=new ZipArchive;
    if($z->open($zipf)!==true) throw new Exception(t('Kan inte öppna backupen','Cannot open the backup'));
    $pdo=db();
    if($dropExtra){
        // tables the dump does not know (created by a failed migration) are removed so that the schema is exactly the backup's
        $st0=$z->getStream('database.sql');
        $known=[];
        if($st0){
            while(($l=fgets($st0))!==false) if(preg_match('/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`;/',$l,$m)) $known[str_replace('``','`',$m[1])]=1;
            fclose($st0);
        }
        if($known){
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach($pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $r) if(!isset($known[$r[0]])){
                $pdo->exec('DROP TABLE `'.str_replace('`','``',$r[0]).'`');
                $log[]='  ↷ '.t('tabell borttagen (fanns inte i backupen): ','table removed (not in the backup): ').$r[0];
            }
        }
    }
    $st=$z->getStream('database.sql');
    if(!$st){
        $z->close();
        throw new Exception(t('Backupen innehåller ingen databas.','The backup contains no database.'));
    }
    $n=0;
    while(($l=fgets($st))!==false){
        $l=rtrim($l,"\r\n");
        if($l===''||substr($l,0,2)==='--') continue;
        $pdo->exec($l);
        if(++$n%2000===0) upd_prog(sprintf(t('Återställer databasen: %s satser','Restoring the database: %s statements'),number_format($n,0,',',' ')));
    }
    fclose($st);
    $z->close();
    $log[]='✔ '.sprintf(t('Databasen återställd (%d satser)','Database restored (%d statements)'),$n);
}
function upd_backup($app,$bdir,$ver,$withdb=true,$bg=false,$wait=false){
    // the name ends with a random part: a backup contains the database, so its name must not be guessable if the folder is reachable from the web
    $f=$bdir.'/vmmon-'.$ver.'-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.zip';
    $dump=null;
    $z=new ZipArchive;
    if($z->open($f,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new Exception(t('Kan inte skapa backupen','Cannot create the backup'));
    $nf=0;
    upd_prog(t('Packar filer','Packing files'));
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app,FilesystemIterator::SKIP_DOTS));
    foreach($it as $p){
        if(!$p->isFile()) continue;
        $rel=ltrim(str_replace('\\','/',substr($p->getPathname(),strlen($app))),'/');
        if(upd_skip($rel)) continue;
        $z->addFile($p->getPathname(),'vmmon/'.$rel);
        $nf++;
    }
    upd_prog(sprintf(t('%d filer packade','%d files packed'),$nf));
    if($withdb&&$bg&&upd_php_cli()){
        $ok=$z->close();
        if($ok&&is_file($f)&&upd_bg_start($f)){
            if(!$wait){
                upd_prog(t('Filerna är säkerhetskopierade. Databasen dumpas och komprimeras i bakgrunden – du kan följa den under Backuper.','The files are backed up. The database is dumped and compressed in the background – follow it under Backups.'));
                return $f;
            }
            // Updates with SQL migrations must have the complete backup first: wait for the background job, but keep the page alive with progress
            upd_prog(t('Databasen dumpas och komprimeras i en bakgrundsprocess. Uppdateringen väntar på den.','The database is dumped and compressed by a background process. The update waits for it.'));
            $lastMsg='';
            $lastOut=time();
            while(true){
                sleep(2);
                set_time_limit(300);
                $j=upd_job($f);
                if($j===null||($j['state']??'')==='done') break;
                if(($j['state']??'')==='failed') throw new Exception(t('Databasbackupen misslyckades: ','The database backup failed: ').($j['msg']??''));
                $m=(string)($j['msg']??'');
                if($m!==$lastMsg||time()-$lastOut>=10){
                    upd_prog($m!==''?$m:t('Väntar på databasbackupen…','Waiting for the database backup…'));
                    $lastMsg=$m;
                    $lastOut=time();
                }
            }
            upd_prog(sprintf(t('Backup skriven (%s MB)','Backup written (%s MB)'),round(filesize($f)/1048576,1)));
            return $f;
        }
        $z=new ZipArchive;
        if($z->open($f)!==true) throw new Exception(t('Kan inte skapa backupen','Cannot create the backup'));
    }
    if($withdb){
        $td=$bdir.'/tmp';
        if(!is_dir($td)) @mkdir($td,0750);
        $dump=$td.'/dump-'.bin2hex(random_bytes(4)).'.sql';
        try{
            upd_dump_db($dump);
        }catch(Throwable $e){
            @unlink($dump);
            $z->close();
            @unlink($f);
            throw new Exception(t('Databasbackupen misslyckades: ','The database backup failed: ').$e->getMessage());
        }
        $z->addFile($dump,'database.sql');
        upd_prog(sprintf(t('Databasdump klar (%s MB). Komprimerar backupen – det kan ta en stund','Database dump done (%s MB). Compressing the backup – this can take a while'),round(filesize($dump)/1048576,1)));
    }
    $ok=$z->close();
    if($dump) @unlink($dump);
    if(!$ok||!is_file($f)) throw new Exception(t('Backupen kunde inte skrivas','The backup could not be written'));
    upd_prog(sprintf(t('Backup skriven (%s MB)','Backup written (%s MB)'),round(filesize($f)/1048576,1)));
    return $f;
}
function upd_backups($bdir){
    $o=[];
    foreach(glob($bdir.'/vmmon-*.zip')?:[] as $f){
        if(!preg_match('~/vmmon-([0-9][0-9.]*)-(\d{8}-\d{6})(?:-[0-9a-f]{12})?\.zip$~',$f,$m)) continue;
        $zz=new ZipArchive;
        $hd=$zz->open($f)===true&&$zz->locateName('database.sql')!==false;
        $zz->close();
        $jb=upd_job($f);
        $o[]=['f'=>$f,'n'=>basename($f),'v'=>$m[1],'d'=>$m[2],'s'=>filesize($f),'db'=>$hd,'job'=>is_array($jb)?$jb:null];
    }
    usort($o,fn($a,$b)=>strcmp($b['d'],$a['d']));
    return $o;
}
function upd_job($f){
    $j=@json_decode((string)@file_get_contents($f.'.job'),true);
    if(!is_array($j)) return null;
    if(in_array($j['state']??'',['running','queued'],true)){
        $pid=(int)($j['pid']??0);
        if(($pid>0&&is_dir('/proc/1')&&!is_dir('/proc/'.$pid))||(int)($j['t']??0)<time()-43200){
            $j['state']='failed';
            $j['msg']=t('Bakgrundsjobbet avbröts (processen finns inte längre).','The background job was interrupted (the process no longer exists).');
        }
    }
    return $j;
}
function upd_prune($bdir,$keep=3){
    foreach(array_slice(upd_backups($bdir),$keep) as $b){
        if(($b['job']['state']??'')==='running') continue;
        @unlink($b['f']);
        @unlink($b['f'].'.job');
    }
}
// Background job for the database backup (large databases): the PHP CLI is found and dbbackup.php is started detached
function upd_php_cli(){
    if(!function_exists('exec')||in_array('exec',array_map('trim',explode(',',(string)ini_get('disable_functions'))),true)) return null;
    foreach([PHP_BINDIR.'/php','/usr/bin/php','/usr/local/bin/php'] as $c){
        if(@is_executable($c)){
            $o=[];
            @exec(escapeshellarg($c).' -r '.escapeshellarg('echo PHP_SAPI;').' 2>&1',$o);
            if(($o[0]??'')==='cli') return $c;
        }
    }
    return null;
}
function upd_bg_start($f){
    $php=upd_php_cli();
    if(!$php) return false;
    @file_put_contents($f.'.job',json_encode(['state'=>'queued','t'=>time(),'msg'=>'']));
    @exec('nohup '.escapeshellarg($php).' '.escapeshellarg(__DIR__.'/dbbackup.php').' '.escapeshellarg($f).' >/dev/null 2>&1 &');
    for($i=0;$i<12;$i++){
        usleep(250000);
        $j=@json_decode((string)@file_get_contents($f.'.job'),true);
        if(is_array($j)&&in_array($j['state']??'',['running','done'],true)) return true;
        if(is_array($j)&&($j['state']??'')==='failed') break;
    }
    @unlink($f.'.job');
    return false;
}
function upd_notes($zf,$prefix,$old){
    $r=upd_entry($zf,$prefix.'README.txt');
    $o=[];
    foreach(preg_split('/\r?\n/',(string)$r) as $l) if(preg_match('/^v(\d+(?:\.\d+)+):\s*(.*)$/',$l,$m)&&version_compare($m[1],$old,'>')) $o[$m[1]]=$m[2];
    uksort($o,fn($a,$b)=>version_compare($b,$a));
    return $o;
}
function upd_perms($app){
    $bad=[];
    $n=0;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    $dirs=[$app];
    foreach($it as $p){
        if($p->isDir()){
            $rel=ltrim(str_replace('\\','/',substr($p->getPathname(),strlen($app))),'/').'/';
            if(upd_skip($rel)) continue;
            $dirs[]=$p->getPathname();
        }
    }
    foreach($dirs as $d){
        $n++;
        if(!is_writable($d)||!is_executable($d)) $bad[]=$d;
    }
    $u=function_exists('posix_geteuid')?(posix_getpwuid(posix_geteuid())['name']??get_current_user()):get_current_user();
    $gs=[];
    if(function_exists('posix_getgroups')) foreach(posix_getgroups() as $g){
        $i=posix_getgrgid($g);
        if($i) $gs[]=$i['name'];
    }
    $own=function_exists('posix_getpwuid')?(posix_getpwuid(fileowner($app))['name']??fileowner($app)):fileowner($app);
    $grp=function_exists('posix_getgrgid')?(posix_getgrgid(filegroup($app))['name']??filegroup($app)):filegroup($app);
    return ['bad'=>$bad,'n'=>$n,'user'=>$u,'groups'=>$gs,'owner'=>$own,'group'=>$grp,'mode'=>substr(sprintf('%o',fileperms($app)),-4)];
}
// Streamed output: the page is sent line by line while the update/backup/restore is running.
function upd_stream_start($title){
    while(ob_get_level()) @ob_end_flush();
    @ini_set('zlib.output_compression','0');
    @ini_set('output_buffering','0');
    @ini_set('implicit_flush','1');
    if(!headers_sent()){
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
    }
    top($title);
    echo '<h2>'.h($title).'</h2><pre id="ul" style="white-space:pre-wrap;margin:0" class="card">'.str_repeat(' ',2048)."\n";
    @flush();
}
function upd_prog($m){
    static $t0=null;
    if($t0===null) $t0=microtime(true);
    echo '  · '.h(sprintf('[%d s] ',round(microtime(true)-$t0)).$m)."\n";
    @flush();
}
function upd_now($m){
    echo h($m)."\n";
    @flush();
}
function upd_say(&$log,&$sent){
    for(;$sent<count($log);$sent++) echo h($log[$sent])."\n";
    @flush();
}
function upd_stream_end(){
    echo '</pre><p class="mut">'.h(t('Klart – laddar resultatet…','Done – loading the result…')).' <a href="update.php">'.h(t('Fortsätt','Continue')).'</a></p><script nonce="'.CSPN.'">setTimeout(function(){location.replace("update.php")},1500)</script>';
    bottom();
    exit;
}
// Replaces the files and runs the SQL migrations. On any error the backup $bk is the restore point: files (and the database, once
// migrations have started) are put back, and the exception shows the original error plus what was restored.
function upd_apply($U,$bk,$sq,$APP,$old,$new,&$log,&$sent){
    $stage='files';
    try{
        upd_maint(true);
        $n=upd_extract($U['file'],$U['prefix'],$APP);
        $log[]='✔ '.sprintf(t('%d filer ersatta (ikoner och config.local.php rörs inte)','%d files replaced (icons and config.local.php are untouched)'),$n);
        $gone=upd_clean_files($U['file'],$U['prefix'],$APP);
        if($gone) $log[]='✔ '.sprintf(t('%d filer som inte finns i releasen togs bort: ','%d files that are not in the release were removed: '),count($gone)).implode(', ',array_slice($gone,0,8)).(count($gone)>8?' …':'');
        upd_say($log,$sent);
        upd_done();
        $stage='sql';
        foreach($sq as $v=>$nm){
            $log[]='▶ sql/'.$v.'.sql';
            upd_say($log,$sent);
            try{
                upd_exec_sql((string)upd_entry($U['file'],$nm),$log);
            }catch(Throwable $e){
                throw new Exception('sql/'.$v.'.sql: '.$e->getMessage(),0,$e);
            }
            $log[]='✔ sql/'.$v.'.sql';
            upd_say($log,$sent);
        }
    }catch(Throwable $e){
        // roll back: the backup taken above is the restore point
        $msg=$e->getMessage();
        try{
            upd_now('… '.t('Återställer från backupen','Rolling back from the backup'));
            upd_extract($bk,'vmmon/',$APP);
            upd_clean_files($bk,'vmmon/',$APP);
            upd_done();
            $withdb=$stage==='sql';
            if($withdb) upd_restore_db($bk,$log,true);
            $done=$withdb?t('filer och databas är återställda från backupen ','files and database are restored from the backup '):t('filerna är återställda från backupen ','the files are restored from the backup ');
            $log[]='↩ '.$done.basename($bk);
            applog('error','config',"Update $old -> $new failed ($msg); $done".basename($bk));
            $msg.=' – '.$done.basename($bk);
        }catch(Throwable $e2){
            $log[]='✖ '.t('Återställningen misslyckades: ','Rollback failed: ').$e2->getMessage();
            applog('error','config',"Update $old -> $new failed ($msg); rollback from ".basename($bk).' failed: '.$e2->getMessage());
            $msg.=' – '.t('återställningen från backupen misslyckades också: ','the rollback from the backup failed too: ').$e2->getMessage();
        }
        throw new Exception($msg);
    }finally{
        upd_maint(false);
    }
}
// Maintenance flag: while files are being replaced and the database migrated, other pages answer 503 "maintenance" (see config.php)
function upd_maint($on){
    $f=__DIR__.'/maintenance.flag';
    if($on){
        @file_put_contents($f,(string)time());
        register_shutdown_function(function() use($f){
            @unlink($f);
        });
    } else {
        @unlink($f);
    }
}
// The update page streams for minutes. The session is released first so that other requests of the same user are not blocked,
// so the result is handed over in a small file that is picked up on the next page load.
function upd_res_file(){
    $b=upd_bdir();
    return $b?$b.'/.res-'.md5(session_id()).'.json':null;
}
function upd_res_set($res,$clearUpd=false){
    $f=upd_res_file();
    if($f) @file_put_contents($f,json_encode(['res'=>$res,'clear'=>$clearUpd]));
}
function upd_done(){
    if(function_exists('opcache_reset')) @opcache_reset();
}
$bdir=upd_bdir();
$tmp=$bdir?$bdir.'/tmp':null;
if($tmp&&!is_dir($tmp)) @mkdir($tmp,0750);
// ---- backup download
if(isset($_GET['dl'])&&$bdir){
    $n=basename((string)$_GET['dl']);
    $f=$bdir.'/'.$n;
    if(preg_match('~^vmmon-[0-9][0-9.]*-\d{8}-\d{6}(?:-[0-9a-f]{12})?\.zip$~',$n)&&is_file($f)){
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="'.$n.'"');
        header('Content-Length: '.filesize($f));
        readfile($f);
        exit;
    }
    http_response_code(404);
    exit;
}
// ---- actions
if($_SERVER['REQUEST_METHOD']==='POST'){
    $a=$_POST['a']??'';
    if($a==='bdir_save'){
        $d=rtrim(trim((string)($_POST['backup_dir']??'')),'/\\');
        if($d===''){
            set_setting('backup_dir','');
            $_SESSION['flash']=t('Backupmappen är återställd till standard.','The backup folder was reset to the default.');
        } elseif(!preg_match('~^(/|[A-Za-z]:[\\\\/])~',$d)||strpos($d,'..')!==false||strpos($d,"\0")!==false||strlen($d)>240){
            $_SESSION['flash']='✖ '.t('Ange en absolut sökväg, t.ex. /var/backups/vmmon.','Enter an absolute path, for example /var/backups/vmmon.');
        } else {
            if(!is_dir($d)) @mkdir($d,0750,true);
            if(is_dir($d)&&is_writable($d)){
                set_setting('backup_dir',$d);
                $_SESSION['flash']=sprintf(t('Backupmappen är nu %s. Befintliga backuper ligger kvar i den gamla mappen.','The backup folder is now %s. Existing backups stay in the old folder.'),$d);
            } else $_SESSION['flash']='✖ '.sprintf(t('Mappen %s kan inte skapas eller skrivas av webbservern.','The folder %s cannot be created or written by the web server.'),$d);
        }
        header('Location: update.php');
        exit;
    }
    if($a==='upload'){
        unset($_SESSION['upd_res']);
        if(!$tmp){
            $_SESSION['upd_err']=t('Ingen skrivbar backupmapp hittades.','No writable backup folder was found.');
            header('Location: update.php');
            exit;
        }
        $fl=$_FILES['zip']??null;
        if(!$fl||$fl['error']!==UPLOAD_ERR_OK){
            $_SESSION['upd_err']=t('Uppladdningen misslyckades (kod ','The upload failed (code ').($fl['error']??'?').t('). Kontrollera upload_max_filesize/post_max_size i php.ini.','). Check upload_max_filesize/post_max_size in php.ini.');
            header('Location: update.php');
            exit;
        }
        foreach(glob($tmp.'/upload-*.zip')?:[] as $o) @unlink($o);
        $dst=$tmp.'/upload-'.bin2hex(random_bytes(6)).'.zip';
        if(!move_uploaded_file($fl['tmp_name'],$dst)){
            $_SESSION['upd_err']=t('Kunde inte spara den uppladdade filen.','Could not save the uploaded file.');
            header('Location: update.php');
            exit;
        }
        $v=upd_ver($dst,$pf,$er);
        if($v===null){
            @unlink($dst);
            $_SESSION['upd_err']=$er;
            header('Location: update.php');
            exit;
        }
        $_SESSION['upd']=['file'=>$dst,'ver'=>$v,'prefix'=>$pf];
        header('Location: update.php');
        exit;
    }
    if($a==='integ_check'){
        integrity_auto(true);
        $_SESSION['flash']=t('Filkontrollen är utförd.','The file check has been run.');
        header('Location: update.php#integ');
        exit;
    }
    if($a==='upd_alert'){
        foreach(['alert','n_email','n_tg','n_wh','n_signal','n_sms','n_ntfy','n_push'] as $k) set_setting('upd_'.$k,!empty($_POST[$k])?'1':'0');
        $_SESSION['upd_msg']=t('Inställningarna sparades.','Settings saved.');
        header('Location: update.php');
        exit;
    }
    if($a==='gh_check'){
        unset($_SESSION['upd_res']);
        if(!$tmp){
            $_SESSION['upd_err']=t('Ingen skrivbar backupmapp hittades.','No writable backup folder was found.');
            header('Location: update.php');
            exit;
        }
        $gl=gh_latest($er);
        if(!$gl){
            $_SESSION['upd_err']=$er;
            header('Location: update.php');
            exit;
        }
        $tag=$gl['tag'];
        $url=$gl['url'];
        set_setting('upd_latest',$tag);
        set_setting('upd_chk_ts',time());
        set_setting('upd_chk_err','');
        if(!version_compare($tag,VMMON_VERSION,'>')){
            $_SESSION['upd_err']=sprintf(t('Du har redan senaste versionen (%s). Senaste på GitHub: %s.','You already have the latest version (%s). Latest on GitHub: %s.'),VMMON_VERSION,$tag);
            header('Location: update.php');
            exit;
        }
        if($url===''){
            $_SESSION['upd_err']=t('Releasen saknar en zip-fil.','The release has no zip file.');
            header('Location: update.php');
            exit;
        }
        foreach(glob($tmp.'/upload-*.zip')?:[] as $o) @unlink($o);
        $dst=$tmp.'/upload-'.bin2hex(random_bytes(6)).'.zip';
        [$code,,$er]=gh_http($url,$dst);
        if($code!==200||!is_file($dst)||filesize($dst)<1000){
            @unlink($dst);
            $_SESSION['upd_err']=t('Nedladdningen från GitHub misslyckades: ','The download from GitHub failed: ').($er?:"HTTP $code");
            header('Location: update.php');
            exit;
        }
        // The release must be signed by the project (Ed25519 + ML-DSA-65)
        $sigInfo=[];
        $sigJson=null;
        if($gl['sig']!==''){
            [$sc,$sigJson,$se]=gh_http($gl['sig']);
        }
        if($gl['sig']===''||$sc!==200||!release_verify($dst,$gl['name'],$sigJson,$er,$sigInfo)){
            @unlink($dst);
            $_SESSION['upd_err']=$gl['sig']===''
                ? t('Releasen saknar signatur (.sig) och installeras inte. Kontakta utvecklaren eller ladda upp zip-filen manuellt om du litar på den.','The release has no signature (.sig) and will not be installed. Contact the developer or upload the zip file manually if you trust it.')
                : ($er?:t('Signaturen kunde inte hämtas från GitHub.','The signature could not be fetched from GitHub.'));
            header('Location: update.php');
            exit;
        }
        $v=upd_ver($dst,$pf,$er);
        if($v===null){
            @unlink($dst);
            $_SESSION['upd_err']=$er;
            header('Location: update.php');
            exit;
        }
        $_SESSION['upd']=['file'=>$dst,'ver'=>$v,'prefix'=>$pf,'sig'=>implode(' · ',$sigInfo)];
        header('Location: update.php');
        exit;
    }
    if($a==='cancel'){
        if(!empty($_SESSION['upd']['file'])) @unlink($_SESSION['upd']['file']);
        unset($_SESSION['upd'],$_SESSION['upd_res']);
        header('Location: update.php');
        exit;
    }
    if($a==='install'&&!empty($_SESSION['upd'])&&$bdir){
        set_time_limit(300);
        ignore_user_abort(true);
        $U=$_SESSION['upd'];
        session_write_close();
        $log=[];
        $ok=false;
        $old=VMMON_VERSION;
        $new=$U['ver'];
        $sent=0;
        upd_stream_start(t('Uppdaterar VM Monitor','Updating VM Monitor'));
        try{
            if(!is_file($U['file'])) throw new Exception(t('Den uppladdade filen finns inte kvar – ladda upp igen.','The uploaded file is gone – upload again.'));
            if(!version_compare($new,$old,'>')) throw new Exception(t('Den uppladdade versionen är inte nyare än den installerade.','The uploaded version is not newer than the installed one.'));
            $sq=upd_sqlfiles($U['file'],$U['prefix'],$old,$new);
            $bgdb=!$sq;
            upd_now('… '.t('Tar backup av filer och databas','Backing up files and database'));
            $bk=upd_backup($APP,$bdir,$old,true,true,!$bgdb);
            $log[]='✔ '.t('Backup skapad: ','Backup created: ').basename($bk).($bgdb&&is_file($bk.'.job')?' ('.t('databasen färdigställs i bakgrunden','the database is completed in the background').')':' ('.t('filer + databas','files + database').')');
            upd_say($log,$sent);
            upd_now('… '.t('Ersätter filer','Replacing files'));
            upd_apply($U,$bk,$sq,$APP,$old,$new,$log,$sent);
            if(!$sq) $log[]='✔ '.t('Inga SQL-migreringar behövdes.','No SQL migrations were needed.');
            $ok=true;
            @unlink($U['file']);
            applog('info','config',"Updated VM Monitor $old -> $new");
            upd_say($log,$sent);
        }catch(Throwable $e){
            $log[]='✖ '.$e->getMessage();
            upd_say($log,$sent);
        }
        upd_maint(false);
        upd_res_set(['ok'=>$ok,'log'=>$log,'old'=>$old,'new'=>$new],$ok);
        upd_stream_end();
    }
    if($a==='backup'&&$bdir){
        set_time_limit(300);
        session_write_close();
        $log=[];
        $ok=false;
        $sent=0;
        upd_stream_start(t('Tar backup','Backing up'));
        try{
            upd_now('… '.t('Packar filer och dumpar databasen','Packing files and dumping the database'));
            $bk=upd_backup($APP,$bdir,VMMON_VERSION,true,true);
            $log[]='✔ '.t('Backup skapad: ','Backup created: ').basename($bk).(is_file($bk.'.job')?' ('.t('databasen färdigställs i bakgrunden','the database is completed in the background').')':'');
            $ok=true;
            applog('info','config','Backup created: '.basename($bk));
        }catch(Throwable $e){
            $log[]='✖ '.$e->getMessage();
        }
        upd_say($log,$sent);
        upd_res_set(['ok'=>$ok,'log'=>$log,'old'=>VMMON_VERSION,'new'=>'','restore'=>1]);
        upd_stream_end();
    }
    if($a==='delete'&&$bdir){
        $n=basename((string)($_POST['bk']??''));
        $f=$bdir.'/'.$n;
        $log=[];
        $ok=false;
        if(preg_match('~^vmmon-[0-9][0-9.]*-\d{8}-\d{6}(?:-[0-9a-f]{12})?\.zip$~',$n)&&is_file($f)&&(($j0=upd_job($f))===null||$j0['state']!=='running'&&$j0['state']!=='queued')&&@unlink($f)&&(@unlink($f.'.job')||true)){
            $ok=true;
            $log[]='✔ '.t('Backup borttagen: ','Backup deleted: ').$n;
            applog('warning','config','Backup deleted: '.$n);
        } else $log[]='✖ '.t('Kunde inte ta bort backupen.','Could not delete the backup.');
        $_SESSION['upd_res']=['ok'=>$ok,'log'=>$log,'old'=>VMMON_VERSION,'new'=>'','del'=>1];
        header('Location: update.php');
        exit;
    }
    if($a==='upload_backup'&&$bdir){
        // A backup made earlier (or on another server) is uploaded into the backup folder; it then appears in the list and can be restored there.
        $fl=$_FILES['bkfile']??null;
        $err='';
        $ver='';
        if(!is_array($fl)||($fl['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){
            $ec=(int)($fl['error']??UPLOAD_ERR_NO_FILE);
            $err=in_array($ec,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)
                ?sprintf(t('Filen är större än tillåtet (upload_max_filesize = %s, post_max_size = %s). Höj gränserna i php.ini, eller kopiera filen direkt till backupmappen.','The file is larger than allowed (upload_max_filesize = %s, post_max_size = %s). Raise the limits in php.ini, or copy the file straight into the backup folder.'),ini_get('upload_max_filesize'),ini_get('post_max_size'))
                :t('Ingen fil uppladdad.','No file was uploaded.');
        } elseif(!is_uploaded_file($fl['tmp_name'])||!class_exists('ZipArchive')){
            $err=t('Uppladdningen kunde inte hanteras.','The upload could not be handled.');
        } else {
            $zq=new ZipArchive;
            if($zq->open($fl['tmp_name'])!==true){
                $err=t('Filen är inte en giltig zip-fil.','The file is not a valid zip file.');
            } else {
                $cf=$zq->getFromName('vmmon/config.php');
                $hasLib=$zq->locateName('vmmon/lib.php')!==false;
                $zq->close();
                if($cf===false||!$hasLib) $err=t('Filen ser inte ut som en VM Monitor-backup (vmmon/config.php saknas).','The file does not look like a VM Monitor backup (vmmon/config.php is missing).');
                elseif(preg_match("/VMMON_VERSION',\\s*'([0-9][0-9.]*)'/",$cf,$vm)) $ver=$vm[1];
                else $err=t('Kunde inte läsa versionen i backupen.','Could not read the version in the backup.');
            }
        }
        if($err===''){
            $nf=$bdir.'/vmmon-'.$ver.'-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.zip';
            if(@move_uploaded_file($fl['tmp_name'],$nf)){
                @chmod($nf,0640);
                $_SESSION['upd_msg']=sprintf(t('Backupen (version %s) är uppladdad. Klicka på Återställ i listan nedan för att använda den.','The backup (version %s) was uploaded. Click Restore in the list below to use it.'),$ver);
                applog('warning','config','Backup uploaded: '.basename($nf).' (original name: '.basename((string)$fl['name']).')');
            } else $err=t('Kunde inte spara filen i backupmappen.','Could not save the file in the backup folder.');
        }
        if($err!=='') $_SESSION['upd_err']=$err;
        header('Location: update.php');
        exit;
    }
    if($a==='restore'&&$bdir){
        set_time_limit(300);
        session_write_close();
        $n=basename((string)($_POST['bk']??''));
        $f=$bdir.'/'.$n;
        $log=[];
        $ok=false;
        $sent=0;
        upd_stream_start(t('Återställer backup','Restoring backup'));
        try{
            if(!preg_match('~^vmmon-[0-9][0-9.]*-\d{8}-\d{6}(?:-[0-9a-f]{12})?\.zip$~',$n)||!is_file($f)) throw new Exception(t('Backupen finns inte.','The backup does not exist.'));
            $cur=VMMON_VERSION;
            upd_now('… '.t('Säkerhetskopierar nuvarande version','Backing up the current version'));
            $sf=upd_backup($APP,$bdir,$cur);
            $log[]='✔ '.t('Nuvarande version säkerhetskopierad: ','Current version backed up: ').basename($sf);
            upd_say($log,$sent);
            upd_now('… '.t('Återställer filer','Restoring files'));
            upd_maint(true);
            $c=extract_n($f,$APP);
            $log[]='✔ '.sprintf(t('%d filer återställda från ','%d files restored from ').'%s',$c,$n);
            $gone=upd_clean_files($f,'vmmon/',$APP);
            if($gone) $log[]='✔ '.sprintf(t('%d filer från en nyare version togs bort','%d files from a newer version were removed'),count($gone));
            upd_say($log,$sent);
            upd_done();
            $zq=new ZipArchive;
            $hasdb=$zq->open($f)===true&&$zq->locateName('database.sql')!==false;
            $zq->close();
            if($hasdb){
                upd_now('… '.t('Återställer databasen','Restoring the database'));
                upd_restore_db($f,$log);
                upd_say($log,$sent);
            }
            $ok=true;
            applog('info','config',"Restored VM Monitor from $n");
        }catch(Throwable $e){
            $log[]='✖ '.$e->getMessage();
        }
        upd_say($log,$sent);
        upd_maint(false);
        upd_res_set(['ok'=>$ok,'log'=>$log,'old'=>VMMON_VERSION,'new'=>'','restore'=>1]);
        upd_stream_end();
    }
    header('Location: update.php');
    exit;
}
function extract_n($f,$app){
    return upd_extract($f,'vmmon/',$app);
}
// ---- page
$pf0=upd_res_file();
if($pf0&&is_file($pf0)){
    $pj=json_decode((string)@file_get_contents($pf0),true);
    @unlink($pf0);
    if(is_array($pj)){
        $_SESSION['upd_res']=$pj['res']??null;
        if(!empty($pj['clear'])) unset($_SESSION['upd']);
    }
}
$U=$_SESSION['upd']??null;
if($U&&!is_file($U['file'])){
    unset($_SESSION['upd']);
    $U=null;
}
$R=$_SESSION['upd_res']??null;
unset($_SESSION['upd_res']);
$E=$_SESSION['upd_err']??'';
unset($_SESSION['upd_err']);
$M=$_SESSION['upd_msg']??'';
unset($_SESSION['upd_msg']);
$zipOk=class_exists('ZipArchive');
$PM=upd_perms($APP);
$wr=!$PM['bad'];
top(t('Uppdatera VM Monitor','Update VM Monitor'));
?>
<h2><?= t('Konfiguration','Configuration') ?></h2>
<?php settings_tabs('update'); ?>
<?php
$ul=setting('upd_latest','');
$uts=(int)setting('upd_chk_ts','0');
$ue=setting('upd_chk_err','');
$nc=notify_cfg();
$hasNew=$ue===''&&$ul!==''&&version_compare($ul,VMMON_VERSION,'>');
?>
<div class="card"><b><?= t('Installerad version','Installed version') ?>:</b> <?= h(VMMON_VERSION) ?>
<form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="a" value="upd_alert"><label class="chk"><input type="checkbox" name="alert" value="1"<?= setting('upd_alert','0')==='1'?' checked':'' ?>> <b><?= t('Larma när en ny version finns','Alert when a new version is available') ?></b></label>
<div class="inline" style="margin-top:6px"><?php foreach(['email'=>'E-mail','tg'=>'Telegram','wh'=>'Webhook','signal'=>'Signal','sms'=>'SMS','ntfy'=>'ntfy','push'=>'Web Push'] as $k=>$lb): if(empty($nc[$k])) continue; ?><label class="chk"><input type="checkbox" name="n_<?= $k ?>" value="1"<?= setting('upd_n_'.$k,'0')==='1'?' checked':'' ?>> <?= h($lb) ?></label> <?php endforeach; ?><button class="btn go"><?= t('Spara','Save') ?></button></div></form></div>
<?php if($E): ?><p class="card badt"><?= h($E) ?></p><?php endif; ?><?php if($M): ?><p class="card"><?= h($M) ?></p><?php endif; ?>
<?php if($R): ?><div class="card"><h3 style="margin-top:0" class="<?= $R['ok']?'okt':'badt' ?>"><?= $R['ok']?(!empty($R['del'])?t('Backupen är borttagen','Backup deleted'):(!empty($R['restore'])?t('Återställningen är klar','Restore complete'):sprintf(t('Uppdaterad %s → %s','Updated %s → %s'),h($R['old']),h($R['new'])))):t('Något gick fel','Something went wrong') ?></h3>
<pre style="white-space:pre-wrap;margin:0"><?= h(implode("\n",$R['log'])) ?></pre>
<?php if($R['ok']&&empty($R['del'])): ?><p class="mut" style="margin-bottom:0"><?= t('Bakgrundsprocessen märker att filerna ändrats och startar om sig själv med den nya koden (systemd startar den igen). Ladda om sidan med Ctrl+F5 för nya skript och stilar.','The background process notices the changed files and restarts itself with the new code (systemd starts it again). Reload the page with Ctrl+F5 for new scripts and styles.') ?></p>
<p id="wst" class="mut" style="margin-bottom:0"><?= t('Bakgrundsprocessen: kontrollerar…','Background process: checking…') ?></p>
<script nonce="<?= CSPN ?>">
(function () {
    var el = document.getElementById('wst'),
        n = 0,
        first = null,
        sv = <?= json_encode(lang()==='sv') ?>;
    function T(a, b) {
        return sv ? a : b;
    }
    function tick() {
        fetch('api/worker.php', { credentials: 'same-origin' })
            .then(function (r) {
                return r.json();
            })
            .then(function (d) {
                var a = d.age;
                if (first === null) first = a;
                if (a === null) {
                    el.textContent = T('Bakgrundsprocessen: ingen puls sedan tidigare.', 'Background process: no heartbeat recorded.');
                } else if (a <= 20) {
                    el.innerHTML =
                        '<span class="okt">✔</span> ' +
                        T('Bakgrundsprocessen kör (senaste puls för ', 'Background process is running (last heartbeat ') +
                        a +
                        T(' s sedan).', ' s ago).');
                } else if (n < 30) {
                    el.textContent =
                        T('Bakgrundsprocessen startar om… (senaste puls för ', 'Background process is restarting… (last heartbeat ') +
                        a +
                        T(' s sedan)', ' s ago)');
                } else {
                    el.innerHTML =
                        '<span class="badt">' +
                        T(
                            'Ingen puls från bakgrundsprocessen – kontrollera tjänsten: sudo systemctl restart vmmon-worker',
                            'No heartbeat from the background process – check the service: sudo systemctl restart vmmon-worker'
                        ) +
                        '</span>';
                    return;
                }
                if (++n < 40) setTimeout(tick, a !== null && a <= 20 && n > 3 ? 60000 : 3000);
            })
            .catch(function () {
                if (++n < 40) setTimeout(tick, 5000);
            });
    }
    tick();
})();
</script><?php endif; ?></div><?php endif; ?>
<?php if(!$zipOk||!$bdir||!$wr): ?><div class="card"><b class="badt"><?= t('Uppdateringen kan inte köras här än:','The updater cannot run here yet:') ?></b><ul style="margin:6px 0 0 18px">
<?php
if(!$zipOk) echo '<li>'.t('PHP-tillägget zip saknas (t.ex. apt install php-zip och starta om webbservern).','The PHP zip extension is missing (e.g. apt install php-zip and restart the web server).').'</li>';
if(!$bdir) echo '<li>'.t('Ingen skrivbar mapp för backuper (webbserveranvändaren behöver skrivrätt i installationsmappen eller dess överliggande mapp).','No writable folder for backups (the web server user needs write access to the install folder or its parent).').'</li>';
if(!$wr) echo '<li>'.sprintf(t('%d av %d mappar i installationen är inte skrivbara för webbservern, t.ex. %s','%d of %d folders in the install are not writable by the web server, e.g. %s'),count($PM['bad']),$PM['n'],'<code>'.h(implode(', ',array_map(fn($x)=>str_replace($APP,'…',$x),array_slice($PM['bad'],0,4)))).'</code>').'</li>';
?></ul>
<p class="mut" style="margin:8px 0 0"><?= t('PHP/webbservern kör som','PHP/the web server runs as') ?> <b><?= h($PM['user']) ?></b> (<?= t('grupper','groups') ?>: <?= h(implode(', ',$PM['groups'])?:'–') ?>). <?= t('Installationsmappen ägs av','The install folder is owned by') ?> <b><?= h($PM['owner']) ?>:<?= h($PM['group']) ?></b>, <?= t('rättigheter','mode') ?> <?= h($PM['mode']) ?>. </p>
<pre style="margin:4px 0 0">sudo chgrp -R <?= h($PM['groups'][0]??$PM['user']) ?> <?= h($APP) ?><?= "\n" ?>sudo find <?= h($APP) ?> -type d -exec chmod 2775 {} +</pre></div><?php endif; ?>
<?php
if($U): $newer=version_compare($U['ver'],VMMON_VERSION,'>');
$sq=$zipOk?upd_sqlfiles($U['file'],$U['prefix'],VMMON_VERSION,$U['ver']):[];
$nt=upd_notes($U['file'],$U['prefix'],VMMON_VERSION);
?>
<div class="card"><h3 style="margin-top:0"><?= t('Uppladdad version','Uploaded version') ?>: <?= h($U['ver']) ?></h3>
<?php if(!$newer): ?><p class="badt"><?= $U['ver']===VMMON_VERSION?t('Samma version som den installerade – inget att uppdatera.','Same version as the installed one – nothing to update.'):t('Den uppladdade versionen är äldre än den installerade och kan inte installeras. (Använd en backup nedan för att gå tillbaka.)','The uploaded version is older than the installed one and cannot be installed. (Use a backup below to go back.)') ?></p>
<?php else: ?><p><?= h(VMMON_VERSION) ?> → <b><?= h($U['ver']) ?></b>. <?= $sq?sprintf(t('SQL som körs (innehåller alla tidigare ändringar): %s','SQL to run (contains all earlier changes): %s'),h(implode(', ',array_map(fn($v)=>$v.'.sql',array_keys($sq))))):t('Inga SQL-migreringar behövs.','No SQL migrations needed.') ?></p>
<?php if($newer): ?><p class="<?= !empty($U['sig'])?'okt':'mut' ?>"><?= !empty($U['sig'])
    ? '🔏 '.t('Signerad av VM Monitor','Signed by VM Monitor').': '.h($U['sig'])
    : t('Manuellt uppladdad fil – signaturen kontrolleras bara vid uppdatering från GitHub.','Manually uploaded file – the signature is only checked when updating from GitHub.') ?></p><?php endif; ?>
<?php if($nt): ?><div class="mut" style="max-height:220px;overflow:auto;margin-bottom:8px"><?php foreach($nt as $v=>$tx) echo '<div><b>v'.h($v).'</b> '.h($tx).'</div>'; ?></div><?php endif; ?>
<?php endif; ?>
<div class="inline"><?php if($newer&&$zipOk&&$bdir&&$wr): ?><form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='<?= h(t('Uppdaterar…','Updating…')) ?>'"><?= csrf_field() ?><input type="hidden" name="a" value="install"><button class="btn go"><?= t('Installera uppdateringen','Install the update') ?></button></form><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="cancel"><button class="btn"><?= t('Avbryt','Cancel') ?></button></form></div></div>
<?php else: ?>
<h3 style="margin-bottom:6px"><?= t('Uppdatera','Update') ?></h3>
<div class="card"><b><?= t('Automatisk uppdatering','Auto update') ?></b>
<form method="post" class="inline" style="margin:10px 0 6px"><?= csrf_field() ?><input type="hidden" name="a" value="gh_check"><button class="btn go"<?= $zipOk&&$bdir?'':' disabled' ?>><?= $hasNew?t('Uppdatera','Update'):t('Sök uppdatering','Check for update') ?></button></form>
<div class="mut" style="margin:0 0 6px"><?php if($ue): ?><b class="badt"><?= h($ue) ?></b><?php elseif($ul!==''): ?><?= $hasNew?'<b>'.sprintf(h(t('Ny version finns: %s','New version available: %s')),h($ul)).'</b>':h(t('Du har senaste versionen','You have the latest version')) ?><?php endif; ?><?php if($uts): ?> · <?= h(t('Senast kontrollerad ','Last checked ')).h(date('Y-m-d H:i',$uts)) ?><?php endif; ?></div>
<b style="display:block;margin-top:14px"><?= t('Manuell uppdatering','Manual update') ?></b>
<div style="margin-top:10px"><form method="post" enctype="multipart/form-data" class="inline"><?= csrf_field() ?><input type="hidden" name="a" value="upload"><input type="file" name="zip" accept=".zip" required><button class="btn go"<?= $zipOk&&$bdir?'':' disabled' ?>><?= t('Ladda upp och kontrollera','Upload and check') ?></button><?php
$__l=function($v){
    $v=trim((string)$v);
    $n=(float)$v;
    switch(strtolower(substr($v,-1))){
        case 'g':
            $n*=1024;
        case 'm':
            $n*=1024;
        case 'k':
            $n*=1024;
    }
    return (int)$n;
};
$__a=$__l(ini_get('upload_max_filesize'));
$__b=$__l(ini_get('post_max_size'));
$__m=$__b>0?min($__a?:PHP_INT_MAX,$__b):$__a;
?><span class="warnt" id="uplw" hidden data-max="<?= (int)$__m ?>" data-msg="<?= h(t('Filen är större än vad PHP tillåter (upload_max_filesize / post_max_size, nu ','The file is larger than PHP allows (upload_max_filesize / post_max_size, now ').h(ini_get('upload_max_filesize')).' / '.h(ini_get('post_max_size')).t('). Höj gränsen i php.ini först.','). Raise the limit in php.ini first.')) ?>"></span><script nonce="<?= CSPN ?>">
(function () {
    var f = document.querySelector('input[name=zip]'),
        w = document.getElementById('uplw');
    if (!f || !w) return;
    f.addEventListener('change', function () {
        var m = +w.dataset.max,
            s = f.files[0] ? f.files[0].size : 0;
        if (m > 0 && s > m) {
            w.textContent = w.dataset.msg;
            w.hidden = false;
        } else w.hidden = true;
    });
})();
</script></form></div></div>
<?php endif; ?>
<?php
// File integrity (result of the daily check in the worker, or of the button)
$IR=json_decode((string)setting('integ_res',''),true);
if(!is_array($IR)) $IR=null;
?>
<h3 id="integ"><?= t('Filkontroll','File integrity') ?></h3>
<div class="card">
<?php if(!$IR): ?>
<p class="mut" style="margin-top:0"><?= t('Ingen kontroll har körts än. Workern kör den varje dygn.','No check has run yet. The worker runs it every day.') ?></p>
<?php else:
    $ist=(string)$IR['state'];
    $ic=$ist==='ok'?'okt':(integ_is_alarm($ist)?'badt':'mut');
    $il=['ok'=>t('Alla filer stämmer med releasen','All files match the release'),'changed'=>t('Filer avviker från releasen','Files differ from the release'),'badsig'=>t('Fillistans signatur kunde inte godkännas','The file list signature could not be verified'),'version'=>t('Fillistan hör till en annan version','The file list belongs to another version'),'nomanifest'=>t('Ingen signerad fillista finns','No signed file list')];
?>
<p style="margin-top:0"><b class="<?= $ic ?>"><?= $ist==='ok'?'✔ ':(integ_is_alarm($ist)?'✖ ':'') ?><?= h($il[$ist]??$ist) ?></b>
<span class="mut"> · <?= h(date('Y-m-d H:i',(int)$IR['t'])) ?><?= !empty($IR['n'])?' · '.(int)$IR['n'].' '.t('filer','files'):'' ?></span></p>
<?php if(!empty($IR['why'])): ?><p class="mut"><?= h($IR['why']) ?></p><?php endif; ?>
<?php foreach(['modified'=>t('Ändrade','Changed'),'missing'=>t('Saknas','Missing'),'extra'=>t('Tillagda (okända kodfiler)','Added (unknown code files)')] as $ik=>$ilab): if(!empty($IR[$ik])): ?>
<details open><summary><b><?= $ilab ?> (<?= count($IR[$ik]) ?>)</b></summary><div class="mut" style="font-family:monospace;font-size:12px"><?= h(implode("\n",$IR[$ik])) ?></div></details>
<?php endif; endforeach; ?>
<?php endif; ?>
<form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="a" value="integ_check"><button class="btn sm"><?= t('Kontrollera nu','Check now') ?></button></form>
<div class="mut" style="margin-top:6px"><?= t('Varje release innehåller en signerad lista med SHA-256 för alla filer. Kontrollen upptäcker ändrade, borttagna och tillagda kodfiler och skickar en notis på alla inställda kanaler. Den kan inte stoppa någon som kan skriva i webbmappen, och den kan inte skilja en manuell ändring från ett intrång.','Every release contains a signed list of SHA-256 sums for all files. The check finds changed, removed and added code files and notifies on all configured channels. It cannot stop someone who can write to the web folder, and it cannot tell a manual change from an intrusion.') ?></div>
</div>
<?php
// Cryptography: signed updates and quantum-safe TLS for outgoing connections
$cv=function_exists('curl_version')?curl_version():[];
$tlsLib=(string)($cv['ssl_version']??'');
$pqTls=preg_match('~OpenSSL/([0-9.]+)~',$tlsLib,$tm)&&version_compare($tm[1],'3.5.0','>=');
$cliV=openssl_cli_version();
?>
<h3><?= t('Kryptering','Cryptography') ?></h3>
<div class="card">
<div><?= t('Signerade uppdateringar','Signed updates') ?>: Ed25519 <?= function_exists('sodium_crypto_sign_verify_detached')||$cliV!==''?'<span class="okt">✔</span>':'<span class="badt">✖</span>' ?>
 · ML-DSA-65 (<?= t('post-kvant','post-quantum') ?>) <?= openssl_cli_has_mldsa()?'<span class="okt">✔</span>':'<span class="mut">'.t('kräver OpenSSL 3.5','needs OpenSSL 3.5').'</span>' ?></div>
<div><?= t('Utgående HTTPS (GitHub, webhooks, Helpdesk m.m.)','Outgoing HTTPS (GitHub, webhooks, Helpdesk etc.)') ?>: <?= h($tlsLib?:'-') ?> –
<?= $pqTls?'<span class="okt">'.t('kvantsäker nyckelutväxling (X25519MLKEM768) när mottagaren stöder det','quantum-safe key exchange (X25519MLKEM768) when the other side supports it').'</span>':'<span class="mut">'.t('klassisk nyckelutväxling (kräver OpenSSL 3.5 för post-kvant)','classic key exchange (needs OpenSSL 3.5 for post-quantum)').'</span>' ?></div>
<div class="mut" style="margin-top:4px"><?= t('Webbgränssnittets HTTPS hanteras av din proxy (t.ex. Nginx Proxy Manager) och kräver OpenSSL 3.5 där för post-kvant.','The web interface HTTPS is handled by your proxy (e.g. Nginx Proxy Manager) and needs OpenSSL 3.5 there for post-quantum.') ?></div>
</div>
<?php if($bdir): $B=upd_backups($bdir); ?><h3><?= t('Backuper','Backups') ?> </h3>
<form method="post" enctype="multipart/form-data" class="inline" style="margin-bottom:10px"><?= csrf_field() ?><input type="hidden" name="a" value="upload_backup">
<label class="f"><?= t('Ladda upp en backup (.zip) att återställa från','Upload a backup (.zip) to restore from') ?> <input type="file" name="bkfile" accept=".zip,application/zip" required></label>
<button class="btn sm" type="submit"><?= t('Ladda upp','Upload') ?></button>
<span class="mut"><?= h(sprintf(t('Max %s per fil. Större backuper kan kopieras direkt till backupmappen.','Max %s per file. Larger backups can be copied straight into the backup folder.'),ini_get('upload_max_filesize'))) ?></span></form><?php if(strpos(str_replace('\\','/',(string)realpath($bdir)).'/',str_replace('\\','/',(string)realpath(__DIR__)).'/')===0): ?><p class="badt"><?= t('Backupmappen ligger i webbroten. Apache skyddas av .htaccess, men nginx ignorerar den – blockera mappen i nginx (location ~ ^/backups/ { deny all; }) eller gör en skrivbar mapp vmmon-backups bredvid vmmon.','The backup folder is inside the web root. Apache is protected by .htaccess, but nginx ignores it – block the folder in nginx (location ~ ^/backups/ { deny all; }) or create a writable folder vmmon-backups next to vmmon.') ?></p><?php endif; ?><form method="post" class="inline" onsubmit="return confirm('<?= h(t('Ta backup på filer och databas nu?','Back up files and database now?')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="backup"><button class="btn go"><?= t('Ta backup nu','Back up now') ?></button></form>
<?php
if(!$B) echo '<p class="mut">'.t('Inga backuper ännu.','No backups yet.').'</p>';
else {
?><div class="tw"><table class="card"><tr><th><?= t('Version','Version') ?></th><th><?= t('Skapad','Created') ?></th><th><?= t('Storlek','Size') ?></th><th><?= t('Databas','Database') ?></th><th></th></tr>
<?php foreach($B as $b): ?><tr><td><?= h($b['v']) ?></td><td><?= h(substr($b['d'],0,4).'-'.substr($b['d'],4,2).'-'.substr($b['d'],6,2).' '.substr($b['d'],9,2).':'.substr($b['d'],11,2)) ?></td><td><?= $b['s']>10485760?round($b['s']/1048576,1).' MB':round($b['s']/1024).' kB' ?></td><td><?php
$jb=$b['job'];
if($jb&&in_array($jb['state'],['running','queued'],true)):
?><span class="mut">⏳ <?= h(t('Pågår i bakgrunden','Running in the background')) ?><?= !empty($jb['msg'])?' – '.h($jb['msg']):'' ?></span><?php elseif($jb&&$jb['state']==='failed'): ?><span class="badt">✖ <?= h(t('Databasen misslyckades: ','Database failed: ')) ?><?= h($jb['msg']??'') ?></span><?php
else: echo $b['db']?'✔':'–';
endif;
?></td><td class="inline"><a class="btn sm" href="update.php?dl=<?= h(urlencode($b['n'])) ?>"><?= t('Ladda ner','Download') ?></a><form method="post" onsubmit="return confirm('<?= h(t('Återställa filerna från version ','Restore the files from version ')).h($b['v']) ?>? <?= h($b['db']?t('Filer och databas återställs. Nuvarande version (filer och databas) säkerhetskopieras först.','Files and database are restored. The current version (files and database) is backed up first.'):t('Bara filerna återställs (backupen saknar databas). Nuvarande version säkerhetskopieras först.','Only the files are restored (the backup has no database). The current version is backed up first.')) ?>')"><?= csrf_field() ?><input type="hidden" name="a" value="restore"><input type="hidden" name="bk" value="<?= h($b['n']) ?>"><button class="btn warn sm"<?= ($b['job']&&in_array($b['job']['state'],['running','queued'],true))?' disabled':'' ?>><?= t('Återställ','Restore') ?></button></form><form method="post" onsubmit="return confirm('<?= h(t('Ta bort backupen ','Delete the backup ')).h($b['n']) ?>?')"><?= csrf_field() ?><input type="hidden" name="a" value="delete"><input type="hidden" name="bk" value="<?= h($b['n']) ?>"><button class="btn danger sm"><?= t('Ta bort','Delete') ?></button></form></td></tr>
<?php endforeach; ?></table></div><?php } ?>
<?php if(array_filter($B,fn($x)=>$x['job']&&in_array($x['job']['state'],['running','queued'],true))): ?><script nonce="<?= CSPN ?>">
setTimeout(function () {
    location.reload();
}, 15000);
</script><?php endif; ?>
<?php endif; ?>
<form method="post" class="inline" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="a" value="bdir_save"><label class="f"><?= t('Backupmapp (absolut sökväg, tomt = standard)','Backup folder (absolute path, empty = default)') ?><input name="backup_dir" value="<?= h(setting('backup_dir','')) ?>" placeholder="/var/backups/vmmon" size="40"></label><button class="btn"><?= t('Spara','Save') ?></button></form>
<p class="mut"><?= t('Används nu: ','In use: ') ?><code><?= h((string)$bdir?:'–') ?></code><?php if(!empty($GLOBALS['BDIR_BAD'])): ?> <b class="badt"><?= sprintf(h(t('Den valda mappen %s kan inte skrivas av webbservern – standardmappen används.','The chosen folder %s cannot be written by the web server – the default folder is used.')),h($GLOBALS['BDIR_BAD'])) ?></b><?php endif; ?></p>
<?php bottom();
