#!/bin/sh
set -e

IPV4_NETWORK=$(ip route | grep  kernel | awk '{ print $1}')
sed -i "s~\$IPV4_NETWORK~$IPV4_NETWORK~g" /etc/postfix-*/main.cf
sed -i "s~\$IPV4_NETWORK~$IPV4_NETWORK~g" /etc/postfix-*/master.cf

# Set mailname
sed -i "s/\$DOMAIN/$DOMAIN/g" /etc/postfix-*/main.cf
sed -i "s/\$EHLO_DOMAIN/${EHLO_DOMAIN:-$DOMAIN}/g" /etc/postfix-*/main.cf
echo "$DOMAIN" > /etc/mailname

if [ "$MAIL_CONFIG" = /etc/postfix-in ]; then
    authserv_domain=${AUTHSERV_DOMAIN:-${DOMAIN:-}}
    dns_label='[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?'
    if [ "${#authserv_domain}" -gt 243 ] || ! printf '%s\0' "$authserv_domain" | LC_ALL=C grep -zExq "$dns_label(\.$dns_label)*"; then
        echo "AUTHSERV_DOMAIN (or DOMAIN) must be a DNS hostname of at most 243 ASCII characters" >&2
        exit 1
    fi
    # In a quoted authserv-id any character can have a quoted-pair backslash.
    quoted_domain=$(printf '%s' "$authserv_domain" | sed 's/./(?P>escape)&/g; s/\./[.]/g')
    sed -e "s/@AUTHSERV_DOMAIN@/$authserv_domain/g" \
        -e "s/@QUOTED_AUTHSERV_DOMAIN@/$quoted_domain/g" \
        /etc/postfix-in/authentication_results > /etc/postfix-in/authentication_results.pcre
fi

postmap "lmdb:/etc/postfix-common/slow_dest_domains_transport"
sed -i "s/\$DB_NAME/$DB_NAME/g" /etc/postfix-*/mysql-*.cf
sed -i "s/\$DB_HOST/$DB_HOST/g" /etc/postfix-*/mysql-*.cf
sed -i "s/\$DB_USER/$DB_USER/g" /etc/postfix-*/mysql-*.cf
sed -i "s/\$DB_PASSWORD/$DB_PASSWORD/g" /etc/postfix-*/mysql-*.cf

if [ "$SMTPD_ENABLE_TLS" = "true" ] && [ -e "/etc/postfix-in/ssl/fullchain.pem" ]; then
    chown root: "/etc/postfix-in/ssl/fullchain.pem"
    chmod 640 "/etc/postfix-in/ssl/fullchain.pem"
    sed -i "s/#smtpd_tls_security_level =/smtpd_tls_security_level = /g" /etc/postfix-in/main.cf
    sed -i "s/#smtpd_tls_chain_files =/smtpd_tls_chain_files = /g" /etc/postfix-in/main.cf
fi

# We configure one less Amavis process than the total to reserve a process for the "app" release system.
AMAVIS_PROCESSES=${AMAVIS_PROCESSES:-3}
AMAVIS_PROCESSES=$((AMAVIS_PROCESSES - 1))
sed -i "s/\$AMAVIS_PROCESSES/${AMAVIS_PROCESSES}/g" /etc/postfix-*/master.cf

/usr/sbin/postfix start-fg
