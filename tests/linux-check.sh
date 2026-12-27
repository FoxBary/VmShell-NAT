#!/bin/sh
# Run on an isolated Linux development machine. No changes to host networking.
set -eu
cd "$(dirname "$0")/.."
test "$(uname)" = Linux
test "$(id -u)" = 0
export CLOUDNAT_HOME="$(mktemp -d)"
trap 'rm -rf "$CLOUDNAT_HOME"' EXIT
export CLOUDNAT_SECRETS="$CLOUDNAT_HOME/test-secrets"
mkdir -m 700 "$CLOUDNAT_SECRETS"
cp examples/config.json "$CLOUDNAT_HOME/"
key=$(php bin/cloudnat.php init)
sed "s|REPLACE_WITH_INIT_OUTPUT|$key|" examples/node.json >"$CLOUDNAT_HOME/node.json"
CLOUDNAT_DEMO=1 php bin/cloudnat.php preview >/dev/null
(cd agent && go build -o "$CLOUDNAT_HOME/agent" .)
php bin/cloudnat.php export cn01 >"$CLOUDNAT_HOME/snapshot"
unshare --mount --net sh -eu -c '
 cd "$CLOUDNAT_HOME"
 mount --make-rprivate /
 mount -t tmpfs tmpfs /var/lib
 ./agent -apply <snapshot
 ./agent -apply <snapshot
 nft list table ip cloudnat
'
