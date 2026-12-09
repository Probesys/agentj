#!/bin/sh
set -eu
postconf -e 'compatibility_level = 3.6'
postconf -e 'myhostname = postfix.example.test'
postconf -e 'mydestination = localhost'
postconf -e 'inet_interfaces = all'
postconf -e 'inet_protocols = ipv4'
postconf -e 'mynetworks = 0.0.0.0/0'
if [ -n "${TEST_REINJECTION_PEER:-}" ]; then
    peer=$(sh /peer-ip.sh "$TEST_REINJECTION_PEER")
    postconf -e "mynetworks = $peer/32"
    postconf -e 'smtpd_client_restrictions = permit_mynetworks,reject'
    postconf -e 'smtpd_delay_reject = no'
    postconf -e 'smtpd_authorized_xforward_hosts ='
    postconf -e 'smtpd_authorized_xclient_hosts ='
    postconf -e 'authorized_submit_users ='
fi
postconf -e 'smtpd_relay_restrictions = permit_mynetworks,reject'
postconf -e "smtpd_milters = inet:${TEST_MILTER_ENDPOINT:-milter:9999}"
if [ "${TEST_RELAY_ONLY:-}" = "1" ]; then
    postconf -e 'myhostname = relay.example.test'
    postconf -e 'smtpd_milters ='
fi
postconf -e 'milter_protocol = 6'
postconf -e 'milter_default_action = tempfail'
postconf -e 'milter_content_timeout = 30s'
postconf -e 'message_size_limit = 26214400'
postconf -e "relayhost = ${TEST_RELAYHOST:-[smtp-test]:1025}"
if [ -n "${TEST_CONTENT_FILTER:-}" ]; then
    postconf -e "content_filter = $TEST_CONTENT_FILTER"
fi
postconf -e 'smtp_host_lookup = native'
postconf -e 'maillog_file = /dev/stdout'
port=${TEST_SMTP_PORT:-smtp}
if [ "$port" != smtp ]; then
    postconf -MX 'smtp/inet'
fi
postconf -M "$port/inet=$port inet n - n - - smtpd"
postconf -M 'smtp/unix=smtp unix - - n - - smtp'
postconf -M 'cleanup/unix=cleanup unix n - n - 0 cleanup'
exec postfix start-fg
