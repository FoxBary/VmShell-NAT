<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
if (!ctype_digit($argv[2]??'') || !(
    ($argc===4 && in_array($argv[1],['cancel','drain','abort'],true)) ||
    ($argc===6 && $argv[1]==='transfer') ||
    (ctype_digit($argv[4]??'') && (($argc===5 && $argv[1]==='preview') || ($argc===6 && $argv[1]==='hold'))))) {
    fwrite(STDERR,"Usage: migration.php preview SERVICE NODE PRODUCT | hold SERVICE NODE PRODUCT DIGEST | cancel|drain|abort SERVICE HOLD_ID | transfer SERVICE HOLD_ID VMID IP\n");
    exit(2);
}
try {
    $p=CloudNAT\pool();
    if ($argv[1]==='drain') {
        echo json_encode(['withdrawalRevision'=>$p->drainMigration((int)$argv[2],$argv[3])],JSON_THROW_ON_ERROR),PHP_EOL;
        exit;
    }
    if (in_array($argv[1],['abort','transfer'],true)) {
        $job=$p->finishMigration((int)$argv[2],$argv[3],$argv[4]??null,$argv[5]??null);
        echo json_encode(['activationJob'=>$job?:null,'reviewPendingJobs'=>!$job],JSON_THROW_ON_ERROR),PHP_EOL;
        exit;
    }
    if ($argv[1]==='cancel') {
        $p->cancelMigration((int)$argv[2],$argv[3]);
        echo "{\"cancelled\":true}\n";
        exit;
    }
    $result=$p->planMigration((int)$argv[2],$argv[3],(int)$argv[4],$argv[5]??null);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),"\n";
    exit($result['errors']?1:0);
} catch(Throwable $e) {
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
