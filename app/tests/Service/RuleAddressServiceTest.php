<?php

namespace App\Tests\Controller;

use App\Service\RuleAddressService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class RuleAddressServiceTest extends WebTestCase
{
    public function testComputePriorityWithCatchall(): void
    {
        $priority = RuleAddressService::computePriority('@.');

        self::assertEquals(0, $priority);
    }

    public function testComputePriorityWithTopLevelDomain(): void
    {
        $priority = RuleAddressService::computePriority('@.fr');

        self::assertEquals(1, $priority);
    }

    public function testComputePriorityWithSecondLevelDomain(): void
    {
        $priority = RuleAddressService::computePriority('@.domain.fr');

        self::assertEquals(2, $priority);
    }

    #[DataProvider('subdomainsProvider')]
    public function testComputePriorityWithAnySubDomain(string $subdomain): void
    {
        $priority = RuleAddressService::computePriority('@' . $subdomain);

        self::assertEquals(3, $priority);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function subdomainsProvider(): iterable
    {
        yield '1 subdomain' => ['.sub.domain.fr'];
        yield '2 subdomains' => ['.sub.sub.domain.fr'];
        yield '3 subdomains' => ['.sub.sub.sub.domain.fr'];
    }

    #[DataProvider('exactHostsProvider')]
    public function testComputePriorityWithExactHost(string $host): void
    {
        $priority = RuleAddressService::computePriority('@' . $host);

        self::assertEquals(5, $priority);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exactHostsProvider(): iterable
    {
        yield 'Domain' => ['domain.fr'];
        yield 'Sub-domain' => ['sub.domain.fr'];
        yield '2 sub-domains' => ['sub.sub.domain.fr'];
    }

    #[DataProvider('usersProvider')]
    public function testComputePriorityWithUser(string $user): void
    {
        $priority = RuleAddressService::computePriority($user);

        self::assertEquals(6, $priority);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usersProvider(): iterable
    {
        yield 'User-only' => ['user'];
        yield 'User and alias' => ['user+alias'];
        yield 'Email' => ['user@domain.fr'];
        yield 'Alias email' => ['user+alias@domain.fr'];
    }
}
