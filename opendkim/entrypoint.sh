#!/bin/sh
set -e

authserv_domain=${AUTHSERV_DOMAIN:-${DOMAIN:-}}
dns_label='[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?'
if [ "${#authserv_domain}" -gt 243 ] || ! printf '%s\0' "$authserv_domain" | LC_ALL=C grep -zExq "$dns_label(\.$dns_label)*"; then
    echo "AUTHSERV_DOMAIN (or DOMAIN) must be a DNS hostname of at most 243 ASCII characters" >&2
    exit 1
fi
sed -i "s/\$AUTHSERV_DOMAIN/$authserv_domain/g" /etc/opendkim.conf

sed -i "s/\$DB_HOST/$DB_HOST/g" /etc/opendkim.conf
sed -i "s/\$DB_NAME/$DB_NAME/g" /etc/opendkim.conf
sed -i "s/\$DB_USER/$DB_USER/g" /etc/opendkim.conf
sed -i "s/\$DB_OPENDKIM_PASSWORD/$DB_OPENDKIM_PASSWORD/g" /etc/opendkim.conf

IPV4_NETWORK=$(ip route | grep  kernel | awk '{ print $1}')
sed -i "s~\$IPV4_NETWORK~$IPV4_NETWORK~g" /etc/trusted.opendkim.conf
sed -i "s/\$DOMAIN/$DOMAIN/g" /etc/trusted.opendkim.conf

exec "$@"
