<?php

namespace App\Tests\Service;

use App\Amavis\MessageStatus;
use App\Entity\SenderRule;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Service\GroupService;
use App\Service\MessageService;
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
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
- user allow sender
- user allow sender, message is virus
- user allow sender, not same sender (TODO: how is it possible?)
- user accept sender, message is no spam
- user accept sender, message is spam
- user accept sender, message is virus
- user block sender
- user block sender with already authorized/restored message
- user block sender, message is virus
- user block sender, not same sender (TODO: how is it possible?)
- user doesn't know sender (TODO: not sure)
- sender complex fromAddr
- group rule override user rule
*/

class MessageServiceTest extends KernelTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;

    private MessageService $messageService;
    private GroupService $groupService;

    #[Before]
    public function setupService(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->messageService = $container->get(MessageService::class);
        $this->groupService = $container->get(GroupService::class);
    }

    public function testReprocessMessagesForUserWhenUserAllowsSender(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserAllowsSenderVirus(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenUserAcceptsSender(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(-1.2)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserAcceptsSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(12)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserAcceptsSenderVirus(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->virus()
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenUserBlocksSender(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserBlocksSenderForAlreadyRestoredMessage(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->restored()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        // Message has already been released, so it cannot be blocked anymore.
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserBlocksSenderForAlreadyAuthorizedMessage(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->authorized()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        // Message has already been released, so it cannot be blocked anymore.
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserBlocksSenderVirus(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenDoesNotKnowSender(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, 'other@example.com');

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    #[DataProvider('addressesProvider')]
    public function testReprocessMessagesForUserWhenUserAcceptsSenderExtraAddressCases(string $senderEmail): void
    {
        $user = UserFactory::new()->user()->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenGroupRuleOverridesUserSenderRule(): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
            'overrideUser' => true,
        ]);
        $user->addGroup($group);
        $senderEmail = 'alix@example.com';
        // Create a MessageRecipient blocked by a User's SenderRule
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->banned()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();
        // Create a new GroupRule that overrides users' rules
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('groupOverride')
            ->withGroup($group)
            ->create();
        $this->groupService->updateSenderRules();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToAllowSender(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user1 = UserFactory::new()->user($domain)->create();
        $user2 = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user1);
        $this->save($group);
        $message = MessageFactory::new()
            ->from($senderEmail)
            ->untreated()
            ->create();
        $user1MessageRecipient = MessageRecipientFactory::new()
            ->reuse($message)
            ->to($user1)
            ->untreated()
            ->create([
                'mailId' => $message->getMailId(),
                'rseqnum' => 1,
            ]);
        $user2MessageRecipient = MessageRecipientFactory::new()
            ->reuse($message)
            ->to($user2)
            ->untreated()
            ->create([
                'mailId' => $message->getMailId(),
                'rseqnum' => 2,
            ]);
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->allow($user1, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($user1MessageRecipient);
        $this->refresh($user2MessageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $user1MessageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $user2MessageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToAllowSenderVirus(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $user->addGroup($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToAcceptSender(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(-1.2)
            ->create();
        // Create a new GroupRule
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        // It's also mapped into a SenderRule for each group's member
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToAcceptSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(12)
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToAcceptSenderVirus(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToBlockSender(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToBlockSenderForAlreadyRestoredMessage(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->restored()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToBlockSenderForAlreadyAuthorizedMessage(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->authorized()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupWhenAddGroupRuleToBlockSenderVirus(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    #[DataProvider('addressesProvider')]
    public function testReprocessMessagesForGroupWhenAddGroupRuleToAcceptExtraAddressCases(string $senderEmail): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new GroupRule
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForGroupWhenUserRuleAlreadyExists(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new SenderRule (user priority)
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create([
                'priority' => SenderRule::PRIORITY_USER,
            ]);
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $senderEmail,
        ]);
        // Create a new GroupRule (synched into SenderRule group priority)
        GroupRuleFactory::new()->create([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        // It's also mapped into a SenderRule for each group's member
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('group')
            ->withGroup($group)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        // User priority prevails, so the status is updated accordingly
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToAllowSender(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToAcceptSender(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(-1.2)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToAcceptSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->spamLevel(12)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToAcceptSenderVirus(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToBlockSender(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToBlockSenderForAlreadyRestoredMessage(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->restored()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToBlockSenderForAlreadyAuthorizedMessage(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->authorized()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainWhenAddDomainRuleToBlockSenderVirus(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->virus()
            ->create();
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::VIRUS, $messageRecipient->getStatus());
    }

    #[DataProvider('addressesProvider')]
    public function testReprocessMessagesForDomainWhenAddDomainRuleToAcceptExtraAddressCases(string $senderEmail): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->priority('domain')
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForDomainWhenUserRuleAlreadyExists(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new SenderRule (user priority)
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('user');
        // Create a new SenderRule (domain priority)
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain');

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        // User priority prevails, so reprocessMessagesForDomain did not update status
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForDomainWhenGroupRuleAlreadyExists(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new SenderRule (user priority)
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('group');
        // Create a new SenderRule (domain priority)
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain');

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        // Group priority prevails, so reprocessMessagesForDomain did not update status
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForDomainWhenGroupRuleOverrideAlreadyExists(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
        ]);
        $group->addUser($user);
        $this->save($group);
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        // Create a new SenderRule (user priority)
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->priority('groupOverride');
        // Create a new SenderRule (domain priority)
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->priority('domain');

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        // Group override priority prevails, so reprocessMessagesForDomain did not update status
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function addressesProvider(): array
    {
        return [
            'basic' => ['john@example.com'],
            // TODO: Above cases are not yet handled (see: getApplicableSenderRule)
            // 'fromAddr' => ['John Doe <john@example.com>'],
            // 'comments' => ['test(comment1)(comment2)@example.com'],
            // 'nested comments' => ['test@example.com (comment with (nested) parents)'],
        ];
    }
}
