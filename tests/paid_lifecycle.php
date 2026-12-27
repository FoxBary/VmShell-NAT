<?php
namespace WHMCS\Database {
    final class Capsule {
        public static \PDO $db;
        private int $id;
        public static function connection(){return new self;}
        public function getPdo(){return self::$db;}
        public static function table($table){
            if ($table!=='tblhosting') throw new \Exception($table);
            return new self;
        }
        public function where($field,$id){
            if ($field!=='id') throw new \Exception($field);
            $this->id=$id;
            return $this;
        }
        public function first(){
            $q=self::$db->prepare('SELECT * FROM tblhosting WHERE id=?');
            $q->execute([$this->id]);
            return $q->fetchObject();
        }
    }
}
namespace {
    define('WHMCS',true);
    function add_hook($event,$priority,$handler){$GLOBALS['hooks'][$event]=$handler;}
    function logActivity($msg){$GLOBALS['logs'][]=$msg;}
    function ensurePaid($ok){if (!$ok) throw new Exception('Paid lifecycle failed at '.debug_backtrace()[0]['line']);}
    require __DIR__.'/../modules/addons/vmshell_nat/hooks.php';
    putenv('CLOUDNAT_PAID_PRODUCTS=101');
    $db=WHMCS\Database\Capsule::$db=new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE tblhosting(id INTEGER,userid INTEGER,packageid INTEGER,server INTEGER,orderid INTEGER,domainstatus TEXT,dedicatedip TEXT);
        CREATE TABLE tblorders(id INTEGER,userid INTEGER,invoiceid INTEGER,status TEXT);
        CREATE TABLE tblinvoices(id INTEGER,userid INTEGER,status TEXT,total NUMERIC);
        CREATE TABLE tblinvoiceitems(userid INTEGER,invoiceid INTEGER,type TEXT,relid INTEGER,amount NUMERIC);
        INSERT INTO tblhosting VALUES(11,42,101,7,12,'Pending','');
        INSERT INTO tblorders VALUES(12,42,13,'Pending');
        INSERT INTO tblinvoices VALUES(13,42,'Unpaid',10);
        INSERT INTO tblinvoiceitems VALUES(42,13,'Hosting',11,10)");
    $p=CloudNAT\pool();
    $local=new PDO('sqlite:'.CloudNAT\home().'/leases.sqlite');
    $vars=['params'=>['pid'=>101,'serviceid'=>11,'serverid'=>7]];
    $tick=function()use($local,$hooks){
        $local->exec('UPDATE cn_jobs SET due=1');
        $hooks['AfterCronJob']([]);
    };
    $ack=function($stage,$active)use($p){
        $s=$p->snapshot('cn01');
        ensurePaid(count($s['leases'])===($active?1:0));
        $data=json_encode($s,JSON_THROW_ON_ERROR);
        $signature=sodium_crypto_sign_detached($data,file_get_contents(CloudNAT\secretHome().'/signing.key'));
        file_put_contents(CloudNAT\home().'/'.$stage.'.json',json_encode(['payload'=>base64_encode($data),'signature'=>base64_encode($signature)]));
        $p->acknowledge('cn01',$s['revision'],$s['digest'],true);
    };
    ensurePaid($hooks['PreModuleCreate']($vars)===['abortcmd'=>true]);
    ensurePaid(!$p->inventory()['cn01']['orders']);
    $db->exec("UPDATE tblinvoices SET status='Paid'");
    ensurePaid($hooks['PreModuleCreate']($vars)===[]);
    $db->exec("UPDATE tblhosting SET dedicatedip='10.100.1.8'");
    $hooks['AfterModuleCreate']($vars);
    ensurePaid(!$p->get(11) && $p->jobs()[0]['status']==='retry');
    $db->exec("UPDATE tblhosting SET domainstatus='Active'; UPDATE tblorders SET status='Active'");
    $tick();
    $ack('created',true);
    ensurePaid($p->jobs()[0]['status']==='applied' && !$p->inventory()['cn01']['orders']);
    $db->exec("UPDATE tblhosting SET domainstatus='Suspended'");
    $hooks['AfterModuleSuspend']($vars);
    $ack('paused',false);
    $hooks['AfterModuleUnsuspend']($vars);
    ensurePaid($p->get(11)['state']==='suspended' && $p->jobs()[0]['status']==='retry');
    $db->exec("UPDATE tblhosting SET domainstatus='Active'; UPDATE tblinvoices SET status='Refunded'");
    $tick();
    ensurePaid($p->jobs()[0]['status']==='review' && $p->get(11)['state']==='suspended');
    $ack('refunded',false);
    $db->exec("UPDATE tblinvoices SET status='Paid',id=14; UPDATE tblorders SET invoiceid=14; UPDATE tblinvoiceitems SET invoiceid=14");
    $p->requeue($p->jobs()[0]['id'],1);
    $tick();
    ensurePaid($p->jobs()[0]['status']==='review' && $p->get(11)['state']==='suspended');
    $db->exec("UPDATE tblinvoices SET id=13; UPDATE tblorders SET invoiceid=13; UPDATE tblinvoiceitems SET invoiceid=13");
    $p->requeue($p->jobs()[0]['id'],1);
    $tick();
    $ack('resumed',true);
    $db->exec("UPDATE tblhosting SET domainstatus='Terminated'");
    $hooks['AfterModuleTerminate']($vars);
    $ack('terminated',false);
    ensurePaid($p->get(11)['state']==='retired');
    $hooks['AfterModuleUnsuspend']($vars);
    $tick();
    ensurePaid($p->get(11)['state']==='retired' && !$p->snapshot('cn01')['leases']);
    echo "PASS · paid lifecycle hooks, delayed status, refund, invoice substitution, verified resume and termination\n";
}
