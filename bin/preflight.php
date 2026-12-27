<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
$errors=0;
function checkInstall(bool $ok,string $label): void {
    global $errors;
    echo ($ok?'OK ':'FAIL ').$label.PHP_EOL;
    if (!$ok) ++$errors;
}
checkInstall(PHP_VERSION_ID>=80100 && PHP_INT_SIZE===8,'PHP 8.1+ 64-bit');
foreach (['pdo_sqlite','pdo_mysql','sodium','json'] as $ext) checkInstall(extension_loaded($ext),$ext);
$home=CloudNAT\home();
checkInstall(str_starts_with($home,'/') && !is_link($home) && is_dir($home) && is_writable($home)
    && (fileperms($home)&0777)===0700,'CLOUDNAT_HOME writable 0700');
foreach (['config.json','deployment.json','leases.sqlite'] as $name) {
    $path="$home/$name";
    if ($name!=='config.json' && !file_exists($path) && !is_link($path)) continue;
    checkInstall(!is_link($path) && is_file($path) && is_readable($path) && (fileperms($path)&0777)===0600
        && ($name!=='leases.sqlite' || is_writable($path)), "$name 0600");
}
$id=filter_var($argv[1]??null,FILTER_VALIDATE_INT);
checkInstall($id && CloudNAT\AdminAccess::role($id)==='owner','owner admin ID');
if ($errors) exit(1);
try {
    $read=static fn($name)=>json_decode(file_get_contents("$home/$name"),true,32,JSON_THROW_ON_ERROR);
    $nodes=$read('config.json')['nodes']??null;
    if (!$nodes || !is_array($nodes)) throw new RuntimeException();
    $deployment=is_file("$home/deployment.json")?$read('deployment.json'):[];
    if (array_diff_key($deployment,$nodes)) throw new RuntimeException();
    new CloudNAT\Pool(':memory:',$nodes,$deployment);
    checkInstall(true,'node configuration and SQLite schema');
} catch (Throwable $e) {
    checkInstall(false,'check nodes, address pools and deployment.json');
}
exit($errors?1:0);
