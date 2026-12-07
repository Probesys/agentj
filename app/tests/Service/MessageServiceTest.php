<?php

namespace App\Tests\Service;

use App\Amavis\MessageStatus;
use App\Service\GroupService;
use App\Service\MessageService;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\GroupFactory;
use App\Tests\Factory\GroupRuleFactory;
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
        $domain = DomainFactory::new()->create([
            'authorizedSendersSpamLevel' => 2.0,
        ]);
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
        $domain = DomainFactory::new()->create([
            'authorizedSendersSpamLevel' => 2.0,
        ]);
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
        // FIXME: status is not updated.
        // reprocessMessagesForUser called banMessagesForRecipient but the status seams not to be persisted.
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
    }

    public function testDoNotReprocessMessagesForUserWhenUserBlocksAlreadyRestoredSender(): void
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

    public function testDoNotReprocessMessagesForUserWhenUserBlocksAlreadyAuthorizedSender(): void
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

    /**
     * @return array<string, array<int, string>>
     */
    public static function addressesProvider(): array
    {
        return [
            'basic' => ['john@example.com'],
            // TODO: Above cases not yet handled
            // 'fromAddr' => ['John Doe <john@example.com>'],
            // 'comments' => ['test(comment1)(comment2)@example.com'],
            // 'nested comments' => ['test@example.com (comment with (nested) parents)'],
        ];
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
        $this->groupService->updateSenderRules();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }
}
