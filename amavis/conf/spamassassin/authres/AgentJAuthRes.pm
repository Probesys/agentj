package Mail::SpamAssassin::Plugin::AgentJAuthRes;

use strict;
use warnings;
use parent 'Mail::SpamAssassin::Plugin::AuthRes';

sub new {
    my ($class, $mailsa) = @_;
    my $self = $class->SUPER::new($mailsa);
    $self->register_eval_rule('check_agentj_dmarc_policy', $Mail::SpamAssassin::Conf::TYPE_HEAD_EVALS);
    return $self;
}

sub parse_authres {
    my ($self, $pms, $name, $value) = @_;
    # AuthRes also reads AAR and prefers a pass across results. Only use the
    # ordinary field emitted by Go; ARC fields belong to the sender's chain.
    return 1 unless lc($name) eq 'authentication-results';
    return $self->SUPER::parse_authres($pms, $name, $value);
}

sub check_agentj_dmarc_policy {
    my ($self, $pms, $policy) = @_;
    return 0 unless $self->check_authres_result($pms, 'dmarc', 'fail');
    my ($result) = @{$pms->{authres_parsed}{dmarc}};
    return ($result->{properties}{policy}{dmarc} // '') eq $policy;
}

1;
