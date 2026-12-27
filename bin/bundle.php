<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
use function CloudNAT\{pool,home,secretHome};
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
umask(0077);
if ($argc!==3) exit("php bin/bundle.php NODE NEW_OUTPUT_DIRECTORY\n");
[, $id, $dir]=$argv;
$n=pool()->nodes()[$id]??throw new RuntimeException('Unknown node');
$d=pool()->deployment($id);
if (!$d) throw new RuntimeException('Missing deployment');
CloudNAT\Pool::validateTiming($d,pool()->policy($id)['receiptTTL']);
if ($d['lan']===$d['wan'] || !preg_match('~^https://[a-zA-Z0-9.-]+(:[0-9]+)?/[a-zA-Z0-9_/-]+$~D',$d['url']??''))
    throw new RuntimeException('Invalid network configuration');
foreach (['cert','ca','key'] as $k)
    if (!str_starts_with($d[$k]??'','/')) throw new RuntimeException('Absolute certificate paths required');
if ($d['interval']+$d['jitter']+2*$d['timeout']+20>=pool()->policy($id)['receiptTTL'] || $d['maxAge']<=$d['timeout'])
    throw new RuntimeException('Receipt or signature validity too short for deployment');
foreach (['isolateIdentityConflict','isolateGateway','gatewayDNS','gatewayNTP','sessionFence','flowSamples'] as $k)
    if (array_key_exists($k,$d) && !is_bool($d[$k])) throw new RuntimeException("Expected boolean $k");
if (!empty($d['flowSamples']) && empty($d['sessionFence'])) throw new RuntimeException('Session fence required for flow samples');
if ((!empty($d['gatewayDNS']) || !empty($d['gatewayNTP'])) && empty($d['isolateGateway']))
    throw new RuntimeException('Gateway exceptions require isolation');
if (array_key_exists('maxNewTCP',$d) && (!is_int($d['maxNewTCP']) || $d['maxNewTCP']<0 || $d['maxNewTCP']>10000))
    throw new RuntimeException('Invalid maxNewTCP');
$key=sodium_crypto_sign_publickey_from_secretkey(file_get_contents(secretHome().'/signing.key'));
$node=['node'=>$id,'publicKey'=>base64_encode($key)]+
    array_intersect_key($n,array_flip(['ingress','egress','subnet','start','size','slots','sshStart','reserved','slotEgress','extraIngress','slotsPerIngress','allowFallback','echoPeers']))+
    array_intersect_key($d,array_flip(['lan','wan','maxAge','clockSkew','routed6','sessionFence','isolateGateway','gatewayDNS','gatewayNTP','maxNewTCP','flowSamples']));
$link=array_intersect_key($d,array_flip(['cert','ca','key','url','timeout']));
$timer=strtr(file_get_contents(__DIR__.'/../deploy/cloudnat-agent.timer'),[
    'OnBootSec=15s'=>'OnBootSec='.$d['bootDelay'].'s',
    'OnUnitInactiveSec=60s'=>'OnUnitInactiveSec='.$d['interval'].'s',
    'RandomizedDelaySec=5s'=>'RandomizedDelaySec='.$d['jitter'].'s']);
$unit=str_replace('TimeoutStartSec=50','TimeoutStartSec='.(2*$d['timeout']+20),file_get_contents(__DIR__.'/../deploy/cloudnat-agent.service'));
if (!mkdir($dir,0700)) throw new RuntimeException('New destination required');
foreach (['node.json'=>$node,'link.json'=>$link,'cloudnat-agent.timer'=>$timer,'cloudnat-agent.service'=>$unit,'cloudnat-restore.service'=>file_get_contents(__DIR__.'/../deploy/cloudnat-restore.service')] as $name=>$data) {
    $text=is_array($data)?json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n":$data;
    if (file_put_contents("$dir/$name",$text)!==strlen($text)) throw new RuntimeException("Write failed $name");
}
