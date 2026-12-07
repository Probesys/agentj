<?php

namespace App\Tests\Factory;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Entity\User;
use App\Util\Url;
use Zenstruck\Foundry\Object\Instantiator;

/**
 * @extends BaseMessageFactory<Message>
 */
final class MessageFactory extends BaseMessageFactory
{
    #[\Override]
    public static function class(): string
    {
        return Message::class;
    }

    /**
     * @param User[] $recipients
     */
    public function between(string $senderEmail, array $recipients): self
    {
        $mailId = bin2hex(random_bytes(8));

        $domainParts = explode('@', $senderEmail);

        $senderAddress = AddressFactory::findOrCreate([
            'domain' => Url::reverseDomainName($domainParts[1]),
            'partitionTag' => 0,
            'email' => $senderEmail,
        ]);

        $message = $this->with([
            'partitionTag' => 0,
            'mailId' => $mailId,
            'senderAddress' => $senderAddress,
            'subject' => 'test message',
            'fromAddr' => $senderEmail,
            'status' => MessageStatus::UNTREATED,
        ]);

        foreach ($recipients as $index => $recipient) {
            MessageRecipientFactory::new()
                ->from($senderEmail)
                ->to($recipient)
                ->untreated()
                ->create();
        }

        return $message;
    }
}
