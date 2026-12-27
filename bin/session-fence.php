<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
if ($argc!==3 || $argv[2]!=='--apply') exit("Usage: php bin/session-fence.php NODE --apply\n");
$p=CloudNAT\pool();
$p->applySessionFence($argv[1]);
echo 'revision '.$p->syncState($argv[1])['revision']."\n";
