<?php

namespace App\Tests\Factory;

use App\Entity\ProtectedLink;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ProtectedLink>
 */
final class ProtectedLinkFactory extends PersistentObjectFactory
{
    #[\Override]
    public static function class(): string
    {
        return ProtectedLink::class;
    }

    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'destination' => self::faker()->url(),
            'recipient' => self::faker()->email(),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        // The token has no setter: force it when a test sets it.
        return $this->instantiateWith(Instantiator::withConstructor()->alwaysForce('token'));
    }
}
