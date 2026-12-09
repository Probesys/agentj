#!/bin/sh
set -eu

postconf -c /etc/postfix-in -e \
    'message_size_limit=26214400' \
    'smtpd_milters=inet:127.0.0.1:9998' \
    'non_smtpd_milters=' \
    'agentjpolicy_destination_recipient_limit=1'

# Queue the Amavis reinjection, then run the policy with one recipient per transaction.
policy_port=10026
policy_listener=127.0.0.1:$policy_port/inet
# The base entrypoint expands its master.cf placeholders after this script.
if ! grep -q '^agentjpolicy[[:space:]]' /etc/postfix-in/master.cf; then
    cat >> /etc/postfix-in/master.cf <<EOF
agentjpolicy unix - - n - - smtp
127.0.0.1:$policy_port inet n - n - - smtpd
EOF
fi

# Leave room for the headers added by Postfix and Amavis before the SDK limit.
reinjection=0.0.0.0:10025/inet
postconf -c /etc/postfix-in -P \
    'smtp/inet/message_size_limit=24000000' \
    "$reinjection/mynetworks=$MILTER_AMAVIS_PEER/32" \
    "$reinjection/content_filter=agentjpolicy:[127.0.0.1]:$policy_port" \
    "$reinjection/smtpd_authorized_xclient_hosts=" \
    "$reinjection/smtpd_authorized_xforward_hosts=" \
    "$reinjection/receive_override_options=no_header_body_checks,no_unknown_recipient_checks,no_milters,no_address_mappings" \
    'agentjpolicy/unix/smtp_tls_security_level=none' \
    'agentjpolicy/unix/disable_mime_output_conversion=yes' \
    "$policy_listener/content_filter=" \
    "$policy_listener/mynetworks=127.0.0.1/32" \
    "$policy_listener/smtpd_relay_restrictions=permit_mynetworks,reject" \
    "$policy_listener/smtpd_recipient_restrictions=" \
    "$policy_listener/smtpd_authorized_xclient_hosts=" \
    "$policy_listener/smtpd_authorized_xforward_hosts=" \
    "$policy_listener/smtpd_milters=inet:127.0.0.1:9999" \
    "$policy_listener/receive_override_options=no_header_body_checks,no_unknown_recipient_checks" \
    "$policy_listener/local_header_rewrite_clients="

exec /entrypoint.sh
