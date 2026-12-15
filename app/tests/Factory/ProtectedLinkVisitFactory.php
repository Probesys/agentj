<?php

namespace App\Tests\Factory;

use App\Entity\ProtectedLinkVisit;
use DateTimeImmutable;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ProtectedLinkVisit>
 */
final class ProtectedLinkVisitFactory extends PersistentObjectFactory
{
    public function __construct()
    {
    }

    #[\Override]
    public static function class(): string
    {
        return ProtectedLinkVisit::class;
    }

    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'createdAt' => DateTimeImmutable::createFromMutable(self::faker()->dateTime()),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this
            // ->afterInstantiate(function(ProtectedLinkVisit $protectedLinkVisit): void {})
        ;
    }
}
