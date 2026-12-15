<?php

namespace App\Tests\Controller\ProtectedLink;

use App\Enum\RedirectDecision;
use App\Repository\ProtectedLinkVisitRepository;
use App\Tests\Factory\ProtectedLinkFactory;
use App\Tests\Factory\RedirectRuleFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class RedirectionControllerTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;
    private UrlGeneratorInterface $urlGenerator;
    private TranslatorInterface $translator;
    private ProtectedLinkVisitRepository $protectedLinkVisitRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->urlGenerator = $this->client->getContainer()->get(UrlGeneratorInterface::class);
        $this->translator = $this->client->getContainer()->get(TranslatorInterface::class);
        $this->protectedLinkVisitRepository = $this->client->getContainer()->get(ProtectedLinkVisitRepository::class);
    }

    public function testProtectedLinkWithAllowDecisionShouldRedirect(): void
    {
        $destionationUrl = 'https://www.example.org/test/img/tux.png';
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => $destionationUrl,
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => '*.example.org/*/img/*',
                'decision' => RedirectDecision::ALLOW,
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseRedirects($destionationUrl);
    }

    public function testProtectedLinkWithWarnDecisionShouldTriggerWarningMessage(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://www.example.org/test/img/tux.png',
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => '*.example.org/*/img/*',
                'decision' => RedirectDecision::WARN
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        // Warning text is displayed
        $expected = $this->translator->trans('LinkProtection.redirect.warn.content', locale: 'en');
        self::assertSelectorTextContains(
            '[data-test="content"]',
            $expected,
        );
        // Confirm button is displayed
        self::assertSelectorTextSame(
            '[data-test="confirm-button"]',
            $this->translator->trans('LinkProtection.redirect.confirm', locale: 'en'),
        );
    }

    public function testProtectedLinkWithBlockDecisionShouldTriggerBlockMessage(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://www.example.org/test/img/tux.png',
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => '*.example.org/*/img/*',
                'decision' => RedirectDecision::BLOCK,
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        // Block text is displayed
        $expected = $this->translator->trans('LinkProtection.redirect.block.content', locale: 'en');
        self::assertSelectorTextSame(
            '[data-test="content"]',
            $expected,
        );
        // No button displayed
        self::assertSelectorNotExists(
            '[data-test="confirm-button"]',
        );
    }

    public function testProtectedLinkWithNoMatchingRuleShouldRedirect(): void
    {
        $destionationUrl = 'https://www.example.org/test/img/tux.png';
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => $destionationUrl,
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => '*.example.org/img/*',
                'decision' => RedirectDecision::BLOCK
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseRedirects($destionationUrl);
    }

    public function testAccessProtectedLinkAllowShouldTrackAVisit(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://example.org/test/img/tux.png',
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => 'example.org*',
                'decision' => RedirectDecision::ALLOW,
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertSame(
            1,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::ALLOW),
        );
        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::WARN),
        );
        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::BLOCK),
        );
    }

    public function testAccessProtectedLinkWarnShouldTrackAVisit(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://example.org/test/img/tux.png',
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => 'example.org*',
                'decision' => RedirectDecision::WARN,
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::ALLOW),
        );
        self::assertSame(
            1,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::WARN),
        );
        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::BLOCK),
        );
    }

    public function testAccessProtectedLinkBlockShouldTrackAVisit(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://example.org/test/img/tux.png',
        ]);
        RedirectRuleFactory::new()
            ->create([
                'matchingPattern' => 'example.org*',
                'decision' => RedirectDecision::BLOCK,
            ]);

        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::ALLOW),
        );
        self::assertSame(
            0,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::WARN),
        );
        self::assertSame(
            1,
            $this->protectedLinkVisitRepository->getCountByCategory(RedirectDecision::BLOCK),
        );
    }
}
