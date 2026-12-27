<?php
namespace WHMCS\Database {
    class Capsule {
        private $match=true;
        public static int $product=101;
        public static string $ip='';
        public static string $status='Active';
        static function table($name){if ($name!=='tblhosting') throw new \Exception('table');return new self();}
        function where($key,$value){$this->match=$this->match && $this->first()->$key==$value;return $this;}
        function exists(){return $this->match;}
        function first(){return (object)['id'=>99,'server'=>7,'packageid'=>self::$product,'userid'=>42,'dedicatedip'=>self::$ip,'domainstatus'=>self::$status];}
    }
}
namespace {
    define('WHMCS',true);
    function add_hook($name,$priority,$f){$GLOBALS['hooks'][$name]=$f;}
    function logActivity($msg){$GLOBALS['logs'][]=$msg;}
    function expect($ok){if (!$ok) throw new Exception('Hook assertion failed');}
    require __DIR__.'/../modules/addons/vmshell_nat/hooks.php';
    require __DIR__.'/../modules/addons/vmshell_nat/vmshell_nat.php';
    $config=CloudNAT\home().'/config.json';
    $data=json_decode(file_get_contents($config),true);
    $data['nodes']['cn01']['products'][]=102;
    file_put_contents($config,json_encode($data));
    file_put_contents(CloudNAT\home().'/access.json','{"5":"owner"}');
    putenv('CLOUDNAT_ADMIN_ACCESS='.CloudNAT\home().'/access.json');
    expect(vmshell_nat_activate()['status']==='success');
    $params=['params'=>['serviceid'=>99]];
    $page=['service'=>(object)['id'=>99]];
    putenv('CLOUDNAT_RESERVE_PRODUCTS=101');
    $create=['params'=>['pid'=>101,'serviceid'=>99,'serverid'=>7]];
    expect($hooks['PreModuleCreate'](['params'=>['pid'=>102]])===[]);
    expect($hooks['PreModuleCreate']($create)===[]);
    expect(count(CloudNAT\pool()->inventory()['cn01']['orders'])===1);
    $hooks['AfterModuleCreateFailed']($create);
    expect(!CloudNAT\pool()->inventory()['cn01']['orders']);
    expect($hooks['PreModuleCreate']($create)===[]);
    $hooks['AfterModuleCreate']($params);
    expect(CloudNAT\pool()->jobs()[0]['status']==='retry' && count($logs)===1);
    $_SESSION=['adminid'=>5,'cn_admin_token'=>'valid'];
    $_POST=['cn_retry'=>1,'cn_admin_token'=>'wrong'];
    ob_start();vmshell_nat_output([]);ob_end_clean();
    expect(!CloudNAT\pool()->dueJobs());
    $_POST['cn_admin_token']='valid';
    ob_start();vmshell_nat_output([]);$html=ob_get_clean();
    expect(str_contains($html,'已排队') && count(CloudNAT\pool()->dueJobs())===1);
    $_POST=[];
    WHMCS\Database\Capsule::$ip='10.100.1.23';
    $hooks['AfterCronJob']([]);
    expect(CloudNAT\pool()->jobs()[0]['status']==='sync');
    $hooks['AfterModuleCreate']($params);
    expect(count(CloudNAT\pool()->all())===1);
    $_SESSION=['uid'=>23];
    $render=$hooks['ClientAreaProductDetailsOutput'];
    expect($render($page)==='');
    $_SESSION=['uid'=>42];
    expect(str_contains($render($page),'ssh -p 3001'));
    $_POST=['cn_nonce'=>'invalid','cn_service'=>99,'cn_src'=>10003,'cn_dst'=>443,'cn_protocol'=>'tcp'];
    expect($render($page)==='Invalid request');
    $_POST['cn_nonce']=$_SESSION['cloudnat_nonce'];
    $_POST['cn_revision']=CloudNAT\pool()->syncState('cn01')['revision'];
    expect(str_contains($render($page),'tcp/10003'));
    $pool=CloudNAT\pool();
    $rev=$pool->syncState('cn01')['revision'];
    $_POST=['cn_service'=>99,'cn_nonce'=>$_SESSION['cloudnat_nonce'],'cn_batch'=>'preview','cn_revision'=>$rev,
           'cn_lines'=>"tcp 10004 80\nudp 10004 53"];
    expect(str_contains($render($page),'Apply Preview'));
    expect($pool->syncState('cn01')['revision']===$rev);
    $_POST['cn_batch']='commit';
    $_POST['cn_ticket']=$_SESSION['cn_batch'][99][0];
    $_POST['cn_lines']='tcp 10006 22';
    expect(str_contains($render($page),'udp/10004'));
    expect(!str_contains($pool->get(99)['overrides'],'10006'));
    expect($pool->syncState('cn01')['revision']===$rev+1);
    expect(str_contains($render($page),'Preview expired'));
    $_POST=['cn_service'=>99,'cn_nonce'=>$_SESSION['cloudnat_nonce'],'cn_protocol'=>'tcp','cn_src'=>10004,'cn_close'=>'1','cn_revision'=>$rev+1];
    expect(str_contains($render($page),'Port closure unavailable'));
    $s=$pool->snapshot('cn01');
    $pool->acknowledge('cn01',$s['revision'],$s['digest'],true,['agent_version'=>'0.9.10','closed_ports'=>true]);
    expect(str_contains($render($page),'Closed'));
    expect(str_contains($pool->get(99)['overrides'],'off'));
    unset($_POST['cn_close']);
    $_POST['cn_revision']=$rev+2;
    expect(!str_contains($render($page),'tcp/10004'));
    $_POST=[];
    $hooks['AfterModuleChangePackage'](['params'=>['serviceid'=>99,'pid'=>102]]);
    expect(CloudNAT\pool()->subscription(99)['product']===101);
    WHMCS\Database\Capsule::$product=102;
    $hooks['AfterCronJob']([]);
    expect(CloudNAT\pool()->subscription(99)['product']===102);
    $hooks['AfterModuleSuspend']($params);
    expect(!str_contains($render($page),'<form'));
    $hooks['AfterModuleUnsuspend']($params);
    expect(str_contains($render($page),'tcp/10003'));
    expect(vmshell_nat_deactivate()['status']==='error');
    $hooks['AfterModuleTerminate']($params);
    $hooks['DailyCronJob']([]);
    expect($render($page)==='' && vmshell_nat_deactivate()['status']==='success');
    $_SESSION['adminid']=5;
    ob_start();vmshell_nat_output([]);$html=ob_get_clean();
    expect(str_contains($html,'name="cn_admin_token"'));
    $rev=CloudNAT\pool()->syncState('cn01')['revision'];
    $_POST=['cn_policy'=>'cn01','cn_version'=>$rev,'cn_admin_token'=>'bad','guestSSH'=>'2222','protocol'=>'both','maxMaps'=>'16','salesLimit'=>'15','quarantineHours'=>'48','receiptTTL'=>'300','custom'=>'1'];
    ob_start();vmshell_nat_output([]);ob_end_clean();
    expect(CloudNAT\pool()->policy('cn01')['guestSSH']===22);
    $_POST['cn_admin_token']=$_SESSION['cn_admin_token'];
    ob_start();vmshell_nat_output([]);$html=ob_get_clean();
    expect(CloudNAT\pool()->policy('cn01')['guestSSH']===2222 && str_contains($html,'admin/5'));
    expect(count($logs)===1);
    echo "PASS · WHMCS simulated hooks, service ownership, form token, lifecycle\n";
}
