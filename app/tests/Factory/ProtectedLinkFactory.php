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
        // The entity has no setters: other attributes (e.g. the token) are
        // forced after the constructor.
        return $this->instantiateWith(Instantiator::withConstructor()->alwaysForce());
    }
}
