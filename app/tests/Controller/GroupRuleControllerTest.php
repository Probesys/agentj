<?php

namespace App\Tests\Controller;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Entity\SenderRule;
use App\Tests\Factory\AddressFactory;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\GroupFactory;
use App\Tests\Factory\GroupRuleFactory;
use App\Tests\Factory\MessageFactory;
use App\Tests\Factory\MessageRecipientFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use App\Tests\SessionHelper;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class GroupRuleControllerTest extends WebTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;
    use SessionHelper;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
    }

    public function testCreateGroupRuleShouldApplyOnPendingMessages(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user()->create();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $group1 = GroupFactory::createOne([
            'domain' => $domain,
            'priority' => 10,
            'users' => [$recipient1],
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create();
        $group2 = GroupFactory::createOne([
            'domain' => $domain,
            'priority' => 1,
            'users' => [$recipient2],
        ]);
        $message = MessageFactory::new()
            ->from($sender->getEmail())
            ->untreated()
            ->create();
        $messageRecipient1 = MessageRecipientFactory::new()
            ->to($recipient1)
            ->untreated()
            ->create([
                'message' => $message,
                'rseqnum' => 1,
            ]);
        $messageRecipient2 = MessageRecipientFactory::new()
            ->to($recipient2)
            ->untreated()
            ->create([
                'message' => $message,
                'rseqnum' => 2,
            ]);
        $initialGroupRulesCount = GroupRuleFactory::count();

        $token = $this->generateCsrfToken($this->client, 'group-sender-rule-create');
        $payload = [
            "group_rule" => [
                "email" => $sender->getEmail(),
                "wbRule" => "block",
                "_token" => $token,
            ],
        ];
        $url = '/groups/' . $group1->getId() . '/rules/new';
        $this->client->request('POST', $url, $payload);

        self::assertSame($initialGroupRulesCount + 1, GroupRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::BANNED, $message->getStatus());
        // MessageRecipient of User member of Group 1 banned
        self::assertSame(MessageStatus::BANNED, $messageRecipient1->getStatus());
        // MessageRecipient of User member of Group 2 untouched
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'email' => $sender->getEmail(),
        ]);
        SenderRuleFactory::assert()->exists([
            'user' => $recipient1,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'B',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group1->getPriority(),
        ]);
    }

    public function testUpdateGroupRuleShouldApplyOnPendingMessages(): void
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user()->create();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $group1 = GroupFactory::createOne([
            'domain' => $domain,
            'priority' => 10,
            'users' => [$recipient1],
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create();
        $group2 = GroupFactory::createOne([
            'domain' => $domain,
            'priority' => 1,
            'users' => [$recipient2],
        ]);
        // Create initial state with a GroupRule that ban $sender as sender for group1.
        // Also set status to MessageRecipient accordingly.
        $groupRule = GroupRuleFactory::new()
            ->block($group1, $sender->getEmail())
            ->create();
        $message = MessageFactory::new()
            ->from($sender->getEmail())
            ->untreated()
            ->create();
        $messageRecipient1 = MessageRecipientFactory::new()
            ->to($recipient1)
            ->banned()
            ->create([
                'message' => $message,
                'rseqnum' => 1,
            ]);
        $messageRecipient2 = MessageRecipientFactory::new()
            ->to($recipient2)
            ->banned()
            ->create([
                'message' => $message,
                'rseqnum' => 2,
            ]);

        $initialGroupRulesCount = GroupRuleFactory::count();

        $token = $this->generateCsrfToken($this->client, 'group-sender-rule-edit');
        $payload = [
            "group_rule" => [
                "email" => $sender->getEmail(),
                "wbRule" => "allow",
                "_token" => $token,
            ],
        ];
        $url = "/groups/{$group1->getId()}/rules/{$groupRule->getRuleAddress()->getId()}/edit";
        $this->client->request('POST', $url, $payload);

        self::assertSame($initialGroupRulesCount, GroupRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        // MessageRecipient of User member of Group 1 was banned, but updated to authorized
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient1->getStatus());
        // MessageRecipient of User member of Group 2 untouched
        self::assertSame(MessageStatus::BANNED, $messageRecipient2->getStatus());
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'email' => $sender->getEmail(),
        ]);
        SenderRuleFactory::assert()->exists([
            'user' => $recipient1,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'W',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group1->getPriority(),
        ]);
    }
}
