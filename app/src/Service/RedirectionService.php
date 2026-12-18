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

        // If no matching, block by default
        return RedirectDecision::BLOCK;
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
        $pattern = str_replace("/", "\\/", $pattern);
        $pattern = str_replace(".", "\.", $pattern);

        // Replace * to match anything
        $pattern = str_replace("*", ".*", $pattern);

        // Surround with / to make it a valid preg_match pattern
        $pattern = '/' . $pattern . '/';

        return $pattern;
    }
}
