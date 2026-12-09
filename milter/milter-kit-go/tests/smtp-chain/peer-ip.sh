#!/bin/sh
set -eu
for attempt in $(seq 1 30); do
    ip=$(getent ahostsv4 "$1" | awk 'NR==1 {print $1}')
    if [ -n "$ip" ]; then
        printf '%s\n' "$ip"
        exit 0
    fi
    sleep 1
done
echo 'Required trusted peer could not be resolved' >&2
exit 1
