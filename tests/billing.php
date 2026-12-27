<?php
namespace WHMCS\Database {
    class Capsule {
        public static \PDO $db;
        static function connection(){return new self;}
        function getPdo(){return self::$db;}
    }
}
namespace {
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function bill($ok){if (!$ok)throw new Exception('billing assertion at '.debug_backtrace()[0]['line']);}
function invalidBill($f){try{$f();}catch(RuntimeException $e){bill($e->getMessage()==='Initial paid invoice not verified');return;}throw new Exception('accepted invalid bill');}
$db=WHMCS\Database\Capsule::$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE tblhosting(id INTEGER,userid INTEGER,packageid INTEGER,server INTEGER,orderid INTEGER,domainstatus TEXT);
CREATE TABLE tblorders(id INTEGER,userid INTEGER,invoiceid INTEGER,status TEXT);
CREATE TABLE tblinvoices(id INTEGER,userid INTEGER,status TEXT,total NUMERIC);
CREATE TABLE tblinvoiceitems(userid INTEGER,invoiceid INTEGER,type TEXT,relid INTEGER,amount NUMERIC);
INSERT INTO tblhosting VALUES(11,42,101,7,12,'Active');
INSERT INTO tblorders VALUES(12,42,13,'Pending');
INSERT INTO tblinvoices VALUES(13,42,'Paid',10);
INSERT INTO tblinvoiceitems VALUES(42,13,'Hosting',11,10);");
$s=(object)['id'=>11,'userid'=>42,'packageid'=>101,'server'=>7,'domainstatus'=>'Active','dedicatedip'=>'10.100.1.11'];
$n=json_decode(file_get_contents(CloudNAT\home().'/config.json'),true)['nodes'];
$p=new CloudNAT\Pool(CloudNAT\home().'/billing.db',$n);
putenv('CLOUDNAT_PAID_PRODUCTS=101');
foreach (["UPDATE tblinvoices SET status='Unpaid'","UPDATE tblinvoices SET status='Refunded'",
    "UPDATE tblorders SET status='Fraud'","UPDATE tblorders SET userid=2","UPDATE tblhosting SET orderid=99",
    "UPDATE tblinvoiceitems SET relid=22","UPDATE tblinvoiceitems SET type='Addon'",
    "UPDATE tblinvoiceitems SET amount=0","INSERT INTO tblinvoiceitems SELECT * FROM tblinvoiceitems"] as $sql) {
    $db->beginTransaction();
    $db->exec($sql);
    invalidBill(fn()=>$p->reserveOrder($s));
    invalidBill(fn()=>$p->provision(7,101,11,42,'10.100.1.11'));
    bill(!$p->inventory()['cn01']['orders']);
    $db->rollBack();
}
$a=$p->reserveOrder($s);
$p->releaseReservation(11,42,$a['attempt']);
$b=$p->reserveOrder($s);
$p->releaseReservation(11,42,$a['attempt']);
bill(count($p->inventory()['cn01']['orders'])===1 && $a['attempt']!==$b['attempt']);
putenv('CLOUDNAT_PAID_PRODUCTS');
$db->exec("UPDATE tblinvoices SET status='Refunded'");
$j=$p->enqueue(11,'create',$s);
bill($p->runJob($j,$s)==='review' && !$p->get(11));
$db->exec("UPDATE tblinvoices SET status='Paid',id=14; UPDATE tblorders SET invoiceid=14; UPDATE tblinvoiceitems SET invoiceid=14");
$p->requeue($j,1);
bill($p->runJob($j,$s)==='review' && !$p->get(11));
$db->exec("UPDATE tblinvoices SET id=13; UPDATE tblorders SET invoiceid=13; UPDATE tblinvoiceitems SET invoiceid=13");
$p->requeue($j,1);
bill($p->runJob($j,$s)==='sync' && $p->get(11)['ssh']===3001);
bill(!$p->inventory()['cn01']['orders']);
echo "PASS · paid order identity, invoice replay, refund, retry and delayed failure\n";
}
