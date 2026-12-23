<?php

namespace App\Tests\Controller\ProtectedLink;

use App\Enum\RedirectDecision;
use App\Tests\Factory\ProtectedLinkFactory;
use App\Tests\Factory\RedirectRuleFactory;
use App\Tests\Trait\RestoreEnv;
use Override;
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
    use RestoreEnv;

    private KernelBrowser $client;
    private UrlGeneratorInterface $urlGenerator;
    private TranslatorInterface $translator;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->backupEnv();

        $this->client = static::createClient();
        $this->urlGenerator = $this->client->getContainer()->get(UrlGeneratorInterface::class);
        $this->translator = $this->client->getContainer()->get(TranslatorInterface::class);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->restoreEnv();

        parent::tearDown();
    }

    public function testProtectedLinkWithAllowDecisionShouldRedirect(): void
    {
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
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
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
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
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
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
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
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

    private function setEnvVar(string $name, string $value): void
    {
        self::ensureKernelShutdown();

        $this->setEnv($name, $value);

        $this->client = static::createClient();
    }
}
