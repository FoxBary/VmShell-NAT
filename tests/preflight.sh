#!/bin/bash
# Read-only preflight. Never load a kernel module or edit firewall rules.
set -eu
test "$(uname -s)" = Linux || { echo 'Linux required'; exit 2; }
errors=0
check(){ if "$@" >/dev/null 2>&1;then echo "OK $*";else echo "FAIL $*"; errors=$((errors+1));fi; }
for cmd in ip nsenter unshare; do check command -v "$cmd";done
check unshare -n true
check command -v nft
check test -d /sys/module/nf_tables
if command -v rpm >/dev/null && command -v modinfo >/dev/null; then
 path=$(modinfo -n nf_tables 2>/dev/null || true)
 if [ -f "$path" ];then
  expected=$(rpm -qf "$path" --qf '[%{FILENAMES} %{FILEDIGESTS}\n]' | awk -v path="$path" '$1==path {print $2}')
  case ${#expected} in
   64) hash=sha256sum;;
   128) hash=sha512sum;;
   *) hash='' ;;
  esac
  if [ -n "$hash" ] && [ "$("$hash" "$path"|cut -d' ' -f1)" = "$expected" ];then
   echo "OK RPM digest $path"
  else
   echo "FAIL RPM digest unknown or mismatch $path"; errors=$((errors+1))
  fi
 fi
fi
if [ -d /sys/module/nf_tables ] && command -v nft >/dev/null; then check unshare -n nft list ruleset;fi
echo "Failures: $errors"
exit "$errors"
