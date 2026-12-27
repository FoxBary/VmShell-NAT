#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
export CLOUDNAT_HOME="$(mktemp -d)"
trap 'rm -rf "$CLOUDNAT_HOME"' EXIT
export CLOUDNAT_SECRETS="$CLOUDNAT_HOME/test-secrets"
mkdir -m 700 "$CLOUDNAT_SECRETS"
cp examples/config.json "$CLOUDNAT_HOME/"
for f in $(find modules bin control tests -name '*.php'); do php -l "$f" >/dev/null; done
php tests/pool.php
php tests/ingress.php
php tests/inlets.php
php tests/inventory.php
php tests/registry.php
php tests/reservations.php
php tests/billing.php
php tests/solus.php
python3 tests/solus_tls.py
php tests/ipv6.php
php tests/plans.php
php tests/resize.php
php tests/jobs.php
php tests/maintenance.php
php tests/security.php
php tests/risk.php
php tests/fence.php
php tests/metrics.php
php tests/traffic.php
php tests/trace.php
php tests/flows.php
php tests/echo.php
php tests/outlet_admin.php
php tests/quota.php
php tests/topups.php
php tests/notices.php
mkdir "$CLOUDNAT_HOME/profiles"
cp examples/config.json examples/deployment.json "$CLOUDNAT_HOME/profiles/"
CLOUDNAT_HOME="$CLOUDNAT_HOME/profiles" php tests/profiles.php
mkdir "$CLOUDNAT_HOME/mock"
cp examples/config.json "$CLOUDNAT_HOME/mock/"
CLOUDNAT_HOME="$CLOUDNAT_HOME/mock" php tests/hooks.php
mkdir "$CLOUDNAT_HOME/admin"
cp examples/config.json "$CLOUDNAT_HOME/admin/"
CLOUDNAT_HOME="$CLOUDNAT_HOME/admin" php tests/admin.php
php bin/cloudnat.php init >/dev/null
CLOUDNAT_HOME="$CLOUDNAT_HOME/profiles" php bin/bundle.php cn01 "$CLOUDNAT_HOME/profiles/generated"
grep -q 'OnUnitInactiveSec=80s' "$CLOUDNAT_HOME/profiles/generated/cloudnat-agent.timer"
cp examples/deployment.json "$CLOUDNAT_HOME/"
php bin/bundle.php cn01 "$CLOUDNAT_HOME/generated"
cp "$CLOUDNAT_HOME/generated/node.json" "$CLOUDNAT_HOME/node.json"
CLOUDNAT_DEMO=1 php bin/cloudnat.php preview >"$CLOUDNAT_HOME/preview.html"
php bin/cloudnat.php export cn01 >"$CLOUDNAT_HOME/signed.json"
mkdir "$CLOUDNAT_HOME/paid"
cp examples/config.json "$CLOUDNAT_HOME/paid/"
CLOUDNAT_HOME="$CLOUDNAT_HOME/paid" php tests/paid_lifecycle.php
cd agent
go build -o "$CLOUDNAT_HOME/paid/agent" .
for stage in created paused refunded resumed terminated;do
    "$CLOUDNAT_HOME/paid/agent" -config "$CLOUDNAT_HOME/node.json" <"$CLOUDNAT_HOME/paid/$stage.json" >"$CLOUDNAT_HOME/paid/$stage.nft"
    case "$stage" in
        created|resumed)
            grep -Fq 'tcp dport 3001 dnat to 10.100.1.8:22' "$CLOUDNAT_HOME/paid/$stage.nft"
            grep -Fq 'udp dport 10000-10999 dnat to 10.100.1.8' "$CLOUDNAT_HOME/paid/$stage.nft"
            ;;
        *) if grep -Fq '10.100.1.8' "$CLOUDNAT_HOME/paid/$stage.nft"; then exit 1;fi ;;
    esac
done
echo 'PASS · signed billing stages → verified agent → SSH and UDP forwarding'
go test ./...
go run . -config "$CLOUDNAT_HOME/node.json" <"$CLOUDNAT_HOME/signed.json" >"$CLOUDNAT_HOME/result.nft"
grep -q 'tcp dport 10080 dnat to 10.100.1.2:80' "$CLOUDNAT_HOME/result.nft"
if grep -q '10.100.1.4' "$CLOUDNAT_HOME/result.nft";then exit 1;fi
echo 'PASS · PHP → signed snapshot → Go → nft rules (dry run)'
cd ..
php -r '
require "modules/addons/vmshell_nat/src/bootstrap.php";
$p=CloudNAT\pool();
$p->savePlan("cn01",101,$p->syncState("cn01")["revision"],
    ["name"=>"Basic","ports"=>200,"maps"=>5,"ipv6"=>0,"limit"=>12],1);
$p->provision(7,101,5,5,"10.100.1.6");'
php bin/cloudnat.php export cn01 >"$CLOUDNAT_HOME/mixed.json"
(cd agent && go run . -config "$CLOUDNAT_HOME/node.json" <"$CLOUDNAT_HOME/mixed.json") >"$CLOUDNAT_HOME/mixed.nft"
grep -q 'tcp dport 14000-14199 dnat to 10.100.1.6' "$CLOUDNAT_HOME/mixed.nft"
grep -q 'udp dport 10000-10999 dnat to 10.100.1.2' "$CLOUDNAT_HOME/mixed.nft"
if grep -q '14000-14999' "$CLOUDNAT_HOME/mixed.nft";then exit 1;fi
echo 'PASS · signed mixed plans, legacy allocation preserved'
python3 tests/echo_peer.py
python3 tests/fail2ban.py
python3 tests/bridge_native.py
python3 tests/tenant6_seed.py
