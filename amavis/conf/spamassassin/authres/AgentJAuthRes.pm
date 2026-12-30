package Mail::SpamAssassin::Plugin::AgentJAuthRes;

use strict;
use warnings;
use parent 'Mail::SpamAssassin::Plugin::AuthRes';
use Socket qw(AI_NUMERICHOST SOCK_STREAM getaddrinfo);
use Mail::SpamAssassin::Logger qw(dbg);

# AuthRes parses the header. This adapter supplies Mailguard's verdicts to
# the existing SpamAssassin rules; without a usable verdict, the native
# checks still run. Each rule keeps its existing score.
sub new {
    my ($class, $mailsa) = @_;
    my $self = $class->SUPER::new($mailsa);
    $self->register_eval_rule('check_agentj_dkim_valid', $Mail::SpamAssassin::Conf::TYPE_FULL_EVALS);
    return $self;
}

sub parsed_metadata {
    my ($self, $opts) = @_;
    my $pms = $opts->{permsgstatus};
    my $peer = $pms->{msg}->{suppl_attrib}->{agentj_lmtp_peer};
    return unless defined $peer;

    # Select the exact ordinary field that Postfix reserves at ingress.
    # Do not let the base plugin collect ARC or third-party results.
    my @authservs = keys %{$pms->{conf}->{authres_trusted_authserv}};
    return unless @authservs == 1;
    my ($authserv) = @authservs;
    my @headers = grep { /\A\Q$authserv\E[ \t]*;/iaa } $pms->get('Authentication-Results');
    return unless @headers == 1;

    # The authserv-id alone does not identify who delivered the message.
    # Amavis supplies the actual LMTP peer; trust the header only from the
    # inbound Postfix service, which removes incoming claims to that ID.
    my ($peer_error, @peer_addrs) = getaddrinfo($peer, undef, {flags => AI_NUMERICHOST, socktype => SOCK_STREAM});
    my ($smtp_error, @smtp_addrs) = getaddrinfo('smtp', undef, {socktype => SOCK_STREAM});
    return if $peer_error || $smtp_error;
    return unless grep { $_->{addr} eq $peer_addrs[0]->{addr} } @smtp_addrs;

    # Keep this verdict separate from any results parsed by other plugins.
    local $pms->{authres_parsed} = {};
    eval { $self->parse_authres($pms, 'Authentication-Results', $headers[0]); 1 }
        or do {
            dbg('agentjauthres: unusable result from %s: %s', $authserv, $@);
            return;
        };
    dbg('agentjauthres: using results from %s', $authserv);
    my $parsed = $pms->{authres_parsed};
    $pms->{agentj_dkim_results} = $parsed->{dkim};

    # Mark only the SPF identity that Mailguard checked as complete. If the
    # result is absent, or for the other identity, the native rules use DNS.
    my ($spf) = @{$parsed->{spf} // []};
    if ($spf) {
        my $smtp = $spf->{properties}->{smtp};
        my $scope = exists $smtp->{mailfrom} ? 'spf_' : exists $smtp->{helo} ? 'spf_helo_' : undef;
        if (defined $scope) {
            $pms->{$scope . 'checked'} = 1;
            $pms->{$scope . $spf->{result}} = 1;
        }
    }

    my ($dmarc) = @{$parsed->{dmarc} // []};
    if ($dmarc) {
        my $result = $dmarc->{result};
        my $policy = $dmarc->{properties}->{policy}->{dmarc} // '';
        # A failure alone cannot select DMARC_NONE, DMARC_QUAR or
        # DMARC_REJECT. Leave the native check in charge if policy is unknown.
        return if $result eq 'fail' && $policy !~ /\A(?:none|quarantine|reject)\z/;
        $pms->{dmarc_checked} = 1;
        $pms->{dmarc_result} = $result;
        $pms->{dmarc_policy} = $result eq 'none' ? 'no policy available' : $policy;
    }
}

sub check_agentj_dkim_valid {
    my ($self, $pms) = @_;
    # One passing signature is enough for the general DKIM rule. If there
    # is no local verdict or an unresolved signature, use the native check.
    my @results = map { $_->{result} } @{$pms->{agentj_dkim_results} // []};
    return 1 if grep { $_ eq 'pass' } @results;
    return 0 if @results && !grep { $_ eq 'temperror' } @results;

    my $dkim = $pms->{conf}->{eval_plugins}->{check_dkim_valid};
    return $dkim->check_dkim_valid($pms) if $dkim;
    return 0;
}

1;
