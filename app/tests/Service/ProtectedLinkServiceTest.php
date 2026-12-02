<?php

namespace App\Tests\Service;

use App\Entity\ProtectedLink;
use App\Repository\ProtectedLinkRepository;
use App\Service\ProtectedLinkService;
use App\Tests\Factory\ProtectedLinkFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class ProtectedLinkServiceTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const BASE_REWRITE_URL = 'https://agentj.example.org';

    private ProtectedLinkService $service;

    private ProtectedLinkRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = static::getContainer()->get(ProtectedLinkRepository::class);
        $this->service = new ProtectedLinkService($this->repository, self::BASE_REWRITE_URL);
    }

    public function testProtectReturnsAProtectedLinkAndStoresIt(): void
    {
        $results = $this->service->protect('Alice@Example.org', ['https://example.com/a?x=1']);

        self::assertCount(1, $results);
        $protectedLink = $this->repository->findOneByToken($this->extractToken($results[0]));

        self::assertNotNull($protectedLink);
        self::assertSame('https://example.com/a?x=1', $protectedLink->getDestination());
        self::assertSame('alice@example.org', $protectedLink->getRecipient());
    }

    public function testProtectKeepsTheOrderOfTheUrls(): void
    {
        $results = $this->service->protect('alice@example.org', [
            'https://example.com/first',
            'mailto:bob@example.com',
            'https://example.com/second',
        ]);

        self::assertCount(3, $results);
        self::assertSame(['error' => ProtectedLinkService::ERROR_INVALID_SCHEME], $results[1]);
        $firstLink = $this->repository->findOneByToken($this->extractToken($results[0]));
        $secondLink = $this->repository->findOneByToken($this->extractToken($results[2]));
        self::assertSame('https://example.com/first', $firstLink?->getDestination());
        self::assertSame('https://example.com/second', $secondLink?->getDestination());
    }

    public function testProtectGivesTheSameLinkToIdenticalUrls(): void
    {
        $results = $this->service->protect('alice@example.org', [
            'https://example.com/a',
            'https://example.com/a',
        ]);

        self::assertCount(2, $results);
        self::assertSame($this->extractToken($results[0]), $this->extractToken($results[1]));
        self::assertSame(1, ProtectedLinkFactory::count());
    }

    public function testProtectCreatesNewLinksOnEachCall(): void
    {
        $firstResults = $this->service->protect('alice@example.org', ['https://example.com/a']);
        $secondResults = $this->service->protect('alice@example.org', ['https://example.com/a']);

        self::assertNotSame($this->extractToken($firstResults[0]), $this->extractToken($secondResults[0]));
        self::assertSame(2, ProtectedLinkFactory::count());
    }

    public function testProtectAcceptsUpperCaseSchemes(): void
    {
        $results = $this->service->protect('alice@example.org', ['HTTPS://example.com/a']);

        $this->extractToken($results[0]);
    }

    #[DataProvider('invalidUrlProvider')]
    public function testProtectReturnsAnErrorForAnInvalidUrl(string $url, string $expectedError): void
    {
        $results = $this->service->protect('alice@example.org', [$url]);

        self::assertSame([['error' => $expectedError]], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidUrlProvider(): array
    {
        return [
            'mailto' => ['mailto:bob@example.com', ProtectedLinkService::ERROR_INVALID_SCHEME],
            'ftp' => ['ftp://example.com/file', ProtectedLinkService::ERROR_INVALID_SCHEME],
            'javascript' => ['javascript:alert(1)', ProtectedLinkService::ERROR_INVALID_SCHEME],
            'no scheme' => ['example.com/a', ProtectedLinkService::ERROR_INVALID_SCHEME],
            'empty' => ['', ProtectedLinkService::ERROR_INVALID_SCHEME],
            'no host' => ['https:///a', ProtectedLinkService::ERROR_INVALID_URL],
            'space' => ['https://example.com/a b', ProtectedLinkService::ERROR_INVALID_URL],
            'control character' => ["https://example.com/a\x01", ProtectedLinkService::ERROR_INVALID_URL],
            'too long' => [
                'https://example.com/' . str_repeat('a', ProtectedLinkService::MAX_URL_LENGTH),
                ProtectedLinkService::ERROR_TOO_LONG,
            ],
        ];
    }

    public function testProtectAcceptsAUrlOfTheMaximumLength(): void
    {
        $url = 'https://example.com/';
        $url .= str_repeat('a', ProtectedLinkService::MAX_URL_LENGTH - strlen($url));

        $results = $this->service->protect('alice@example.org', [$url]);

        $this->extractToken($results[0]);
    }

    public function testProtectReturnsAnErrorForAnAlreadyProtectedLink(): void
    {
        $token = ProtectedLink::generateToken();

        $results = $this->service->protect('alice@example.org', [
            self::BASE_REWRITE_URL . '/i/' . $token,
            'https://AGENTJ.example.org/i/' . $token,
        ]);

        self::assertSame([
            ['error' => ProtectedLinkService::ERROR_ALREADY_PROTECTED],
            ['error' => ProtectedLinkService::ERROR_ALREADY_PROTECTED],
        ], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    #[DataProvider('baseRewriteUrlWithPathProvider')]
    public function testProtectReturnsAnErrorForAnAlreadyProtectedLinkWithABasePath(string $baseRewriteUrl): void
    {
        $service = new ProtectedLinkService($this->repository, $baseRewriteUrl);
        $token = ProtectedLink::generateToken();

        $results = $service->protect('alice@example.org', [self::BASE_REWRITE_URL . '/agentj/i/' . $token]);

        self::assertSame([['error' => ProtectedLinkService::ERROR_ALREADY_PROTECTED]], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function baseRewriteUrlWithPathProvider(): array
    {
        return [
            'without trailing slash' => [self::BASE_REWRITE_URL . '/agentj'],
            'with trailing slash' => [self::BASE_REWRITE_URL . '/agentj/'],
        ];
    }

    public function testProtectAcceptsAProtectedLinkFromAnotherInstance(): void
    {
        $token = ProtectedLink::generateToken();

        $results = $this->service->protect('alice@example.org', ['https://other.example.org/i/' . $token]);

        $this->extractToken($results[0]);
    }

    #[DataProvider('notProtectedLinkPathProvider')]
    public function testProtectAcceptsALinkToTheAppWhichIsNotAProtectedLink(string $path): void
    {
        $results = $this->service->protect('alice@example.org', [self::BASE_REWRITE_URL . $path]);

        $this->extractToken($results[0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notProtectedLinkPathProvider(): array
    {
        return [
            'page of the app' => ['/message/spam'],
            'invalid token' => ['/i/not-a-token'],
        ];
    }

    public function testProtectReturnsAnEmptyListForNoUrls(): void
    {
        $results = $this->service->protect('alice@example.org', []);

        self::assertSame([], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    public function testProtectFailsForAnInvalidRecipient(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->protect('not-an-email', ['https://example.com/a']);
    }

    /**
     * Assert that the result is a protected link and return its token.
     *
     * @param array{link: string}|array{error: string} $result
     */
    private function extractToken(array $result): string
    {
        if (!isset($result['link'])) {
            self::fail('The result is not a protected link: ' . json_encode($result));
        }

        $prefix = self::BASE_REWRITE_URL . '/i/';
        self::assertStringStartsWith($prefix, $result['link']);

        $token = substr($result['link'], strlen($prefix));
        self::assertTrue(ProtectedLink::isValidToken($token));

        return $token;
    }
}
