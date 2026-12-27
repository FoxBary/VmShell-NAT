<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
umask(0027);
require __DIR__.'/../control/SolusInventory.php';
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\SolusInventory;
try {
    $path=getenv('CLOUDNAT_INVENTORY');
    $config=getenv('CLOUDNAT_SOURCE');
    if (!$path || !$config || !is_file($config) || is_link($config) || (fileperms($config)&0077) || basename($path)!=="inventory.json" || is_link($path.".lock") ||
        !str_starts_with($path,'/') || realpath($config)===realpath($path)) throw new RuntimeException('Check private config and output path');
    $lock=fopen($path.'.lock','c');
    if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Collection already active');
    $cfg=json_decode(file_get_contents($config),true,32,JSON_THROW_ON_ERROR);
    $db=$cfg['database'];
    if (!str_starts_with($db['dsn'],'mysql:')) throw new RuntimeException('Expected read-only MySQL connection');
    $pdo=new PDO($db['dsn'],$db['user'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
    $nodes=json_decode(file_get_contents(CloudNAT\home().'/config.json'),true,32,JSON_THROW_ON_ERROR)['nodes'];
    if ($argc!==1) {
        $candidate=$argv[2]??'';
        if ($argc!==3 || $argv[1]!=='--preflight' || !preg_match('/^[a-z][a-z0-9_-]{0,30}$/D',$candidate)
            || isset($nodes[$candidate]) || !isset($cfg['candidates'][$candidate]))
            throw new RuntimeException('Expected --preflight NODE with independent candidate configuration');
        $nodes[$candidate]=$cfg['candidates'][$candidate];
        $path=dirname($path).'/preflight-'.$candidate.'.json';
    }
    $data=SolusInventory::build($nodes,$cfg,[SolusInventory::class,'fetch'],
        static fn($server,$product,$field)=>SolusInventory::services($pdo,$server,$product,$field));
    SolusInventory::publish($path,$data);
    echo json_encode(['matched'=>count((array)$data['services']),'issues'=>$data['issues']],JSON_THROW_ON_ERROR)."\n";
    exit((array)$data['issues']?2:0);
} catch(Throwable $e) {
    fwrite(STDERR,'Inventory refresh failed: '.(get_class($e)===RuntimeException::class?$e->getMessage():get_class($e))."\n");
    exit(1);
}
