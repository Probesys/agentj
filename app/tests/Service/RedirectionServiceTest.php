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
            ->withMatchingPattern($matchingPattern)
            ->withRedirectDecision($decision)
            ->create();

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
            RedirectDecision::ALLOW,
            'www.example.org',
            RedirectDecision::BLOCK,
        ];
        yield 'with unhandled protocol' => [
            'www.example.org',
            RedirectDecision::ALLOW,
            'sftp:://www.example.org',
            RedirectDecision::BLOCK,
        ];
        yield 'match HTTP' => [
            'www.example.org',
            RedirectDecision::ALLOW,
            'http:://www.example.org',
            RedirectDecision::BLOCK,
        ];
        yield 'match HTTPS' => [
            'www.example.org',
            RedirectDecision::ALLOW,
            'https:://www.example.org',
            RedirectDecision::BLOCK,
        ];
        yield 'with trailing slash' => [
            'www.example.org/test',
            RedirectDecision::ALLOW,
            'https://www.example.org/test/',
            RedirectDecision::ALLOW,
        ];
        yield 'with wildcard' => [
            'www.example.org/*',
            RedirectDecision::ALLOW,
            'https://www.example.org/test/page.html',
            RedirectDecision::ALLOW,
        ];
        yield 'with wildcard composed' => [
            'www.example.org/*/test/*.html',
            RedirectDecision::ALLOW,
            'https://www.example.org/sub/sub/test/page.html',
            RedirectDecision::ALLOW,
        ];
    }
}
