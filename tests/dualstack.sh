#!/bin/bash
set -eu
cd "$(dirname "$0")"
if [ "${1:-}" != isolated ];then exec unshare --mount --net bash ./dualstack.sh isolated;fi
[ "$(readlink /proc/self/ns/mnt)" != "$(readlink /proc/1/ns/mnt)" ]
[ "$(readlink /proc/self/ns/net)" != "$(readlink /proc/1/ns/net)" ]
[ "$(ip -o link show|wc -l)" = 1 ]
mount --make-rprivate /
mount -t sysfs sysfs /sys
mount -t tmpfs tmpfs /var/lib
export TMPDIR=/var/lib
ip link set lo up
ip link add vmbr1 type bridge
ip link set vmbr1 up
pids=()
cleanup(){ for p in "${pids[@]}"; do kill "$p" 2>/dev/null || true; done; wait || true; }
trap cleanup EXIT
ns(){ nsenter -t "$1" -n -- "${@:2}"; }
peer(){
 unshare -n sleep 90 &
 pid=$!;pids+=("$pid")
 for i in {1..50};do [ "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ] && break; sleep .02; done
 [ "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ]
 ip link add "$1" type veth peer name client
 ip link set client netns "$pid"
 if [ "$1" != eth0 ];then
  ip link set "$1" master vmbr1
  echo 1 >"/sys/class/net/$1/brport/isolated"
 fi
 ip link set "$1" up
 ns "$pid" ip link set lo up
 ns "$pid" ip link set client up
}
peer eth0;wan=$pid
peer tap1;one=$pid
peer tap2;two=$pid
ip -6 addr add 2001:db8:1::1/64 dev vmbr1 nodad
ip -6 addr add 2001:db8:2::1/64 dev eth0 nodad
ns "$wan" ip -6 addr add 2001:db8:2::2/64 dev client nodad
ns "$wan" ip -6 route add default via 2001:db8:2::1
for pair in "1 $one 2" "2 $two 3";do
 read -r tap guest suffix <<<"$pair"
 mac=$(ns "$guest" ip link show client|awk '/link\/ether/{print $2}')
 if [ "${GUEST6_TEST:-0}" = 1 ];then
  cfg="$TMPDIR/guest$tap.json"
  echo '{"interface":"auto","mac":"'"$mac"'","gateway":"2001:db8:1::1","routerMAC":"'"$(cat /sys/class/net/vmbr1/address)"'","prefix":"2001:db8:1::/64","addresses":["2001:db8:1::'"$suffix"'"]}' >"$cfg"
  ns "$guest" python3 guest6.py "$cfg" --apply >&2
  ns "$guest" python3 guest6.py "$cfg" --apply >&2
  [ "$(ns "$guest" python3 guest6.py "$cfg")" = '[]' ]
 else
 ns "$guest" ip -6 addr add "2001:db8:1::$suffix/64" dev client nodad
 ns "$guest" ip -6 neigh replace 2001:db8:1::1 lladdr "$(cat /sys/class/net/vmbr1/address)" nud permanent dev client
 ns "$guest" ip -6 route add default via 2001:db8:1::1
 fi
 if [ "${STATIC6_TEST:-0}" != 1 ];then
  ip -6 neigh replace "2001:db8:1::$suffix" lladdr "$mac" nud permanent dev vmbr1
 fi
 echo "tap$tap $(cat /sys/class/net/tap$tap/ifindex) $mac 10.100.1.$suffix 2001:db8:1::$suffix"
done >"$TMPDIR/peers"
if [ "${STATIC6_TEST:-0}" = 1 ];then
 [ "$BRIDGE_BACKEND" = nft ]
 static_arg=--static6
 ip -6 neigh add 2001:db8:1::f lladdr 02:00:00:00:00:af nud permanent dev vmbr1
fi
if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then
 python3 bridge-nft.py ${static_arg:-} vmbr1 <"$TMPDIR/peers"
 python3 bridge-nft.py ${static_arg:-} vmbr1 <"$TMPDIR/peers"
else
 bash bridge-guard.sh vmbr1 <"$TMPDIR/peers"
fi
echo 1 >/proc/sys/net/ipv6/conf/all/forwarding
apply(){ ./cloudnat -config node.json -apply <"$1.json"; }
apply active
PY=$(command -v python3 || command -v python)
serve(){ nsenter -t "$1" -n -- "$PY" netprobe.py serve "${@:2}" & pids+=("$!"); }
serve "$wan" 2001:db8:2::2 8080 25
serve "$one" 2001:db8:1::2 22 10000 10999 11000
serve "$two" 2001:db8:1::3 11000
sleep .5
probe(){ ns "$1" "$PY" netprobe.py probe "${@:2}"; }
inbound(){ probe "$wan" 2001:db8:1::2 "$@"; }
inbound tcp 10000 2001:db8:1::2:10000/2001:db8:2::2
inbound udp 10999 2001:db8:1::2:10999/2001:db8:2::2
inbound tcp 11000 blocked
inbound tcp 22 blocked
probe "$one" 2001:db8:2::2 tcp 25 blocked
probe "$one" 2001:db8:2::2 tcp 8080 2001:db8:2::2:8080/2001:db8:1::2
if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then
 drops(){ nft list table bridge cloudnat_l2_766d627231 | awk '/iifname "tap1" counter packets/{print $5}'; }
else
drops(){ ebtables -L CN_TENANTS --Lc | awk '/-i tap1 .*DROP/{for(i=1;i<=NF;i++) if ($i=="pcnt") print $(i+2)}'; }
fi
before=$(drops)
ns "$one" ip -6 addr add 2001:db8:1::3/128 dev client nodad
ns "$one" ip -6 route replace default via 2001:db8:1::1 src 2001:db8:1::3
probe "$one" 2001:db8:2::2 tcp 8080 blocked
if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then nft list table bridge cloudnat_l2_766d627231; else ebtables -L CN_TENANTS --Lc;fi
[ "$(drops)" -gt "$before" ]
echo 'PASS IPv6 source rejection counted on tap1'
ns "$one" ip -6 route replace default via 2001:db8:1::1 src 2001:db8:1::2
ns "$one" ip -6 addr del 2001:db8:1::3/128 dev client
apply suspended
inbound tcp 10000 blocked
probe "$two" 2001:db8:2::2 tcp 8080 2001:db8:2::2:8080/2001:db8:1::3
apply restored
inbound tcp 10000 2001:db8:1::2:10000/2001:db8:2::2
apply risk6
inbound tcp 10000 blocked
inbound udp 10999 blocked
probe "$one" 2001:db8:2::2 tcp 8080 blocked
probe "$two" 2001:db8:2::2 tcp 8080 blocked
apply clear6
inbound tcp 10000 2001:db8:1::2:10000/2001:db8:2::2
probe "$two" 2001:db8:2::2 tcp 8080 2001:db8:2::2:8080/2001:db8:1::3

if [ "${STATIC6_TEST:-0}" = 1 ];then
 sed 's/ 2001:db8:1::2$//' "$TMPDIR/peers" | python3 bridge-nft.py --static6 vmbr1
 current=$(ip -6 neigh show dev vmbr1)
 if grep -q '2001:db8:1::2 ' <<<"$current";then exit 1;fi
 grep '2001:db8:1::3 .*PERMANENT' <<<"$current"
 grep '2001:db8:1::f .*PERMANENT' <<<"$current"
 ip -6 neigh add 2001:db8:1::2 lladdr 02:00:00:00:00:aa nud permanent dev vmbr1
 if python3 bridge-nft.py --static6 vmbr1 <"$TMPDIR/peers" 2>"$TMPDIR/conflict";then exit 1;fi
 grep 'unmanaged neighbor conflict' "$TMPDIR/conflict"
 ip -6 neigh show dev vmbr1 |grep '2001:db8:1::2 .*02:00:00:00:00:aa'
 echo 'PASS static neighbor withdrawal, protected foreign entry and conflict refusal'
fi
