<?php
if (PHP_SAPI!=='cli') exit;
umask(0077);
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use function CloudNAT\{pool,home,secretHome};
switch ($argv[1]??'') {
    case 'init':
        $key=secretHome().'/signing.key';
        $out=fopen($key,'xb');
        if (!$out) throw new RuntimeException('Cannot create key');
        $pair=sodium_crypto_sign_keypair();
        fwrite($out,sodium_crypto_sign_secretkey($pair));fclose($out);
        echo base64_encode(sodium_crypto_sign_publickey($pair)),PHP_EOL;
        break;
    case 'export':
        $data=json_encode(pool()->snapshot($argv[2]),JSON_THROW_ON_ERROR);
        $sig=sodium_crypto_sign_detached($data,file_get_contents(secretHome().'/signing.key'));
        echo json_encode(['payload'=>base64_encode($data),'signature'=>base64_encode($sig)]),PHP_EOL;
        break;
    case 'preview':
        if (!getenv('CLOUDNAT_DEMO')) exit(1);
        $p=pool();
        for ($i=1;$i<=4;$i++) $p->provision(7,101,$i,$i,'10.100.1.'.($i+1));
        $p->change(3,3,'suspended');
        $p->map(1,1,'tcp',10080,80);
        $rows=$p->all();
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CloudNAT Demo</title><p>本地演示数据</p>';
        require __DIR__.'/../modules/addons/vmshell_nat/src/dashboard.php';
        break;
    default: exit("Usage: php bin/cloudnat.php init | export NODE | preview\n");
}
