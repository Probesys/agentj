#!/bin/sh
set -eu
# Resolve using Docker DNS before replacing this isolated container's resolver.
ip=$(getent ahostsv4 dns | awk 'NR==1 {print $1}')
test -n "$ip"
printf 'nameserver %s\n' "$ip" > /etc/resolv.conf
exec milter-kit-go "$@"
