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
}
