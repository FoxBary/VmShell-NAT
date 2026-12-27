<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';

function sshGreeting(string $ip,int $port):bool
{
    $socket=@stream_socket_client("tcp://$ip:$port",$errno,$error,3);
    if (!$socket) return false;
    try {
        $until=hrtime(true)+3000000000;
        for ($i=0;$i<8;$i++) {
            $left=(int)(($until-hrtime(true))/1000);
            if ($left<=0) break;
            stream_set_timeout($socket,intdiv($left,1000000),$left%1000000);
            $line=@fgets($socket,256);
            if (!$line || !str_ends_with($line,"\n")) break;
            if (str_starts_with($line,'SSH-'))
                return preg_match('/^SSH-(?:2\.0|1\.99)-[!-~]+(?: [ -~]*)?\r?\n$/D',$line)===1;
        }
        return false;
    } finally {fclose($socket);}
}
if (realpath($_SERVER['SCRIPT_FILENAME'])!==__FILE__) return;
if ($argc!==6 || !ctype_digit($argv[1]) || !ctype_digit($argv[2])) {
    fwrite(STDERR,"Usage: php bin/check-ingress.php SERVICE OWNER NODE INGRESS PROBE_PUBLIC_IPV4\n");
    exit(2);
}
$result=CloudNAT\pool()->checkIngress((int)$argv[1],(int)$argv[2],$argv[3],$argv[4],$argv[5],'sshGreeting');
echo json_encode($result,JSON_THROW_ON_ERROR),"\n";
