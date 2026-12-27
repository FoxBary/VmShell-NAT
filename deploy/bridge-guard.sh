#!/bin/bash
# Dedicated static customer bridge. Read: TAP IFINDEX MAC IPV4
set -euo pipefail
export LC_ALL=C
bridge=${1:?dedicated customer bridge required}
[[ $bridge =~ ^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$ && -d /sys/class/net/$bridge/bridge ]]
[ "$(id -u)" = 0 ]
umask 077
exec 9>/run/cloudnat-ebtables.lock
flock -x 9
tmp=$(mktemp -d)
trap 'unlink "$tmp/filter" 2>/dev/null || :; rmdir "$tmp"' EXIT
eb(){ ebtables --atomic-file "$tmp/filter" "$@"; }
eb --atomic-save
before=$(eb -L --Lx)
chain=CN_TENANTS
if eb -L "$chain" >/dev/null 2>&1; then
  grep -F -- "-A INPUT --logical-in $bridge -j $chain" <<<"$before" >/dev/null
  grep -F -- "-A FORWARD --logical-in $bridge -j $chain" <<<"$before" >/dev/null
  eb -F "$chain"
else
  eb -N "$chain"
  eb -I INPUT 1 --logical-in "$bridge" -j "$chain"
  eb -I FORWARD 1 --logical-in "$bridge" -j "$chain"
fi
declare -A seen
while read -r tap idx mac ip ipv6 extra;do
  [[ -z $extra && $tap =~ ^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$ && $idx =~ ^[1-9][0-9]*$ ]]
  [[ $mac =~ ^[0-9a-f][02468ace](:[0-9a-f]{2}){5}$ && $mac != 00:00:00:00:00:00 ]]
  [[ $ip =~ ^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)[0-9.]+$ ]]
  [[ $(cat "/sys/class/net/$tap/ifindex") = "$idx" && -e /sys/class/net/$bridge/brif/$tap ]]
  for key in "$tap" "$mac" "$ip";do
    [[ ! ${seen[$key]+set} ]]
    seen[$key]=1
  done
  eb -A "$chain" -i "$tap" -s "$mac" -p IPv4 --ip-src "$ip" -j RETURN
  eb -A "$chain" -i "$tap" -s "$mac" -p ARP --arp-mac-src "$mac" --arp-ip-src "$ip" -j RETURN
  if [ -n "$ipv6" ];then
    IFS=, read -ra list <<<"$ipv6"
    for address in "${list[@]}";do
      [[ $address =~ ^[23][a-f0-9:]+$ && ! ${seen[$address]+set} ]]
      seen[$address]=1
      eb -A "$chain" -i "$tap" -s "$mac" -p IPv6 --ip6-src "$address" -j RETURN
    done
    eb -A "$chain" -i "$tap" -p IPv6 -j DROP
  fi
done
[ "${#seen[@]}" -gt 0 ]
eb -A "$chain" -j DROP
# Require isolated bridge ports before allowing traffic.
for port in /sys/class/net/"$bridge"/brif/*;do
  [ "$(cat "$port/isolated")" = 1 ]
done
[[ $(ebtables -L --Lx) = "$before" ]] || exit 3
eb --atomic-commit
