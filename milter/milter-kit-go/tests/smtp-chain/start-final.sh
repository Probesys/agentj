#!/bin/sh
set -eu
peer=$(sh /peer-ip.sh amavis-relay)
set -- -e "s/@AMAVIS_IPV4@/$peer/g"
if [ "${TEST_BIND_INTERFACES:-}" = "1" ]; then
    ingress=$(sh /peer-ip.sh milter-auth)
    signing=$(sh /peer-ip.sh milter-signing)
    set -- "$@" -e "s/@INGRESS_IPV4@/$ingress/g" -e "s/@SIGNING_IPV4@/$signing/g"
fi
sed "$@" /etc/milter.yaml > /run/milter-kit-go/final.yaml
exec sh /resolver.sh serve -config /run/milter-kit-go/final.yaml
