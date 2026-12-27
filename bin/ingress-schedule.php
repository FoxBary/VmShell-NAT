<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/check-ingress.php';
umask(0027);
$path=getenv('CLOUDNAT_INGRESS')?:'/etc/cloudnat-ingress/products.json';
if (!is_file($path) || is_link($path) || fileperms($path)&0022 || filesize($path)>65536)
    throw new RuntimeException('Unsafe ingress configuration');
$config=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
if (!is_array($config) || !$config) throw new RuntimeException('Empty ingress schedule');
$p=CloudNAT\pool();
$failed=false;
foreach ($config as $node=>$cfg) {
    try {
        $results=$p->inspectIngress($node,$cfg['ingress'],$cfg['source'],$cfg['products'],$cfg['limit']??10,'sshGreeting');
        echo json_encode(['node'=>$node,'checks'=>$results],JSON_THROW_ON_ERROR),"\n";
        if (in_array('error',$results,true)) $failed=true;
    } catch (Throwable $e) {
        $failed=true;
        fwrite(STDERR,json_encode(['node'=>$node,'error'=>'Check configuration and lease state'])."\n");
    }
}
exit($failed?1:0);
