<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use function CloudNAT\home;
umask(0077);
set_error_handler(static function($level,$message){throw new RuntimeException($message);});
const MAGIC="CloudNAT\x01";
const FILES=['config.json','leases.sqlite','deployment.json'];
const BLOCK=65536;
function ensure($ok,string $message):void {
    if (!$ok) throw new RuntimeException($message);
}
function writeAll($stream,string $data):void {
    ensure(fwrite($stream,$data)===strlen($data),'Incomplete write');
}
function readExact($stream,int $len):string {
    $data=fread($stream,$len);
    ensure(strlen($data)===$len,'Truncated archive');
    return $data;
}
function finish($stream):void {
    ensure(fflush($stream) && fsync($stream) && fclose($stream),'Cannot persist file');
}
function privateDir(string $path):string {
    ensure(is_dir($path) && !is_link($path) && !(fileperms($path)&0077),'Require private directory (0700)');
    return realpath($path);
}
function staging(string $dir):string {
    $path=$dir.'/.cn-'.bin2hex(random_bytes(12));
    mkdir($path,0700);
    return $path;
}
function cleanup(string $dir):void {
    foreach (new FilesystemIterator($dir) as $file) unlink($file->getPathname());
    rmdir($dir);
}
function snapshotFiles(string $dir):array {
    $root=realpath(home());
    ensure($root && is_file("$root/leases.sqlite") && !is_link("$root/leases.sqlite"),'Missing live database');
    $configs=[];
    foreach (['config.json','deployment.json'] as $f) {
        if ($f==='deployment.json' && !file_exists("$root/$f")) continue;
        ensure(!is_link("$root/$f") && is_file("$root/$f"),'Invalid configuration');
        $configs[$f]=hash_file('sha256',"$root/$f");
        copy("$root/$f","$dir/$f");
    }
    $db=new PDO("sqlite:$root/leases.sqlite");
    $db->exec('PRAGMA busy_timeout=10000');
    $db->exec('VACUUM INTO '.$db->quote("$dir/leases.sqlite"));
    foreach ($configs as $f=>$hash)
        ensure($hash===hash_file('sha256',"$root/$f") && $hash===hash_file('sha256',"$dir/$f"),'Configuration changed during backup');
    ensure(isset($configs['deployment.json'])===is_file("$root/deployment.json"),'Deployment changed during backup');
    $manifest=['created'=>time(),'files'=>[]];
    foreach (FILES as $file) if (is_file("$dir/$file"))
        $manifest['files'][$file]=[filesize("$dir/$file"),hash_file('sha256',"$dir/$file")];
    return $manifest;
}
function packSnapshot(string $stage,string $key,array $manifest):void {
    $out=fopen("$stage/archive",'xb');
    [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
    writeAll($out,MAGIC.$header);
    $push=static function(string $body,int $tag=0) use(&$state,$out){
        $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$body,'',$tag);
        writeAll($out,pack('N',strlen($cipher)).$cipher);
    };
    $push(json_encode($manifest,JSON_THROW_ON_ERROR));
    foreach ($manifest['files'] as $name=>[$length]) {
        $in=fopen("$stage/$name",'rb');
        while ($length>0) {
            $chunk=readExact($in,min($length,BLOCK));
            $push($chunk);
            $length-=strlen($chunk);
        }
        fclose($in);
    }
    $push('',SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    finish($out);
}
function unpackSnapshot(string $file,string $stage,string $key):array {
    ensure(is_file($file) && !is_link($file),'Missing archive');
    $in=fopen($file,'rb');
    ensure(readExact($in,strlen(MAGIC))===MAGIC,'Invalid format');
    $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(
        readExact($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES),$key);
    $pull=static function(int $tag=0) use(&$state,$in){
        $len=unpack('N',readExact($in,4))[1];
        ensure($len>=17 && $len<=BLOCK+17,'Invalid frame size');
        $result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,readExact($in,$len));
        ensure($result!==false && $result[1]===$tag,'Backup authentication failed');
        return $result[0];
    };
    $manifest=json_decode($pull(),true,16,JSON_THROW_ON_ERROR);
    ensure(isset($manifest['files']['config.json'],$manifest['files']['leases.sqlite']),'Missing required files');
    foreach ($manifest['files'] as $name=>[$length,$hash]) {
        ensure(in_array($name,FILES,true) && is_int($length) && $length>0,'Invalid entry');
        $out=fopen("$stage/$name",'xb');
        while ($length>0) {
            $chunk=$pull();
            ensure(strlen($chunk)===min(BLOCK,$length),'Entry size mismatch');
            writeAll($out,$chunk);
            $length-=strlen($chunk);
        }
        finish($out);
        ensure(hash_equals($hash,hash_file('sha256',"$stage/$name")),'File checksum failed');
    }
    ensure($pull(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)==='' && fread($in,1)==='','Invalid archive ending');
    fclose($in);
    $db=new PDO("sqlite:$stage/leases.sqlite");
    ensure($db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN)===['ok'],'SQLite integrity failure');
    $cfg=json_decode(file_get_contents("$stage/config.json"),true,64,JSON_THROW_ON_ERROR);
    $deploy=is_file("$stage/deployment.json")?json_decode(file_get_contents("$stage/deployment.json"),true,64,JSON_THROW_ON_ERROR):[];
    $registered=$db->query("SELECT count(*) FROM sqlite_master WHERE type='table' AND name='cn_registry'")->fetchColumn()
        ? (int)$db->query('SELECT count(*) FROM cn_registry')->fetchColumn() : 0;
    ensure(count($cfg['nodes'])>0 && (int)$db->query('SELECT count(*) FROM cn_nodes')->fetchColumn()===count($cfg['nodes'])+$registered,'Node count mismatch');
    $pool=new CloudNAT\Pool("$stage/leases.sqlite",$cfg['nodes'],$deploy);
    $inventory=$pool->inventory();
    foreach ($inventory as $node=>$stats) $manifest['revisions'][$node]=$stats['sync']['revision'];
    $manifest['leases']=count($pool->all());
    return $manifest;
}
function checkArchive(string $file,string $parent,string $key,?string $target=null):array {
    $stage=staging($parent);
    try {
        $info=unpackSnapshot($file,$stage,$key);
        if ($target!==null) {
            ensure(!file_exists($target) && !is_link($target),'Refusing existing destination');
            mkdir($target,0700);
            $created=[];
            try {
                foreach (FILES as $name) if (is_file("$stage/$name")) {
                    link("$stage/$name","$target/$name");
                    $created[]="$target/$name";
                }
                $info['restored']=$target;
            } catch(Throwable $e) {
                foreach ($created as $path) unlink($path);
                rmdir($target);
                throw $e;
            }
        }
        return $info;
    } finally {cleanup($stage);}
}
try {
    $command=$argv[1]??'';
    $keyfile=getenv('CLOUDNAT_BACKUP_KEY')?:'/etc/cloudnat-backup/key';
    if ($command==='init') {
        privateDir(dirname($keyfile));
        $fd=fopen($keyfile,'xb');
        writeAll($fd,sodium_crypto_secretstream_xchacha20poly1305_keygen());
        finish($fd);
        echo "Created backup key. Store an offline copy.\n";exit;
    }
    ensure(is_file($keyfile) && !is_link($keyfile) && !(fileperms($keyfile)&0077) && filesize($keyfile)===32,'Require separate 0600 backup key');
    $key=file_get_contents($keyfile);
    $store=privateDir(getenv('CLOUDNAT_BACKUPS')?:'/var/backups/cloudnat');
    ensure(!str_starts_with(realpath($keyfile),$store.'/'),'Keep key outside the archive directory');
    ensure(!is_link("$store/.lock"),'Invalid lock');
    $lock=fopen("$store/.lock",'c');
    ensure(flock($lock,LOCK_EX|LOCK_NB),'Backup operation already active');
    if ($command==='create') {
        $keep=filter_var(getenv('CLOUDNAT_KEEP')===false?14:getenv('CLOUDNAT_KEEP'),FILTER_VALIDATE_INT);
        ensure($keep>=2 && $keep<=365,'Retention must be 2–365');
        $stage=staging($store);
        try {
            packSnapshot($stage,$key,snapshotFiles($stage));
            $info=checkArchive("$stage/archive",$store,$key);
            $dest=$store.'/cloudnat-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.cnb';
            link("$stage/archive",$dest);
            $info['archive']=$dest;
        } finally {cleanup($stage);}
        $archives=[];
        foreach (new FilesystemIterator($store) as $f) {
            if ($f->isFile() && !$f->isLink() && preg_match('/^cloudnat-\d{8}-\d{6}-[a-f0-9]{12}\.cnb$/D',$f->getFilename())
                && $f->getPathname()!==$dest) $archives[$f->getPathname()]=$f->getMTime();
        }
        arsort($archives);
        foreach (array_slice(array_keys($archives),$keep-1) as $old) unlink($old);
    } elseif ($command==='verify') {
        $info=checkArchive($argv[2],$store,$key);
    } elseif ($command==='restore') {
        $target=$argv[3];
        ensure(str_starts_with($target,'/') && basename($target)!=='','Require absolute new path');
        $info=checkArchive($argv[2],privateDir(dirname($target)),$key,$target);
    } else throw new RuntimeException('Use init | create | verify ARCHIVE | restore ARCHIVE NEW_PATH');
    echo json_encode($info,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e) {fwrite(STDERR,"CloudNAT backup: ".$e->getMessage()."\n");exit(1);}
