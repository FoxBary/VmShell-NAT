#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
umask 077
dest=${1:?provide a new output directory}
mkdir "$dest"
dest=$(cd "$dest" && pwd)
export CLOUDNAT_HOME="$dest/state" CLOUDNAT_SECRETS="$dest/secret"
mkdir "$CLOUDNAT_HOME" "$CLOUDNAT_SECRETS"
cp examples/config.json "$CLOUDNAT_HOME/"
key=$(php bin/cloudnat.php init)
sed "s|REPLACE_WITH_INIT_OUTPUT|$key|" examples/node.json >"$dest/node.json"
if [ "${INLET_TEST:-0}" = 1 ];then
 php -r '$cfg=json_decode(file_get_contents($argv[1]),true);
 $node=json_decode(file_get_contents($argv[2]),true);
 $extra=["slots"=>4,"slotsPerIngress"=>1,"extraIngress"=>["203.0.113.11","203.0.113.12","203.0.113.13"]];
 $cfg["nodes"]["cn01"]=$extra+$cfg["nodes"]["cn01"];
 file_put_contents($argv[1],json_encode($cfg));
 file_put_contents($argv[2],json_encode($extra+$node));' "$CLOUDNAT_HOME/config.json" "$dest/node.json"
fi
if [ "${OUTLET_TEST:-0}" = 1 ];then
 php -r '$cfg=json_decode(file_get_contents($argv[1]),true);
 $node=json_decode(file_get_contents($argv[2]),true);
 $extra=["slotEgress"=>["203.0.113.20","203.0.113.21"],"allowFallback"=>true];
 $cfg["nodes"]["cn01"]+=$extra;
 file_put_contents($argv[1],json_encode($cfg));
 file_put_contents($argv[2],json_encode($node+$extra));' "$CLOUDNAT_HOME/config.json" "$dest/node.json"
fi
if [ "${RATE_TEST:-0}" = 1 ]; then
 php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool();$p->savePlan("cn01",101,1,["name"=>"Lab","ports"=>1000,"ipv6"=>0,"limit"=>50,"maps"=>20,"mbps"=>1],1);'
fi
if [ "${DUAL_TEST:-0}" = 1 ];then
 php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool(); $p->configureIPv6("cn01",1,1,"2001:db8:1::2 2001:db8:1::3 2001:db8:1::4 2001:db8:1::5",1);'
 php -r '$n=json_decode(file_get_contents($argv[1]),true); $n["routed6"]="2001:db8:1::/64";file_put_contents($argv[1],json_encode($n));' "$dest/node.json"
fi
if [ "${ISOLATION_TEST:-0}" = 1 ];then
 php -r '$n=json_decode(file_get_contents($argv[1]),true);$n["isolateGateway"]=true;$n["gatewayDNS"]=true;$n["maxNewTCP"]=8;file_put_contents($argv[1],json_encode($n));' "$dest/node.json"
fi
if [ "${PAID_TEST:-0}" = 1 ];then
 php tests/paid_lifecycle.php
 for stage in created paused refunded resumed terminated; do
   cp "$CLOUDNAT_HOME/$stage.json" "$dest/$stage.json"
   (cd agent && go run . -config "$dest/node.json" <"$dest/$stage.json") >"$dest/$stage.nft"
 done
 cp tests/netlab.sh tests/netprobe.py "$dest/"
 mkdir "$dest/bin" "$dest/deploy"
 exit 0
fi
CLOUDNAT_DEMO=1 php bin/cloudnat.php preview >/dev/null
if [ "${FENCE_TEST:-0}" = 1 ];then
 php -r '$d=json_decode(file_get_contents("examples/deployment.json"),true);$d["cn01"]["sessionFence"]=true;file_put_contents(getenv("CLOUDNAT_HOME")."/deployment.json",json_encode($d));$n=json_decode(file_get_contents($argv[1]),true);$n["sessionFence"]=true;file_put_contents($argv[1],json_encode($n));' "$dest/node.json"
 php bin/session-fence.php cn01 --apply
fi
for mode in active suspended restored limited denied released closed reopened; do
 case $mode in
 suspended) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; CloudNAT\pool()->change(1,1,"suspended");';;
 restored) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; CloudNAT\pool()->change(1,1,"active");';;
 limited) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool(); $p->map(1,1,"tcp",10022,22); $p->setSources(1,1,$p->syncState("cn01")["revision"],"203.0.113.51");';;
 denied) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool(); $p->setSources(1,1,$p->syncState("cn01")["revision"],"203.0.113.50"); $p->setGuard("cn01",$p->syncState("cn01")["revision"],"203.0.113.50",true,1);';;
 released) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool(); $p->setGuard("cn01",$p->syncState("cn01")["revision"],"",false,1);';;
 closed|reopened) php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; $p=CloudNAT\pool(); $s=$p->snapshot("cn01");$p->acknowledge("cn01",$s["revision"],$s["digest"],true,["agent_version"=>"0.9.10","closed_ports"=>true]);$op=$argv[1]==="closed"?"off":"-"; $p->batchMap(1,1,"tcp 10000 $op\nudp 10999 $op",$p->syncState("cn01")["revision"],true);' "$mode";;
 esac
 php bin/cloudnat.php export cn01 >"$dest/$mode.json"
 (cd agent && go run . -config "$dest/node.json" <"$dest/$mode.json") >"$dest/$mode.nft"
 if [ "${ISOLATION_TEST:-0}" != 1 ] && [ "${FENCE_TEST:-0}" != 1 ] && [ "${RATE_TEST:-0}" != 1 ] && [ "${DUAL_TEST:-0}" != 1 ]; then
 (cd agent && go run . -lab-iptables -config "$dest/node.json" <"$dest/$mode.json") >"$dest/$mode.ipt"
 fi
done
mkdir -p "$dest/bin" "$dest/deploy"
cp bin/guest_inventory.py "$dest/bin/"
cp deploy/bridge-nft.py "$dest/deploy/"
cp tests/fullrange.py deploy/guest6.py tests/guest-bridge.sh tests/ssh-tenants.sh deploy/bridge-nft.py tests/dualstack.sh deploy/bridge-guard.sh tests/netlab.sh tests/netprobe.py "$dest/"
if [ "${DUAL_TEST:-0}" = 1 ];then
 # Synthetic peer in the isolated documentation prefix, never resolved via DNS.
 php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php";
 $p=CloudNAT\pool();$db=new PDO("sqlite:".CloudNAT\home()."/leases.sqlite");
 $db->prepare("INSERT INTO cn_risk_dns VALUES(?,?,?,?,?)")->execute(["cn01",json_encode(["2001:db8:2::2"=>["lab.invalid"=>time()+300]]),time(),"[]",1]);
 $p->setGuard("cn01",$p->syncState("cn01")["revision"],"",true,1);'
 php bin/cloudnat.php export cn01 >"$dest/risk6.json"
 php -r 'require "modules/addons/vmshell_nat/src/bootstrap.php"; CloudNAT\pool()->refreshRisk("cn01",["enabled"=>false],fn()=>[]);'
 php bin/cloudnat.php export cn01 >"$dest/clear6.json"
fi
if [ "${OUTLET_TEST:-0}" = 1 ];then
 for action in failover restore;do
  rev=$(php bin/egress.php cn01 | php -r 'echo json_decode(stream_get_contents(STDIN),true)["revision"];')
  php bin/egress.php cn01 "$action" 203.0.113.21 "$rev" >/dev/null
  php bin/cloudnat.php export cn01 >"$dest/switch-$action.json"
  (cd agent && go run . -config "$dest/node.json" <"$dest/switch-$action.json") >"$dest/switch-$action.nft"
 done
fi
