#!/bin/bash
set -eu
[[ $(readlink /proc/self/ns/net) != "$(readlink /proc/1/ns/net)" ]]
d=$(mktemp -d)
export MAC1=$1 MAC2=$2
cat >"$d/virsh" <<'VIRSH'
#!/bin/sh
case "$4" in
 kvm1) tap=tap1;mac=$MAC1;;
 kvm2) tap=tap2;mac=$MAC2;;
 *) exit 1;;
esac
echo "<domain id='1'><name>$4</name><devices><interface type='bridge'><mac address='$mac'/><source bridge='vmbr1'/><target dev='$tap'/></interface></devices></domain>"
VIRSH
chmod 700 "$d/virsh"
echo '{"generated":'$(date +%s)',"services":{"1":{"node":"cn01","ip":"10.100.1.2","vmid":"kvm1"},"2":{"node":"cn01","ip":"10.100.1.3","vmid":"kvm2"}}}' >"$d/input.json"
PATH="$d:$PATH" python3 -I bin/guest_inventory.py "$d/input.json" --config node.json --output "$d/guests.json" --bridge-guard --bridge-backend nft
python3 -c 'import json,sys; assert len(json.load(open(sys.argv[1]))["guests"])==2' "$d/guests.json"
if [ -x ./bridge.test ] && [ "${VERIFY_BRIDGE:-0}" = 1 ];then
 mkdir -p "$d/root/etc/cloudnat"
 cp "$d/guests.json" "$d/root/etc/cloudnat/"
 ln -s /sys "$d/root/sys"
 CLOUDNAT_BRIDGE_ROOT="$d/root" CLOUDNAT_BRIDGE_TEST=1 ./bridge.test -test.run '^TestNativeBridge$' -test.v
 PATH="$d:$PATH" python3 -I bin/guest_inventory.py "$d/input.json" --config node.json --output "$d/guests.json" --bridge-guard --bridge-backend nft
fi
