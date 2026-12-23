<?php

namespace App\Tests\Factory;

use App\Entity\RedirectRule;
use App\Enum\RedirectDecision;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<RedirectRule>
 */
final class RedirectRuleFactory extends PersistentObjectFactory
{
    public function __construct()
    {
    }

    #[\Override]
    public static function class(): string
    {
        return RedirectRule::class;
    }

    #[\Override]
    protected function defaults(): array|callable
    {
        return [
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this
            // ->afterInstantiate(function(RedirectRule $redirectRule): void {})
        ;
    }

    // public function withMatchingPattern(string $pattern): static
    // {
    //     return $this->with([
    //         'matchingPattern' => $pattern,
    //     ]);
    // }

    // public function withRedirectDecision(RedirectDecision $decision): static
    // {
    //     return $this->with([
    //         'decision' => $decision,
    //     ]);
    // }

    // public function allow(): static
    // {
    //     return $this->with([
    //         'decision' => RedirectDecision::ALLOW,
    //     ]);
    // }

    // public function warn(): static
    // {
    //     return $this->with([
    //         'decision' => RedirectDecision::WARN,
    //     ]);
    // }

    // public function block(): static
    // {
    //     return $this->with([
    //         'decision' => RedirectDecision::BLOCK,
    //     ]);
    // }
}
