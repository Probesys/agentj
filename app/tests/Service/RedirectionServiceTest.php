<?php

namespace App\Tests\Service;

use App\Enum\RedirectDecision;
use App\Service\RedirectionService;
use App\Tests\Factory\ProtectedLinkFactory;
use App\Tests\Factory\RedirectRuleFactory;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class RedirectionServiceTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private RedirectionService $redirectionService;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        static::bootKernel();
        $this->redirectionService = $this->getContainer()->get(RedirectionService::class);
    }

    #[DataProvider('provideURLs')]
    public function testCheckLinkMatchRule(
        string $matchingPattern,
        RedirectDecision $decision,
        string $url,
        RedirectDecision $expectedDecision,
    ): void {
        $link = ProtectedLinkFactory::new()
            ->create([
                'destination' => $url,
            ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => $matchingPattern,
                'decision' => $decision,
            ]);

        $result = $this->redirectionService->checkLink($link);
        self::assertSame($expectedDecision, $result);
    }

    /**
     * @return iterable<string, array{
     *   string,
     *   RedirectDecision,
     *   string,
     *   RedirectDecision
     * }>
     */
    public static function provideURLs(): iterable
    {
        yield 'without HTTP(s) protocol' => [
            'www.example.org',
            RedirectDecision::BLOCK,
            'www.example.org', // Should not happen, but ProtectedLink stored without protocol
            RedirectDecision::ALLOW, // Default rule applied
        ];
        yield 'with unhandled protocol' => [
            'www.example.org',
            RedirectDecision::BLOCK,
            'sftp:://www.example.org',
            RedirectDecision::ALLOW, // Default rule applied
        ];
        yield 'match HTTP' => [
            'www.example.org',
            RedirectDecision::WARN,
            'http://www.example.org',
            RedirectDecision::WARN,
        ];
        yield 'match HTTPS' => [
            'www.example.org',
            RedirectDecision::WARN,
            'https://www.example.org',
            RedirectDecision::WARN,
        ];
        yield 'redirect rule including protocol' => [
            'https://www.example.org',
            RedirectDecision::WARN,
            'https://www.example.org',
            RedirectDecision::WARN,
        ];
        yield 'match httpbin domain' => [
            'httpbin.org',
            RedirectDecision::WARN,
            'https://httpbin.org',
            RedirectDecision::WARN,
        ];
        yield 'with trailing slash' => [
            'www.example.org/test',
            RedirectDecision::BLOCK,
            'https://www.example.org/test/',
            RedirectDecision::BLOCK,
        ];
        yield 'with wildcard' => [
            'www.example.org/*',
            RedirectDecision::BLOCK,
            'https://www.example.org/test/page.html',
            RedirectDecision::BLOCK,
        ];
        yield 'with wildcard composed' => [
            'www.example.org/*/test/*.html',
            RedirectDecision::BLOCK,
            'https://www.example.org/sub/sub/test/page.html',
            RedirectDecision::BLOCK,
        ];
    }
}
