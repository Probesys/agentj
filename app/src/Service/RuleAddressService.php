<?php

namespace App\Service;

class RuleAddressService
{
    /**
     * Compute the RuleAddress priority of the given lookup key.
     *
     * @see https://gitlab.com/amavis/amavis/-/blob/master/README_FILES/README.lookups
     */
    public static function computePriority(string $lookupKey): int
    {
        $lookupKey = trim($lookupKey);

        if ($lookupKey === '@.') {
            // Catchall has the lowest possible priority.
            return 0;
        }

        if (str_starts_with($lookupKey, '@')) {
            // The key doesn't have a local part, only the host.
            $host = substr($lookupKey, 1);

            if (str_starts_with($host, '.')) {
                // The hosts starts with a dot, so it includes others levels of
                // the domain. The priority depends on how many levels are
                // included in the lookup key.
                $host = substr($host, 1); // skip the first dot
                $explodedHost = explode('.', $host);
                $countDomainLevels = count($explodedHost);

                return match ($countDomainLevels) {
                    // Top-Level Domain only
                    1 => 1,
                    // Second-Level Domain
                    2 => 2,
                    // Any number of sub-domains
                    default => 3,
                };
            } else {
                // The host is exact (i.e. not starting with a dot).
                return 5;
            }
        } else {
            // The key includes a local user part. Amavis documentation suggests
            // to distinguish between: user (priority 6), user+foo (priority 7),
            // user@sub.example.com (priority 8) and user+foo@sub.example.com
            // (priority 9). AgentJ doesn't handle "+"-like aliases though, and
            // doesn't allow to create "local-only" rules, so we only have to
            // handle one case.
            return 6;
        }
    }
}
