<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
umask(0027);
try {
    $file=getenv('CLOUDNAT_RISK')?:'/etc/cloudnat-risk/domains.json';
    if (!is_file($file) || is_link($file) || fileperms($file)&0022 || filesize($file)>131072)
        throw new RuntimeException('Invalid risk configuration');
    $config=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);
    if (!$config || !is_array($config)) throw new RuntimeException('Empty configuration');
    $pool=CloudNAT\pool();
    $cache=[];
    $resolve=static function(string $host,int $family) use (&$cache) {
        if (!isset($cache[$host][$family])) {
            $records=@dns_get_record($host.'.',$family===6?DNS_AAAA:DNS_A)?:[];
            $cache[$host][$family]=array_filter($records,static fn($row)=>($row['type']??null)===($family===6?'AAAA':'A'));
        }
        return $cache[$host][$family];
    };
    $status=0;
    foreach ($config as $node=>$settings) {
        try {
            $result=$pool->refreshRisk($node,$settings,$resolve);
            echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
            if ($result['errors']) $status=2;
        } catch (Throwable $e) {
            fwrite(STDERR,"Refresh rejected for ".json_encode($node)."\n");
            $status=2;
        }
    }
    exit($status);
} catch (Throwable $e) {
    fwrite(STDERR,"Check risk configuration, permissions and controller database\n");
    exit(1);
}
