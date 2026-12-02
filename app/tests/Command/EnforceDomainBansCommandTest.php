<?php

namespace App\Tests\Command;

use App\Entity\SenderRule;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class EnforceDomainBansCommandTest extends KernelTestCase
{
    use Factories;
    use FactoryHelper;
    use ResetDatabase;

    public function testDeletesUsersRulesCoveredByDomainBans(): void
    {
        $application = new Application(self::bootKernel());
        $commandTester = new CommandTester($application->find('agentj:enforce-domain-bans'));

        $domain = DomainFactory::createOne();
        $domainUser = UserFactory::findBy(['email' => '@' . $domain->getDomain()])[0];
        $recipient = UserFactory::new()->user($domain)->create();

        $bannedSender = RuleAddressFactory::createOne(['email' => 'scam@banned.example', 'priority' => 7]);
        $bannedDomainSender = RuleAddressFactory::createOne(['email' => 'other@sub.wildcard.example', 'priority' => 7]);
        $friend = RuleAddressFactory::createOne(['email' => 'friend@notbanned.example', 'priority' => 7]);
        $wildcardBan = RuleAddressFactory::createOne(['email' => '@.wildcard.example', 'priority' => 5]);

        foreach ([$bannedSender, $wildcardBan] as $banAddress) {
            SenderRuleFactory::createOne([
                'user' => $domainUser,
                'senderRuleAddress' => $banAddress,
                'wb' => 'block',
                'type' => SenderRule::TYPE_ADMIN,
                'priority' => SenderRule::PRIORITY_USER,
            ]);
        }

        $wbByAddress = [
            'scam@banned.example' => 'accept',
            'other@sub.wildcard.example' => 'block',
            'friend@notbanned.example' => 'accept',
        ];
        foreach ([$bannedSender, $bannedDomainSender, $friend] as $address) {
            SenderRuleFactory::createOne([
                'user' => $recipient,
                'senderRuleAddress' => $address,
                'wb' => $wbByAddress[$address->getEmail()],
                'type' => SenderRule::TYPE_USER,
                'priority' => SenderRule::PRIORITY_USER,
            ]);
        }

        $commandTester->execute(['--dry-run' => true]);
        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 rule(s) would be deleted', $commandTester->getDisplay());
        self::assertSame(' ', $this->fetchWb($recipient->getId(), $bannedSender->getId()));
        self::assertSame('B', $this->fetchWb($recipient->getId(), $bannedDomainSender->getId()));
        self::assertSame(' ', $this->fetchWb($recipient->getId(), $friend->getId()));

        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 rule(s) deleted', $commandTester->getDisplay());
        self::assertFalse($this->fetchWb($recipient->getId(), $bannedSender->getId()));
        self::assertFalse($this->fetchWb($recipient->getId(), $bannedDomainSender->getId()));
        self::assertSame(' ', $this->fetchWb($recipient->getId(), $friend->getId()));
        // The domain bans themselves are kept.
        self::assertSame('B', $this->fetchWb($domainUser->getId(), $bannedSender->getId()));
        self::assertSame('B', $this->fetchWb($domainUser->getId(), $wildcardBan->getId()));
    }

    private function fetchWb(?int $userId, int $senderRuleAddressId): string|false
    {
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        return $connection->fetchOne(
            'SELECT wb FROM wblist WHERE rid = ? AND sid = ?',
            [$userId, $senderRuleAddressId],
        );
    }
}
