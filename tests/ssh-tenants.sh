# Sourced by netlab.sh only inside its disposable Linux network/mount lab.
set -eu
[[ $BACKEND = agent && $TMPDIR = /var/lib && $(id -u) = 0 ]]
[[ $(readlink /proc/self/ns/net) != "$(readlink /proc/1/ns/net)" ]]
umask 077
dir=$(mktemp -d)
for i in 1 2;do
 user=cnlab$i
 [ "$(id -u "$user")" -gt 0 ]
 [ -s "/run/cloudnat-test/$user" ]
 [[ $(stat -c %u:%a "/run/cloudnat-test/$user") = 0:600 ]]
 peer=$one
 if [ "$i" = 2 ]; then peer=$two; fi
 ssh-keygen -q -t ed25519 -N '' -f "$dir/key$i"
 echo "[203.0.113.10]:300$i $(cat "$dir/key$i.pub")" >> "$dir/known"
 cat > "$dir/conf$i" <<CONF
ListenAddress 10.100.1.$((i+1))
Port 22
HostKey $dir/key$i
PidFile $dir/pid$i
AllowUsers $user
PermitRootLogin no
PasswordAuthentication yes
PubkeyAuthentication no
KbdInteractiveAuthentication no
AuthenticationMethods password
DisableForwarding yes
PermitTTY no
ForceCommand /bin/echo tenant-$i
CONF
 nsenter -t "$peer" -n -- /usr/sbin/sshd -D -e -f "$dir/conf$i" &
 pids+=("$!")
done
sleep 0.5
cat >"$dir/ask" <<'ASK'
#!/bin/sh
exec cat "/run/cloudnat-test/$LAB_USER"
ASK
chmod 700 "$dir/ask"
login(){
 local port=300$1 output
 output=$(ns "$public" env LAB_USER="cnlab$1" SSH_ASKPASS="$dir/ask" SSH_ASKPASS_REQUIRE=force DISPLAY=:0 \
   ssh -F /dev/null -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$dir/known" \
   -o GlobalKnownHostsFile=/dev/null -o ConnectTimeout=3 -o NumberOfPasswordPrompts=1 \
   -o PreferredAuthentications=password -o PubkeyAuthentication=no -T -p "$port" "cnlab$1@203.0.113.10" true </dev/null)
 [[ "$output" = "tenant-$1" ]]
 echo "PASS SSH password login tenant $1 via $port"
}
login 1
login 2
apply suspended
ns "$public" "$PY" netprobe.py probe 203.0.113.10 tcp 3001 blocked
login 2
apply restored
login 1
login 2
apply limited
for port in 3001 10022;do
 ns "$public" "$PY" netprobe.py probe 203.0.113.10 tcp "$port" blocked
done
login 2
apply denied
ns "$public" "$PY" netprobe.py probe 203.0.113.10 tcp 3002 blocked
apply released
login 1
login 2
