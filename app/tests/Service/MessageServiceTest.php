<?php

namespace App\Tests\Service;

use App\Amavis\MessageStatus;
use App\Entity\SenderRule;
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

class MessageServiceTest extends KernelTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;

    private MessageService $messageService;

    #[Before]
    public function setupService(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->messageService = $container->get(MessageService::class);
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

    public function testReprocessMessagesForUserWhenUserAllowsSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->spam(12)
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
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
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

    public function testReprocessMessagesForUserWhenUserAcceptsSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(12)
            ->create();
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->spam(2)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserDoesNotAcceptSenderSpam(): void
    {
        $domain = DomainFactory::new()
            ->withAuthorizedSendersSpamLevel(2)
            ->create();
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->spam(12)
            ->create();
        SenderRuleFactory::new()
            ->accept($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserAcceptsSenderVirus(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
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

    public function testReprocessMessagesForUserWhenMessageIsSentToAliases(): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $alias = UserFactory::new()->alias($user)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($alias)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();
        SenderRuleFactory::new()
            ->allow($alias, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenGroupRuleApplies(): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
            'users' => [$user],
        ]);
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        GroupRuleFactory::new()
            ->allow($group, $senderEmail)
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
            'users' => [$user],
        ]);
        $senderEmail = 'alix@example.com';
        // Create a MessageRecipient blocked by a User's SenderRule
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->banned()
            ->create();
        GroupRuleFactory::new()
            ->allow($group, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenGroupRuleDoesNotOverrideUserSenderRule(): void
    {
        $domain = DomainFactory::new()->create();
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
            'overrideUser' => false,
            'users' => [$user],
        ]);
        $senderEmail = 'alix@example.com';
        // Create a MessageRecipient blocked by a User's SenderRule
        SenderRuleFactory::new()
            ->block($user, $senderEmail)
            ->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->banned()
            ->create();
        GroupRuleFactory::new()
            ->allow($group, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenDomainRuleApplies(): void
    {
        $domain = DomainFactory::new()->create();
        $domainUser = UserFactory::repository()->findDomainUser($domain->getDomain());
        $user = UserFactory::new()->user($domain)->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($domainUser, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForUserWhenFromAddrIsFullAddress(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $fromAddress = "Alix <{$senderEmail}>";
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail, $fromAddress)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $fromAddress);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenFromAddrIsInvalidOrEmpty(): void
    {
        $user = UserFactory::new()->user()->create();
        $senderEmail1 = 'alix@example.com';
        $senderEmail2 = 'charlie@example.com';
        $fromAddress = 'invalid-address';
        $messageRecipient1 = MessageRecipientFactory::new()
            ->from($senderEmail1, $fromAddress)
            ->to($user)
            ->untreated()
            ->create();
        $messageRecipient2 = MessageRecipientFactory::new()
            ->from($senderEmail2, $fromAddress)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail1)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $fromAddress);

        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
    }

    public function testReprocessMessagesForGroupsAppliesRulesForUsersOfTheGroup(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user1 = UserFactory::new()->user($domain)->create();
        $user2 = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
            'users' => [$user1],
        ]);
        $message = MessageFactory::new()
            ->from($senderEmail)
            ->untreated()
            ->create();
        $user1MessageRecipient = MessageRecipientFactory::new()
            ->to($user1)
            ->untreated()
            ->create([
                'message' => $message,
                'rseqnum' => 1,
            ]);
        $user2MessageRecipient = MessageRecipientFactory::new()
            ->to($user2)
            ->untreated()
            ->create([
                'message' => $message,
                'rseqnum' => 2,
            ]);
        GroupRuleFactory::new()
            ->allow($group, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($user1MessageRecipient);
        $this->refresh($user2MessageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $user1MessageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $user2MessageRecipient->getStatus());
    }

    public function testReprocessMessagesForGroupsDoesNotApplyRulesIfGroupIsNotActive(): void
    {
        $domain = DomainFactory::new()->create();
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::new()->create([
            'domain' => $domain,
            'users' => [$user],
            'active' => false,
        ]);
        $messageRecipient = MessageRecipientFactory::new()
            ->to($user)
            ->from($senderEmail)
            ->untreated()
            ->create();
        GroupRuleFactory::new()
            ->allow($group, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForGroups([$group->getId()]);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainAppliesRulesForUsersOfTheDomain(): void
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
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testReprocessMessagesForDomainDoesNotApplyRulesIfDomainIsNotActive(): void
    {
        $domain = DomainFactory::new()->create([
            'active' => false,
        ]);
        $senderEmail = 'alix@example.com';
        $user = UserFactory::new()->user($domain)->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->from($senderEmail)
            ->to($user)
            ->untreated()
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForDomain($domain, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }
}
