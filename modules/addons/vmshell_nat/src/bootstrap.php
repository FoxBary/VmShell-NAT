<?php
namespace CloudNAT;
require_once __DIR__.'/Pool.php';
function home(): string {return getenv('CLOUDNAT_HOME') ?: '/var/lib/cloudnat';}
function secretHome(): string {
    $dir=getenv('CLOUDNAT_SECRETS') ?: '/etc/cloudnat-control';
    if (!is_dir($dir) || !is_dir(home()) || realpath($dir)===realpath(home()))
        throw new \RuntimeException('Separate secrets directory required');
    return $dir;
}
function pool(): Pool {
    static $p;
    if (!$p) {
        $cfg=json_decode(file_get_contents(home().'/config.json'),true,512,JSON_THROW_ON_ERROR);
        $file=home().'/deployment.json';
        $p=new Pool(home().'/leases.sqlite',$cfg['nodes'],is_file($file)?json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR):[],getenv('CLOUDNAT_INVENTORY') ?: null);
    }
    return $p;
}
function esc($s): string { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
