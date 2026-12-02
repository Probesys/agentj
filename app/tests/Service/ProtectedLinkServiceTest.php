<?php

namespace App\Tests\Service;

use App\Entity\ProtectedLink;
use App\Repository\ProtectedLinkRepository;
use App\Service\ProtectedLinkService;
use App\Tests\Factory\ProtectedLinkFactory;
use App\Util\Random;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class ProtectedLinkServiceTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private const BASE_REWRITE_URL = 'https://agentj.example.org';

    private ProtectedLinkService $service;

    private ProtectedLinkRepository $repository;

    private RouterInterface $router;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = static::getContainer()->get(ProtectedLinkRepository::class);
        $this->router = static::getContainer()->get(RouterInterface::class);
        $this->router->setContext(RequestContext::fromUri(self::BASE_REWRITE_URL));
        $this->service = new ProtectedLinkService($this->repository, $this->router);
    }

    public function testProtectReturnsAProtectedLinkAndStoresIt(): void
    {
        $url = 'https://example.com/a?x=1';

        $results = $this->service->protect('Alice@Example.org', [$url]);

        self::assertSame([$url], array_keys($results));
        $protectedLink = $this->repository->findOneByToken($this->extractToken($results[$url]));

        self::assertNotNull($protectedLink);
        self::assertSame('https://example.com/a?x=1', $protectedLink->getDestination());
        self::assertSame('alice@example.org', $protectedLink->getRecipient());
    }

    public function testProtectIndexesTheResultsByUrl(): void
    {
        $results = $this->service->protect('alice@example.org', [
            'https://example.com/first',
            'mailto:bob@example.com',
            'https://example.com/second',
        ]);

        self::assertSame([
            'https://example.com/first',
            'mailto:bob@example.com',
            'https://example.com/second',
        ], array_keys($results));
        self::assertSame(['error' => ProtectedLinkService::ERROR_INVALID_URL], $results['mailto:bob@example.com']);
        $firstLink = $this->repository->findOneByToken($this->extractToken($results['https://example.com/first']));
        $secondLink = $this->repository->findOneByToken($this->extractToken($results['https://example.com/second']));
        self::assertSame('https://example.com/first', $firstLink?->getDestination());
        self::assertSame('https://example.com/second', $secondLink?->getDestination());
    }

    public function testProtectReturnsASingleResultForIdenticalUrls(): void
    {
        $results = $this->service->protect('alice@example.org', [
            'https://example.com/a',
            'https://example.com/a',
        ]);

        self::assertSame(['https://example.com/a'], array_keys($results));
        $this->extractToken($results['https://example.com/a']);
        self::assertSame(1, ProtectedLinkFactory::count());
    }

    public function testProtectCreatesNewLinksOnEachCall(): void
    {
        $firstResults = $this->service->protect('alice@example.org', ['https://example.com/a']);
        $secondResults = $this->service->protect('alice@example.org', ['https://example.com/a']);

        self::assertNotSame(
            $this->extractToken($firstResults['https://example.com/a']),
            $this->extractToken($secondResults['https://example.com/a']),
        );
        self::assertSame(2, ProtectedLinkFactory::count());
    }

    public function testProtectAcceptsUpperCaseSchemes(): void
    {
        $results = $this->service->protect('alice@example.org', ['HTTPS://example.com/a']);

        $this->extractToken($results['HTTPS://example.com/a']);
    }

    #[DataProvider('invalidUrlProvider')]
    public function testProtectReturnsAnErrorForAnInvalidUrl(string $url): void
    {
        $results = $this->service->protect('alice@example.org', [$url]);

        self::assertSame([$url => ['error' => ProtectedLinkService::ERROR_INVALID_URL]], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUrlProvider(): array
    {
        return [
            'mailto' => ['mailto:bob@example.com'],
            'ftp' => ['ftp://example.com/file'],
            'javascript' => ['javascript:alert(1)'],
            'no scheme' => ['example.com/a'],
            'empty' => [''],
            'no host' => ['https:///a'],
            'space' => ['https://example.com/a b'],
            'control character' => ["https://example.com/a\x01"],
            'backslash' => ['https://evil.com\\@agentj.example.org/i/abcdefghijklmnopqrstuv'],
        ];
    }

    public function testProtectReturnsAnAlreadyProtectedLinkUnchanged(): void
    {
        $token = Random::generate(ProtectedLink::TOKEN_LENGTH);
        $urls = [
            self::BASE_REWRITE_URL . '/i/' . $token,
            'https://AGENTJ.example.org/i/' . $token,
            self::BASE_REWRITE_URL . '/i/not-a-token',
        ];

        $results = $this->service->protect('alice@example.org', $urls);

        self::assertSame([
            $urls[0] => ['link' => $urls[0]],
            $urls[1] => ['link' => $urls[1]],
            $urls[2] => ['link' => $urls[2]],
        ], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    public function testProtectReturnsAnAlreadyProtectedLinkWithABasePathUnchanged(): void
    {
        $this->router->setContext(RequestContext::fromUri(self::BASE_REWRITE_URL . '/agentj'));
        $token = Random::generate(ProtectedLink::TOKEN_LENGTH);
        $url = self::BASE_REWRITE_URL . '/agentj/i/' . $token;

        $results = $this->service->protect('alice@example.org', [$url]);

        self::assertSame([$url => ['link' => $url]], $results);
        self::assertSame(0, ProtectedLinkFactory::count());
    }

    #[DataProvider('protectedLinkOfAnotherOriginProvider')]
    public function testProtectProtectsAProtectedLinkOfAnotherSchemeOrPort(string $url): void
    {
        $results = $this->service->protect('alice@example.org', [$url]);

        $protectedLink = $this->repository->findOneByToken($this->extractToken($results[$url]));
        self::assertSame($url, $protectedLink?->getDestination());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function protectedLinkOfAnotherOriginProvider(): array
    {
        $path = '/i/abcdefghijklmnopqrstuv';

        return [
            'other scheme' => ['http://agentj.example.org' . $path],
            'other port' => ['https://agentj.example.org:8443' . $path],
            'default port of the other scheme' => ['https://agentj.example.org:80' . $path],
        ];
    }

    public function testProtectProtectsAProtectedLinkWithUserInformation(): void
    {
        $url = 'https://evil.com@agentj.example.org/i/abcdefghijklmnopqrstuv';

        $results = $this->service->protect('alice@example.org', [$url]);

        $protectedLink = $this->repository->findOneByToken($this->extractToken($results[$url]));
        self::assertSame($url, $protectedLink?->getDestination());
    }

    public function testProtectAcceptsAProtectedLinkFromAnotherInstance(): void
    {
        $token = Random::generate(ProtectedLink::TOKEN_LENGTH);

        $url = 'https://other.example.org/i/' . $token;

        $results = $this->service->protect('alice@example.org', [$url]);

        $this->extractToken($results[$url]);
    }

    #[DataProvider('notProtectedLinkPathProvider')]
    public function testProtectAcceptsALinkToTheAppWhichIsNotAProtectedLink(string $path): void
    {
        $url = self::BASE_REWRITE_URL . $path;

        $results = $this->service->protect('alice@example.org', [$url]);

        $this->extractToken($results[$url]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notProtectedLinkPathProvider(): array
    {
        return [
            'page of the app' => ['/message/spam'],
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
        self::assertSame(ProtectedLink::TOKEN_LENGTH, strlen($token));

        return $token;
    }
}
