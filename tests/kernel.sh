#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
case "${1:-}" in
 --render) ;;
 --linux|--ssh)
  [ "$(uname -s)" = Linux ] && [ "$(id -u)" = 0 ] && [ -x /usr/sbin/nft ] || exit 2
  (cd agent && CLOUDNAT_KERNEL_TEST=1 go test -count=1 -run '^TestKernelDrift$' .)
  ;;
 *) echo 'Usage: bash tests/kernel.sh --render | --linux | --ssh' >&2;exit 2;;
esac
umask 077
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
unset SSH_TEST NFT FLOW_TEST RECOVERY_TEST FENCE_TEST ISOLATION_TEST RATE_TEST DUAL_TEST OUTLET_TEST BRIDGE_TEST
(cd agent && go build -o "$tmp/cloudnat" .)
OUTLET_TEST=1 sh tests/lab-fixtures.sh "$tmp/v4"
if [ "$1" = --ssh ];then
 cp "$tmp/cloudnat" "$tmp/v4/"
 BACKEND=agent SSH_TEST=1 bash "$tmp/v4/netlab.sh"
 exit 0
fi
grep -Fq 'tcp dport 10000 counter drop'  "$tmp/v4/closed.nft"
if grep -Fq 'chain closed_ports' "$tmp/v4/reopened.nft";then exit 1;fi
for stage in reopened switch-failover switch-restore;do
 expected=203.0.113.21
 if [ "$stage" = switch-failover ];then expected=203.0.113.20;fi
 grep -Fq "saddr 10.100.1.3 snat to $expected" "$tmp/v4/$stage.nft"
 grep -Fq "saddr 10.100.1.2 snat to 203.0.113.20" "$tmp/v4/$stage.nft"
done
echo 'PASS · signed outlet failover and restore rendering'
if [ "$1" = --linux ];then
 cp "$tmp/cloudnat" "$tmp/v4/"
 if [ "${BRIDGE_BACKEND:-legacy}" = nft ];then
  (cd agent && go test -c -o "$tmp/v4/bridge.test" .)
  VERIFY_BRIDGE=1 BACKEND=agent BRIDGE_TEST=1 OUTLET_TEST=1 bash "$tmp/v4/netlab.sh"
 else
  BACKEND=agent OUTLET_TEST=1 bash "$tmp/v4/netlab.sh"
 fi
fi
DUAL_TEST=1 sh tests/lab-fixtures.sh "$tmp/v6"
for stage in risk6 clear6;do
 "$tmp/cloudnat" -config "$tmp/v6/node.json" <"$tmp/v6/$stage.json" >"$tmp/v6/$stage.nft"
done
for key in saddr daddr;do
 grep -Fq "ip6 $key 2001:db8:2::2 counter drop" "$tmp/v6/risk6.nft"
 if grep -Fq "ip6 $key 2001:db8:2::2 counter drop" "$tmp/v6/clear6.nft";then exit 1;fi
done
echo 'PASS · signed IPv6 risk and recovery rendering'
if [ "$1" = --linux ];then
 cp "$tmp/cloudnat" "$tmp/v6/"
 bash "$tmp/v6/dualstack.sh"
fi
