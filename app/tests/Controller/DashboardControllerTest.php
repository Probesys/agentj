<?php

namespace App\Tests\Controller;

use App\Tests\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class DashboardControllerTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
    }

    public function testUserShouldNotSeeRedirectionStats(): void
    {
        $user = UserFactory::new()->user()->create();
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#protected-link-stats-by-decision');
    }

    public function testAdminShouldSeeRedirectionStats(): void
    {
        $admin = UserFactory::new()->admin()->create();
        $this->client->loginUser($admin);

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#protected-link-stats-by-decision');
    }
}
