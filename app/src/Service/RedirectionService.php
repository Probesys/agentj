<?php

namespace App\Service;

use App\Entity\ProtectedLink;
use App\Entity\ProtectedLinkVisit;
use App\Entity\RedirectRule;
use App\Enum\RedirectDecision;
use App\Repository\RedirectRuleRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

class RedirectionService
{
    public function __construct(
        private RedirectRuleRepository $redirectRuleRepository,
        private EntityManagerInterface $entityManager,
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

    public function trackVisit(ProtectedLink $link, RedirectDecision $decision): void
    {
        $visit = new ProtectedLinkVisit();
        $visit->setProtectedLink($link);
        $visit->setDecision($decision);
        $visit->setCreatedAt(new DateTimeImmutable());

        $this->entityManager->persist($visit);
        $this->entityManager->flush();
    }

    private function checkLinkMatchRule(string $destination, RedirectRule $rule): ?RedirectDecision
    {
        $pattern = $this->rewriteRuleAsRegex($rule->getMatchingPattern());

        if (preg_match($pattern, $destination) === 1) {
            return $rule->getDecision();
        }

        return null;
    }

    private function rewriteRuleAsRegex(string $rule): string
    {
        $pattern = $rule;

        if (!str_starts_with($pattern, 'http://') && !str_starts_with($pattern, 'https://')) {
            // Start the pattern with http or https matching.
            $pattern = '^(?:http|https)://' . $pattern;
        }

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

        // Escape /
        $pattern = str_replace("/", "\/", $pattern);

        // Remove not needed escaped character from regex pattern
        // Replace * to match anything (escaped => not escaped)
        $pattern = str_replace("\\*", ".*", $pattern);
        $pattern = str_replace('\?\:', '?:', $pattern);
        $pattern = str_replace('\^', '^', $pattern);
        $pattern = str_replace('\(', '(', $pattern);
        $pattern = str_replace('\)', ')', $pattern);
        $pattern = str_replace('\|', '|', $pattern);

        // Surround with / to make it a valid preg_match pattern
        $pattern = '/' . $pattern . '/';

        return $pattern;
    }
}
