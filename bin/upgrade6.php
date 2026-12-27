<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
$p=CloudNAT\pool();
if ($argc===2 && $argv[1]==='list') {
    echo json_encode($p->quarantinedUpgrades(),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;
} elseif ($argc===7 && $argv[1]==='release' && ctype_digit($argv[2]) && ctype_digit($argv[5])) {
    $p->releaseUpgradeAddress((int)$argv[2],$argv[3],$argv[4],(int)$argv[5],$argv[6]);
    echo "IPv6 released\n";
} else {
    fwrite(STDERR,"Usage: php bin/upgrade6.php list | release INSTANCE NODE ADDRESS REVISION CLEANUP_TICKET\n");
    exit(2);
}
