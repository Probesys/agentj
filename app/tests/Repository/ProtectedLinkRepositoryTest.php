<?php

namespace App\Tests\Repository;

use App\Repository\ProtectedLinkRepository;
use App\Tests\Factory\ProtectedLinkFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class ProtectedLinkRepositoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const TOKEN = 'abcdefghijklmnopqrstuv';

    private ProtectedLinkRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = static::getContainer()->get(ProtectedLinkRepository::class);
    }

    public function testFindOneByTokenReturnsTheProtectedLink(): void
    {
        $protectedLink = ProtectedLinkFactory::createOne([
            'destination' => 'https://example.com/a?x=1',
            'recipient' => 'alice@example.org',
        ]);

        $result = $this->repository->findOneByToken($protectedLink->getToken());

        self::assertNotNull($result);
        self::assertSame($protectedLink->getId(), $result->getId());
        self::assertSame('https://example.com/a?x=1', $result->getDestination());
        self::assertSame('alice@example.org', $result->getRecipient());
    }

    public function testFindOneByTokenReturnsNullForAnUnknownToken(): void
    {
        ProtectedLinkFactory::createOne(['token' => self::TOKEN]);

        $result = $this->repository->findOneByToken('bbbbbbbbbbbbbbbbbbbbbb');

        self::assertNull($result);
    }

    public function testFindOneByTokenIsCaseSensitive(): void
    {
        ProtectedLinkFactory::createOne(['token' => self::TOKEN]);

        $result = $this->repository->findOneByToken(strtoupper(self::TOKEN));

        self::assertNull($result);
    }

    public function testFindOneByTokenReturnsNullForAMalformedToken(): void
    {
        ProtectedLinkFactory::createOne(['token' => self::TOKEN]);

        $result = $this->repository->findOneByToken(self::TOKEN . ' ');

        self::assertNull($result);
    }
}
