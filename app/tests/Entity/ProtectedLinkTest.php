<?php

namespace App\Tests\Entity;

use App\Entity\ProtectedLink;
use PHPUnit\Framework\TestCase;

class ProtectedLinkTest extends TestCase
{
    public function testConstructInitializesTheTokenAndTheCreationDate(): void
    {
        $protectedLink = new ProtectedLink();

        self::assertSame(ProtectedLink::TOKEN_LENGTH, strlen($protectedLink->getToken()));
        self::assertEqualsWithDelta(new \DateTimeImmutable(), $protectedLink->getCreatedAt(), 5);
    }

    public function testConstructGeneratesADifferentTokenForEachLink(): void
    {
        $firstLink = new ProtectedLink();
        $secondLink = new ProtectedLink();

        self::assertNotSame($firstLink->getToken(), $secondLink->getToken());
    }
}
