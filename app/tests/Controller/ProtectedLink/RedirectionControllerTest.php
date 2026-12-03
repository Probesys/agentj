<?php

namespace App\Tests\Controller\ProtectedLink;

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

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->urlGenerator = $this->client->getContainer()->get(UrlGeneratorInterface::class);
        $this->translator = $this->client->getContainer()->get(TranslatorInterface::class);
    }

    public function testProtectedLinkWithWarnDecisionShouldTriggerWarningMessage(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://www.example.org/test/img/tux.png',
        ]);
        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        RedirectRuleFactory::new()
            ->warn()
            ->withMatchingPattern('*.example.org/*/img/*')
            ->create();

        $this->client->request(Request::METHOD_GET, $url);

        // Warning text is displayed
        $expected = $this->translator->trans('UrlRewritting.redirect.warn.content', locale: 'en');
        $expected = explode('<br />', $expected);
        // Text first part
        self::assertSelectorTextContains(
            '[data-test="content"]',
            $expected[0],
        );
        // Text second part (after line return)
        self::assertSelectorTextContains(
            '[data-test="content"]',
            $expected[1],
        );
        // Confirm button is displayed
        self::assertSelectorTextSame(
            '[data-test="confirm-button"]',
            $this->translator->trans('UrlRewritting.redirect.confirm', locale: 'en'),
        );
    }

    public function testProtectedLinkWithBlockDecisionShouldTriggerBlockMessage(): void
    {
        $protectedLink = ProtectedLinkFactory::new()->create([
            'destination' => 'https://www.example.org/test/img/tux.png',
        ]);
        $url = $this->urlGenerator->generate('protected_link_redirect', [
            'token' => $protectedLink->getToken(),
        ]);
        RedirectRuleFactory::new()
            ->block()
            ->withMatchingPattern('*.example.org/*/img/*')
            ->create();

        $this->client->request(Request::METHOD_GET, $url);

        // Block text is displayed
        $expected = $this->translator->trans('UrlRewritting.redirect.block.content', locale: 'en');
        self::assertSelectorTextSame(
            '[data-test="content"]',
            $expected,
        );
        // No button displayed
        self::assertSelectorNotExists(
            '[data-test="confirm-button"]',
        );
    }
}
