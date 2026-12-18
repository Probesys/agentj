<?php

namespace App\Tests\Controller;

use App\Enum\RedirectDecision;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\RedirectRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\SessionHelper;
use App\Tests\Trait\RestoreEnv;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class RedirectRuleControllerTest extends WebTestCase
{
    use Factories;
    use FactoryHelper;
    use ResetDatabase;
    use RestoreEnv;
    use SessionHelper;

    private KernelBrowser $client;
    private UrlGeneratorInterface $urlGenerator;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->backupEnv();
        // To be able to test this API, enable the link protection feature
        $this->setEnv('FEATURE_FLAG_LINK_PROTECTION', 'true');

        $this->client = static::createClient();
        $this->urlGenerator = $this->client->getContainer()->get(UrlGeneratorInterface::class);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->restoreEnv();

        parent::tearDown();
    }

    public function testRedirectRuleApiShouldNotRespondIfFeatureFlagDisabled(): void
    {
        // Set link protection feature flag to false
        self::ensureKernelShutdown();
        $this->setEnv('FEATURE_FLAG_LINK_PROTECTION', 'false');
        $this->client = static::createClient();
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);

        $url = $this->urlGenerator->generate('list_redirect_rules');
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testNotSuperAdminUsersCannotListRedirectRules(): void
    {
        $domain = DomainFactory::createOne();
        $user = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $users = [$user, $admin];

        foreach ($users as $testUser) {
            $this->client->loginUser($testUser);

            $url = $this->urlGenerator->generate('list_redirect_rules');
            $this->client->request(Request::METHOD_GET, $url);

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testSuperAdminUsersCanListRedirectRules(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        RedirectRuleFactory::createMany(2);
        $this->client->loginUser($superAdmin);

        $url = $this->urlGenerator->generate('list_redirect_rules');
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSelectorCount(2, '[data-test="matching-pattern"]');
    }

    public function testNotSuperAdminUsersCannotCreateRedirectRule(): void
    {
        $domain = DomainFactory::createOne();
        $user = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $users = [$user, $admin];

        foreach ($users as $testUser) {
            $this->client->loginUser($testUser);

            $url = $this->urlGenerator->generate('create_redirect_rule');
            $this->client->request(Request::METHOD_POST, $url, [
                'redirect_rule' => [
                    '_token' => $this->generateCsrfToken($this->client, 'create-redirect-rule'),
                    'matchingPattern' => 'www.domain.org/test/*',
                    'decision' => RedirectDecision::ALLOW->value,
                ],
            ]);

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testSuperAdminUsersCanCreateRedirectRule(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        $initialRedirectRuleCount = RedirectRuleFactory::count();

        $url = $this->urlGenerator->generate('create_redirect_rule');
        $this->client->request(Request::METHOD_POST, $url, [
            'redirect_rule' => [
                '_token' => $this->generateCsrfToken($this->client, 'create-redirect-rule'),
                'matchingPattern' => 'www.domain.org/test/*',
                'decision' => RedirectDecision::ALLOW->value,
            ],
        ]);

        self::assertResponseRedirects();
        self::assertSame($initialRedirectRuleCount + 1, RedirectRuleFactory::count());
        self::assertNotNull(RedirectRuleFactory::last()->getCreated());
    }

    public function testNotSuperAdminUsersCannotEditRedirectRule(): void
    {
        $domain = DomainFactory::createOne();
        $user = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $users = [$user, $admin];
        $redirectRule = RedirectRuleFactory::createOne();

        foreach ($users as $testUser) {
            $this->client->loginUser($testUser);

            $url = $this->urlGenerator->generate('edit_redirect_rule', [
                'id' => $redirectRule->getId(),
            ]);
            $this->client->request(Request::METHOD_POST, $url, [
                'redirect_rule' => [
                    '_token' => $this->generateCsrfToken($this->client, 'edit-redirect-rule'),
                    'matchingPattern' => '/other',
                    'decision' => RedirectDecision::BLOCK->value,
                ]
            ]);

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testSuperAdminUsersCanEditRedirectRule(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        $redirectRule = RedirectRuleFactory::createOne([
            'matchingPattern' => '/test',
            'decision' => RedirectDecision::BLOCK,
        ]);
        $initialRedirectRuleCount = RedirectRuleFactory::count();
        $initialUpdateDate = $redirectRule->getUpdated();

        $url = $this->urlGenerator->generate('edit_redirect_rule', [
            'id' => $redirectRule->getId(),
        ]);
        $this->client->request(Request::METHOD_POST, $url, [
            'redirect_rule' => [
                '_token' => $this->generateCsrfToken($this->client, 'edit-redirect-rule'),
                'matchingPattern' => '/other',
                'decision' => RedirectDecision::WARN->value,
            ],
        ]);

        self::assertResponseRedirects();
        self::assertSame($initialRedirectRuleCount, RedirectRuleFactory::count());
        $this->refresh($redirectRule);
        self::assertSame('/other', $redirectRule->getMatchingPattern());
        self::assertSame(RedirectDecision::WARN, $redirectRule->getDecision());
        self::assertNotNull($redirectRule->getCreated());
        self::assertNotEquals($initialUpdateDate, $redirectRule->getUpdated());
    }

    public function testNotSuperAdminUsersCannotDeleteRedirectRule(): void
    {
        $domain = DomainFactory::createOne();
        $user = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $users = [$user, $admin];
        $redirectRule = RedirectRuleFactory::createOne();

        foreach ($users as $testUser) {
            $this->client->loginUser($testUser);

            $url = $this->urlGenerator->generate('delete_redirect_rule', [
                'id' => $redirectRule->getId(),
            ]);
            $this->client->request(Request::METHOD_POST, $url, [
                '_token' => $this->generateCsrfToken($this->client, 'delete-redirect-rule'),
            ]);

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testSuperAdminUsersCannotDeleteRedirectRule(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        $redirectRule = RedirectRuleFactory::createOne();
        $initialRedirectRuleCount = RedirectRuleFactory::count();

        $url = $this->urlGenerator->generate('delete_redirect_rule', [
            'id' => $redirectRule->getId(),
        ]);
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'redirect-rules'),
        ]);

        self::assertResponseRedirects();
        self::assertSame($initialRedirectRuleCount - 1, RedirectRuleFactory::count());
    }
}
