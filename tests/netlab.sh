#!/bin/bash
set -eu
cd "$(dirname "$0")"
if [ "${1:-}" != isolated ];then exec unshare --mount --net bash ./netlab.sh isolated;fi
[ "$(readlink /proc/self/ns/mnt)" != "$(readlink /proc/1/ns/mnt)" ] || exit 2
mount --make-rprivate /
mount -t sysfs sysfs /sys
[ "$(readlink /proc/self/ns/net)" != "$(readlink /proc/1/ns/net)" ] || exit 2
[ "$(ip -o link show|wc -l)" = 1 ] || exit 3
PY=$(command -v python3 || command -v python)
NFT=${NFT:-/usr/sbin/nft}
pids=()
cleanup(){ for p in "${pids[@]}"; do kill "$p" 2>/dev/null || true; done; wait || true; }
trap cleanup EXIT
trap 'exit 1' INT TERM
ns(){ nsenter -t "$1" -n -- "${@:2}"; }
start_hold(){
 local pipes
 pipes=$(mktemp -d)
 mkfifo "$pipes/in" "$pipes/out"
 exec 8<>"$pipes/in" 9<>"$pipes/out"
 unlink "$pipes/in"
 unlink "$pipes/out"
 rmdir "$pipes"
 nsenter -t "$1" -n -- "$PY" netprobe.py "$2" "$3" <&8 >&9 &
 session_pid=$!
 pids+=("$session_pid")
}
ip link set lo up
ip link add vmbr1 type bridge
ip addr add 10.100.1.1/24 dev vmbr1
ip link set vmbr1 up
makepeer(){
 local name=$1 addr=$2 gateway=$3
 unshare -n sleep 100 &
 pid=$!;pids+=("$pid")
 for i in {1..50}; do [ "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ] && break; sleep .02; done
 [ "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ]
 ip link add "$name" type veth peer name client
 ip link set client netns "$pid"
 if [ "$name" != eth0 ];then ip link set "$name" master vmbr1; echo 1 >"/sys/class/net/$name/brport/isolated";fi
 ip link set "$name" up
 ns "$pid" ip link set lo up
 ns "$pid" ip addr add "$addr/24" dev client
 ns "$pid" ip link set client up
 ns "$pid" ip route add default via "$gateway"
}
makepeer eth0 203.0.113.50 203.0.113.10;public=$pid
ip addr add 203.0.113.10/24 dev eth0
ip addr add 203.0.113.20/24 dev eth0
if [ "${PAID_TEST:-0}" = 1 ];then
 makepeer tap1 10.100.1.8 10.100.1.1;one=$pid
else
 makepeer tap1 10.100.1.2 10.100.1.1;one=$pid
fi
makepeer tap2 10.100.1.3 10.100.1.1;two=$pid
echo 1 > /proc/sys/net/ipv4/ip_forward
if [ "${BACKEND:-nft}" = agent ];then
 mount -t tmpfs tmpfs /var/lib
 export TMPDIR=/var/lib
fi
apply(){
 case "${BACKEND:-nft}" in
  agent) ./cloudnat -config node.json -apply <"$1.json" ;;
  nft) "$NFT" -c -f "$1.nft"; "$NFT" -f "$1.nft" ;;
  iptables) iptables-restore --test <"$1.ipt"; iptables-restore <"$1.ipt" ;;
  *) exit 2 ;;
 esac
}
if [ "${PAID_TEST:-0}" = 1 ];then
 [ "$BACKEND" = agent ]
 nsenter -t "$one" -n -- "$PY" netprobe.py serve 10.100.1.8 22 10999 &
 pids+=("$!")
 sleep .5
 for stage in created paused refunded resumed terminated;do
  apply "$stage"
  ssh=blocked
  udp=blocked
  if [ "$stage" = created ] || [ "$stage" = resumed ]; then
   ssh=10.100.1.8:22/203.0.113.50
   udp=10.100.1.8:10999/203.0.113.50
  fi
  echo "Testing $stage"
  ns "$public" "$PY" netprobe.py probe 203.0.113.10 tcp 3001 "$ssh"
  ns "$public" "$PY" netprobe.py probe 203.0.113.10 udp 10999 "$udp"
 done
 exit 0
fi
apply active
apply active
if [ "${FULL_RANGE_TEST:-0}" = 1 ];then
 set -o pipefail
 ns "$one" "$PY" fullrange.py tenant 0 | ns "$public" "$PY" fullrange.py public 0
 ns "$two" "$PY" fullrange.py tenant 1 | ns "$public" "$PY" fullrange.py public 1
fi
if [ "${SSH_TEST:-0}" = 1 ];then source ./ssh-tenants.sh; exit 0;fi
serve(){
 nsenter -t "$1" -n -- "$PY" netprobe.py serve "${@:2}" &
 pids+=("$!")
}
serve "$one" 10.100.1.2 22 80 10000 10999
serve "$two" 10.100.1.3 22 10000 10999 11000 11999
serve "$public" 203.0.113.50 8080 25
sleep .5
probe(){ ns "$1" "$PY" netprobe.py probe "${@:2}"; }
inbound(){ probe "$public" 203.0.113.10 "$@"; }
if [ "${INLET_TEST:-0}" = 1 ];then
 ip addr add 203.0.113.11/24 dev eth0
 for i in 0 1;do
   dest="203.0.113.1$i"
   tenant="10.100.1.$((i+2))"
   probe "$public" "$dest" tcp 3001 "$tenant:22/203.0.113.50"
   for proto in tcp udp;do
     for port in 10000 10999;do
       probe "$public" "$dest" "$proto" "$port" "$tenant:$port/203.0.113.50"
     done
   done
   probe "$public" "$dest" tcp 3002 blocked
 done
 apply suspended
 inbound tcp 3001 blocked
 probe "$public" 203.0.113.11 tcp 3001 10.100.1.3:22/203.0.113.50
 apply restored
 inbound tcp 3001 10.100.1.2:22/203.0.113.50
 apply closed
 inbound tcp 10000 blocked
 probe "$public" 203.0.113.11 tcp 10000 10.100.1.3:10000/203.0.113.50
 exit 0
fi
if [ "${ISOLATION_TEST:-0}" = 1 ];then
 for host in 10.100.1.1 203.0.113.10;do
  "$PY" netprobe.py serve "$host" 53 19922 &
  pids+=("$!")
 done
 sleep .35
 inbound tcp 19922 203.0.113.10:19922/203.0.113.50
 probe "$one" 10.100.1.1 tcp 19922 blocked
 probe "$one" 203.0.113.10 tcp 19922 blocked
 probe "$one" 203.0.113.10 udp 53 blocked
 for proto in tcp udp;do probe "$one" 10.100.1.1 "$proto" 53 10.100.1.1:53/10.100.1.2;done
 "$NFT" list chain ip6 cloudnat local | grep 'vmbr1.*drop'
 ns "$one" "$PY" -c 'import socket
sockets=[]
for i in range(30):
 s=socket.socket()
 sockets.append(s)
 s.setblocking(False)
 s.connect_ex(("203.0.113.50",9000+i))'
 "$NFT" list chain ip cloudnat guests |grep '10.100.1.2 .*limit rate over 8/second'|grep -E 'counter packets [1-9][0-9]* '
 probe "$two" 203.0.113.50 tcp 8080 203.0.113.50:8080/203.0.113.20
 echo 'PASS tenant TCP opening limit isolated'
 sleep 1
fi
inbound tcp 3001 10.100.1.2:22/203.0.113.50
inbound tcp 3002 10.100.1.3:22/203.0.113.50
inbound tcp 10080 10.100.1.2:80/203.0.113.50
for proto in tcp udp;do
 for port in 10000 10999;do inbound "$proto" "$port" "10.100.1.2:$port/203.0.113.50";done
 for port in 11000 11999;do inbound "$proto" "$port" "10.100.1.3:$port/203.0.113.50";done
 probe "$one" 203.0.113.50 "$proto" 8080 203.0.113.50:8080/203.0.113.20
done
if [ "${FLOW_TEST:-0}" = 1 ];then
 CLOUDNAT_FLOW_LAB=1 ./labtest -test.run '^TestLabFlow$'
fi
probe "$one" 10.100.1.3 tcp 22 blocked
probe "$public" 203.0.113.20 tcp 3001 blocked
if [ "${FENCE_TEST:-0}" = 1 ];then
 start_hold "$public" hold 203.0.113.10
 hold_pid=$session_pid
 phase(){
   echo "$1" >&8
   read -r -t 6 line <&9
   [ "$line" = "PASS TCP session $1" ]
   echo "$line"
 }
 phase active
fi
if [ "${RECOVERY_TEST:-0}" = 1 ];then
 [ "${BACKEND:-}" = agent ]
 [ "$(readlink /proc/self/ns/net)" != "$(readlink /proc/1/ns/net)" ]
 "$NFT" delete table ip cloudnat
 inbound tcp 3001 blocked
 ./cloudnat -config node.json -restore -apply
 inbound tcp 3001 10.100.1.2:22/203.0.113.50
 echo 'PASS offline recovery after table loss'
fi
apply suspended
if [ "${ISOLATION_TEST:-0}" = 1 ];then
 probe "$one" 10.100.1.1 udp 53 blocked
 probe "$two" 10.100.1.1 udp 53 10.100.1.1:53/10.100.1.3
fi
if [ "${RECOVERY_TEST:-0}" = 1 ];then
 "$NFT" delete table ip cloudnat
 ./cloudnat -config node.json -restore -apply
 echo 'PASS restored suspended snapshot'
fi
if [ "${FENCE_TEST:-0}" = 1 ];then phase suspended;fi
inbound tcp 3001 blocked
inbound tcp 3002 10.100.1.3:22/203.0.113.50
probe "$one" 203.0.113.50 tcp 8080 blocked
apply restored
if [ "${FENCE_TEST:-0}" = 1 ];then phase restored; wait "$hold_pid";fi
if [ "${BACKEND:-nft}" = agent ];then
 if ./cloudnat -config node.json -apply < suspended.json 2>replay.log;then exit 1;fi
 grep -q 'stale or conflicting revision' replay.log
 echo 'PASS older signed state rejected'
fi
inbound tcp 3001 10.100.1.2:22/203.0.113.50
apply limited
inbound tcp 3001 blocked
inbound tcp 10022 blocked
inbound tcp 3002 10.100.1.3:22/203.0.113.50
inbound tcp 10080 10.100.1.2:80/203.0.113.50
probe "$one" 203.0.113.50 tcp 25 blocked
apply denied
inbound tcp 3001 blocked
inbound udp 11000 blocked
probe "$two" 203.0.113.50 tcp 8080 blocked
probe "$one" 203.0.113.50 udp 8080 blocked
apply released
inbound tcp 3001 10.100.1.2:22/203.0.113.50
inbound tcp 10022 10.100.1.2:22/203.0.113.50
probe "$one" 203.0.113.50 tcp 25 203.0.113.50:25/203.0.113.20
if [ "${BRIDGE_TEST:-0}" = 1 ];then
 mac1=$(ns "$one" cat /sys/class/net/client/address 2>/dev/null || ns "$one" ip link show client | awk '/link\/ether/{print $2}')
 mac2=$(ns "$two" ip link show client | awk '/link\/ether/{print $2}')
 guard(){
   if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then bash guest-bridge.sh "$mac1" "$mac2";return;fi
   printf '%s\n' "tap1 $(cat /sys/class/net/tap1/ifindex) $mac1 10.100.1.2" "tap2 $(cat /sys/class/net/tap2/ifindex) $mac2 10.100.1.3" | bash bridge-guard.sh vmbr1
 }
 guard
 if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then nft list table bridge cloudnat_l2_766d627231;else ebtables -L --Lx;fi
 guard
 ns "$one" ip neigh flush dev client
 probe "$one" 203.0.113.50 tcp 8080 203.0.113.50:8080/203.0.113.20
 ns "$one" ip link set client address 02:00:00:00:00:99
 probe "$one" 203.0.113.50 tcp 8080 blocked
 ns "$one" ip link set client address "$mac1"
 ns "$one" ip addr add 10.100.1.3/32 dev client
 ns "$one" ip route replace default via 10.100.1.1 src 10.100.1.3
 probe "$one" 203.0.113.50 tcp 8080 blocked
 ns "$one" ip route replace default via 10.100.1.1 src 10.100.1.2
 ns "$one" ip addr del 10.100.1.3/32 dev client
 probe "$one" 203.0.113.50 tcp 8080 203.0.113.50:8080/203.0.113.20
fi
if [ "${RATE_TEST:-0}" = 1 ];then
 burst(){
   ns "$1" "$PY" -c 'import socket,sys,time
s=socket.socket(socket.AF_INET,socket.SOCK_DGRAM)
for i in range(350):
 s.sendto(b"X"*1100,(sys.argv[1],int(sys.argv[2])))
 time.sleep(.001)' "$2" "$3"
 }
 burst "$one" 203.0.113.50 8080
 burst "$public" 203.0.113.10 10000
 "$NFT" list chain ip cloudnat guests |grep '10.100.1.2 .*limit rate' |tee rate.log
 [ "$(grep -Ec 'counter packets [1-9][0-9]* ' rate.log)" = 2 ]
 echo 'PASS both directions dropped excess packets'
 sleep 1
 probe "$one" 203.0.113.50 tcp 8080 203.0.113.50:8080/203.0.113.20
fi
apply closed
inbound tcp 10000 blocked
inbound udp 10999 blocked
inbound udp 10000 10.100.1.2:10000/203.0.113.50
inbound tcp 10999 10.100.1.2:10999/203.0.113.50
inbound tcp 3001 10.100.1.2:22/203.0.113.50
inbound tcp 11000 10.100.1.3:11000/203.0.113.50
apply reopened
inbound tcp 10000 10.100.1.2:10000/203.0.113.50
inbound udp 10999 10.100.1.2:10999/203.0.113.50
if [ "${OUTLET_TEST:-0}" = 1 ];then
 ip addr add 203.0.113.21/24 dev eth0
 probe "$public" 203.0.113.21 tcp 3002 blocked
 start_hold "$two" outlet-hold 203.0.113.50
 outlet_pid=$session_pid
 read -r -t 6 ready <&9
 [ "$ready" = ready ]
 for stage in reopened switch-failover switch-restore;do
  apply "$stage"
  echo "$stage" >&8
  read -r -t 6 msg <&9
  [ "$msg" = "PASS outlet session $stage" ]
  echo "$msg"
  expected=203.0.113.21
  if [ "$stage" = switch-failover ];then expected=203.0.113.20;fi
  for proto in tcp udp;do
   probe "$one" 203.0.113.50 "$proto" 8080 203.0.113.50:8080/203.0.113.20
   probe "$two" 203.0.113.50 "$proto" 8080 "203.0.113.50:8080/$expected"
  done
  inbound tcp 3002 10.100.1.3:22/203.0.113.50
 done
 wait "$outlet_pid"
fi
