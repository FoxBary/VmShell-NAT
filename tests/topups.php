<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function top($v){if(!$v)throw new Exception('topup test at '.debug_backtrace()[0]['line']);}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$p=new CloudNAT\Pool($home.'/topup.db',$n);
$p->savePlan('cn01',101,1,['name'=>'Paid','trafficGiB'=>1,'mbps'=>50,'overageMbps'=>3,'ports'=>500,'maps'=>4,'ipv6'=>0,'limit'=>5],1);
$p->provision(7,101,11,42,'10.100.1.11');
$p->provision(7,101,12,42,'10.100.1.12');
$state=new PDO('sqlite:'.$home.'/topup.db');
$month=gmdate('Y-m');
$state->exec("INSERT INTO cn_usage(service,owner,month,up) VALUES(11,42,'$month',1073741824),(12,42,'$month',1073741824)");
$rates=fn()=>$p->snapshot('cn01')['guard']['rates'];
$both=['10.100.1.11'=>3,'10.100.1.12'=>3];
top($rates()===$both);
$db=new PDO('sqlite::memory:');
$date=(new DateTimeImmutable())->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
$db->exec("CREATE TABLE tblhosting(id INTEGER,userid INTEGER,packageid INTEGER,server INTEGER,domainstatus TEXT);
CREATE TABLE tblhostingaddons(id INTEGER,addonid INTEGER,hostingid INTEGER,status TEXT,orderid INTEGER,billingcycle TEXT);
CREATE TABLE tblorders(id INTEGER,userid INTEGER,invoiceid INTEGER,status TEXT);
CREATE TABLE tblinvoices(id INTEGER,userid INTEGER,status TEXT,total NUMERIC,datepaid TEXT);
CREATE TABLE tblinvoiceitems(id INTEGER,userid INTEGER,invoiceid INTEGER,type TEXT,relid INTEGER,amount NUMERIC);
INSERT INTO tblhosting VALUES(11,42,101,7,'Active');
INSERT INTO tblhostingaddons VALUES(71,5,11,'Active',12,'One Time');
INSERT INTO tblorders VALUES(12,42,13,'Active');
INSERT INTO tblinvoices VALUES(13,42,'Paid',10,'$date');
INSERT INTO tblinvoiceitems VALUES(21,42,13,'Addon',71,10);");
$run=fn()=>$p->reconcileTopups($db,[5=>10],'Asia/Shanghai');
foreach (["UPDATE tblinvoices SET status='Unpaid'","UPDATE tblhostingaddons SET status='Pending'",
    "UPDATE tblorders SET userid=9","UPDATE tblinvoices SET datepaid='2001-01-01 00:00:00'",
    "UPDATE tblinvoiceitems SET amount=0","INSERT INTO tblinvoiceitems SELECT * FROM tblinvoiceitems"] as $sql) {
    $db->beginTransaction();$db->exec($sql);
    top(!$run()['credited'] && !$p->extraGiB(11,42));
    $db->rollBack();
}
$db->exec("UPDATE tblhostingaddons SET billingcycle='Monthly'");
top($run()['review']===1 && $run()['credited']===0 && !$p->extraGiB(11,42));
top($p->addonReview()[0]['hits']===2 && $p->addonReview()[0]['instance']===71);
try { $p->reconcileTopups(new PDO('sqlite::memory:'),[5=>10],'UTC'); } catch(PDOException $e) {}
top($p->addonReview()[0]['hits']===2);
$db->exec("UPDATE tblhostingaddons SET billingcycle='One Time'");
top($run()['credited']===1 && array_sum($run())===0);
top(!$p->addonReview());
top($p->usage(11,42)['limit']===11*1073741824 && !$p->extraGiB(11,45));
top($rates()===['10.100.1.11'=>50,'10.100.1.12'=>3]);
$db->exec("UPDATE tblinvoiceitems SET relid=72");
top($run()['review']===1 && $p->extraGiB(11,42)===10);
$db->exec("UPDATE tblinvoiceitems SET relid=71;UPDATE tblinvoices SET status='Refunded',datepaid='0000-00-00 00:00:00'");
top($run()['revoked']===1 && $rates()===$both);
$db->exec("UPDATE tblinvoices SET status='Paid',datepaid='$date'");
top(!$run()['credited'] && $p->usage(11,42)['up']===1073741824);
top($p->topupHistory()[0]['revoked']>0 && $p->topupHistory()[0]['invoice']===13);
echo "PASS · monthly addon payment, replay, owner scope, anomaly, refund and rate recovery\n";

$db->exec("ALTER TABLE tblhosting ADD dedicatedip TEXT DEFAULT '10.100.1.11';
UPDATE tblhostingaddons SET id=72,addonid=6;
UPDATE tblinvoiceitems SET id=22,relid=72");
$spec=['product'=>101,'since'=>72,'ports'=>200,'mbps'=>25];
$upgrade=fn($change=[])=>$p->reconcileUpgrades($db,[6=>$change+$spec]);
foreach (["UPDATE tblhosting SET dedicatedip='10.100.1.12'","UPDATE tblinvoices SET status='Unpaid'",
    "UPDATE tblhostingaddons SET billingcycle='Monthly'","UPDATE tblorders SET status='Fraud'",
    "UPDATE tblinvoiceitems SET amount=0","INSERT INTO tblinvoiceitems SELECT * FROM tblinvoiceitems"] as $sql) {
    $db->beginTransaction();$db->exec($sql);
    top(!$upgrade()['credited'] && $p->get(11)['last']===10499);
    $db->rollBack();
}
top(!$upgrade(['since'=>73])['credited']);
top(isset($upgrade(['ports'=>501])['review'][72]));
top(isset($upgrade(['mbps'=>9999])['review'][72]));
top($p->addonReview()[0]['kind']==='capacity' && $p->addonReview()[0]['instance']===72);
$run();
top(count($p->addonReview())===1);
top($upgrade()['credited']===1 && !$p->addonReview());
echo "PASS · one-time traffic addon, review stream isolation, failed query retention and resolution\n";
$rev=$p->syncState('cn01')['revision'];
top($upgrade(['ports'=>490])===['credited'=>0,'revoked'=>0,'review'=>[]]);
top($p->syncState('cn01')['revision']===$rev && $p->get(11)['last']===10699);
top($p->subscription(11)['mbps']===75 && $p->subscription(11)['ports']===700);
top($p->get(12)['first']===11000 && $rates()===$both);
top(!$p->reconcileTopups($db,[6=>10],'Asia/Shanghai')['credited']);
$state->exec('UPDATE cn_usage SET up=0 WHERE service=11');
top($rates()['10.100.1.11']===75);
$p->map(11,42,'tcp',10699,80);
$db->exec("UPDATE tblinvoices SET status='Refunded'");
top($upgrade()['review'][72]==='Session fence required');
$p=new CloudNAT\Pool($home.'/topup.db',$n,['cn01'=>['sessionFence'=>true]]);
$p->applySessionFence('cn01');
$upgrade=fn()=>$p->reconcileUpgrades($db,[6=>$spec]);
top($upgrade()['review'][72]==='Existing mapping requires review');
top($p->get(11)['last']===10699);
$p->map(11,42,'tcp',10699,null);
$before=$p->snapshot('cn01')['guard']['epochs'];
top($upgrade()['revoked']===1 && $p->get(11)['last']===10499);
$after=$p->snapshot('cn01')['guard']['epochs'];
top($before['10.100.1.11']!==$after['10.100.1.11'] && $before['10.100.1.12']===$after['10.100.1.12']);
top($p->subscription(11)['mbps']===50 && $p->upgradeHistory()[0]['revoked']>0);
$db->exec("UPDATE tblinvoices SET status='Paid'");
top(!$upgrade()['credited']);
echo "PASS · paid port and bandwidth addons, conflict guards, rate priority, fenced refund and replay\n";
$db->exec("UPDATE tblhostingaddons SET id=73,addonid=7; UPDATE tblinvoiceitems SET id=23,relid=73");
$p=new CloudNAT\Pool($home.'/topup.db',$n,['cn01'=>['sessionFence'=>true,'routed6'=>'2001:db8:5::/64']]);
$spec6=['product'=>101,'since'=>73,'ports'=>0,'mbps'=>0,'ipv6'=>2];
$run6=fn()=>$p->reconcileUpgrades($db,[7=>$spec6]);
$rev=$p->syncState('cn01')['revision'];
foreach (['2001:db8:5::','2001:db8:6::1'] as $invalid) {
    try { $p->configureIPv6('cn01',$rev,0,$invalid,1); } catch(RuntimeException $e) {continue;}
    throw new Exception('invalid routed prefix accepted');
}
$p->configureIPv6('cn01',$rev,0,'2001:db8:5::1 2001:db8:5::2',1);
$state->exec("INSERT INTO cn_reservations VALUES(91,42,101,7,'cn01',5,1,253402300799)");
top(isset($run6()['review'][73]) && !$p->addresses(11,42));
$p->releaseReservation(91,42);
top($run6()['credited']===1 && !$run6()['credited']);
top($p->subscription(11)['ipv6']===2 && $p->upgradeHistory()[0]['ipv6']===2);
top($p->snapshot('cn01')['guard']['ipv6']['10.100.1.11']===['2001:db8:5::1','2001:db8:5::2']);
$db->exec("UPDATE tblinvoices SET status='Refunded'");
top($run6()['revoked']===1 && !$p->addresses(11,42) && $p->addressPool('cn01')['free']===0);
$held=$p->quarantinedUpgrades();
top(count($held)===2);
$release=fn()=>$p->releaseUpgradeAddress(73,'cn01','2001:db8:5::1',$held[0]['revision'],'OPS-100');
function blockRelease($cb){try{$cb();}catch(RuntimeException $e){return;}throw new Exception('unsafe release');}
blockRelease($release);
$state->exec('UPDATE cn_upgrade6 SET expires=1');
blockRelease($release);
$proof=$p->snapshot('cn01');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
blockRelease(fn()=>$p->releaseUpgradeAddress(73,'cn01','2001:db8:5::1',$held[0]['revision']+1,'OPS-100'));
$release();
blockRelease($release);
top($p->addressPool('cn01')['free']===1 && count($p->quarantinedUpgrades())===1);
echo "PASS · IPv6 add-on, prefix, reservation priority, refund quarantine, fresh receipt and exact release\n";

$db->exec("UPDATE tblinvoices SET status='Paid'; UPDATE tblhostingaddons SET id=74,addonid=5; UPDATE tblinvoiceitems SET id=24,relid=74");
$traffic=fn()=>$p->reconcileTopups($db,[5=>10],'Asia/Shanghai');
top($traffic()['credited']===1);
$p->change(11,42,'suspended');
top($p->extraGiB(11,42)===10 && array_sum($traffic())===0);
$p->change(11,42,'active');
top($p->extraGiB(11,42)===10);
$p->change(11,42,'retired');
$p->change(11,42,'retired');
top($p->topupHistory()[0]['revoked']>0 && array_sum($traffic())===0);
top($p->topupHistory()[0]['retired'] && !$p->topupHistory()[1]['retired']);
top($state->query("SELECT count(*) FROM cn_events WHERE action='topup-retired'")->fetchColumn()===1);
$state->exec("UPDATE cn_leases SET release_at=1 WHERE service=11");
$proof=$p->snapshot('cn01');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
top($p->reclaim()===1);
$p->provision(7,101,11,42,'10.100.1.11');
top(!$p->extraGiB(11,42) && array_sum($traffic())===0);
echo "PASS · suspension keeps traffic, termination closes once, no replay after reclaim\n";
