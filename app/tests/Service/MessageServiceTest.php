<?php

namespace App\Tests\Service;

use App\Amavis\MessageStatus;
use App\Service\MessageService;
use App\Tests\Factory\MessageRecipientFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
- user allow sender
- user allow sender, message is virus
- user allow sender, not same sender
- user accept sender, message is no spam
- user accept sender, message is spam
- user accept sender, message is virus
- user block sender
- user block sender with already authorized/restored message
- user block sender, message is virus
- user block sender, not same sender
- user doesn't know sender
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

    #[Before]
    public function setupService(): void
    {
        $container = static::getContainer();
        $this->messageService = $container->get(MessageService::class);
    }

    public function testReprocessMessagesForUserWhenUserAllowsSender(): void
    {
        self::bootKernel();

        $user = UserFactory::new()->user()->create();
        $senderEmail = 'alix@example.com';
        $messageRecipient = MessageRecipientFactory::new()
            ->untreated($senderEmail, [$user])
            ->create();
        SenderRuleFactory::new()
            ->allow($user, $senderEmail)
            ->create();

        $this->messageService->reprocessMessagesForUser($user, $senderEmail);

        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }
}
