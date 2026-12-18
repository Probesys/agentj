<?php

namespace App\Tests\Controller;

use App\Tests\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class DefaultControllerTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;
    private RouterInterface $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->router = $this->client->getContainer()->get(RouterInterface::class);
    }

    public function testUserShouldNotSeeRedirectRules(): void
    {
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
        $user = UserFactory::new()->user()->create();
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $this->assertRedirectRulesVisible(isVisible: false);
    }

    public function testAdminShouldNotSeeRedirectRules(): void
    {
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
        $admin = UserFactory::new()->admin()->create();
        $this->client->loginUser($admin);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $this->assertRedirectRulesVisible(isVisible: false);
    }

    public function testSuperAdminShouldNotSeeRedirectRulesMenuWhenDisabled(): void
    {
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'false');
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $this->assertRedirectRulesVisible(isVisible: false);
    }

    public function testSuperAdminShouldSeeRedirectRulesMenuWhenEnabled(): void
    {
        $this->setEnvVar('FEATURE_FLAG_LINK_PROTECTION', 'true');
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $this->assertRedirectRulesVisible(isVisible: true);
    }

    private function setEnvVar(string $name, string $value): void
    {
        self::ensureKernelShutdown();

        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv("{$name}={$value}");

        $this->client = static::createClient();
    }

    private function assertRedirectRulesVisible(bool $isVisible): void
    {
        $url = $this->router->generate('list_redirect_rules');
        $isVisible ?
            self::assertSelectorExists('a[href="' . $url . '"]') :
            self::assertSelectorNotExists('a[href="' . $url . '"]');
    }
}
