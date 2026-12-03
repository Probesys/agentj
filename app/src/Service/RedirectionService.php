<?php

namespace App\Service;

use App\Entity\ProtectedLink;
use App\Entity\RedirectRule;
use App\Enum\RedirectDecision;
use App\Repository\RedirectRuleRepository;

class RedirectionService
{
    public function __construct(
        private RedirectRuleRepository $redirectRuleRepository,
    ) {
    }

    public function checkLink(ProtectedLink $link): RedirectDecision
    {
        // Retrieve RedirectRules
        $rules = $this->redirectRuleRepository->findAll();

        foreach ($rules as $rule) {
            $decision = $this->checkLinkMatchRule(
                $link->getDestination(),
                $rule,
            );

            // Apply the decision of the first matching RedirectRule
            if ($decision !== null) {
                return $decision;
            }
        }

        // If no matching, allow by default
        return RedirectDecision::ALLOW;
    }

    private function checkLinkMatchRule(string $link, RedirectRule $rule): ?RedirectDecision
    {
        $pattern = $this->rewriteRuleAsRegex($rule->getMatchingPattern());

        preg_match_all($pattern, $link, $out);
        $fullMatch = $out[0] ?? [];

        if (count($fullMatch) === 1) {
            return $rule->getDecision();
        }

        return null;
    }

    private function rewriteRuleAsRegex(string $rule): string
    {
        $pattern = $rule;

        $pattern = preg_quote($pattern);

        // Remove trailing '/'
        $pattern = mb_rtrim($pattern, '/');

        // If rule does not end with *, it's a strict match.
        if (!str_ends_with($pattern, '*')) {
            // Accept trailing /
            $pattern = $pattern . '[/]{0,1}';

            // So add a end delimiter to the pattern.
            $pattern = $pattern . '$';
        }

        if (!str_starts_with($pattern, 'http') || !str_starts_with($pattern, 'https')) {
            // Start the pattern with http or https matching.
            $pattern = '^(?:http|https)://' . $pattern;
        }

        // Escape /
        // dump($pattern);
        $pattern = str_replace("/", "\/", $pattern);
        // $pattern = str_replace(".", "\.", $pattern);
        // dump($pattern);

        // Replace * to match anything
        $pattern = str_replace("*", ".*", $pattern);

        // Surround with / to make it a valid preg_match pattern
        $pattern = '/' . $pattern . '/';

        dump($pattern);

        return $pattern;
    }
}
