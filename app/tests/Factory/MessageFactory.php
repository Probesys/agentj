<?php

namespace App\Tests\Factory;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Entity\User;
use App\Util\Url;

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
    public function between(string $senderEmail, array $recipients): static
    {
        $mailId = bin2hex(random_bytes(8));
        $partitionTag = 0;

        $domainParts = explode('@', $senderEmail);

        $senderAddress = AddressFactory::findOrCreate([
            'domain' => Url::reverseDomainName($domainParts[1]),
            'partitionTag' => $partitionTag,
            'email' => $senderEmail,
        ]);

        $message = $this->with([
            'partitionTag' => $partitionTag,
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
                ->reuse($message)
                ->create([
                    // 'partitionTag' => $partitionTag,
                    // 'mailId' => $mailId,
                    'rseqnum' => $index,
                ]);
        }

        return $message;
    }

    public function untreated(): static
    {
        return $this->with(['status' => MessageStatus::UNTREATED]);
    }

    public function authorized(): static
    {
        return $this->with(['status' => MessageStatus::AUTHORIZED]);
    }

    public function restored(): static
    {
        return $this->with(['status' => MessageStatus::RESTORED]);
    }

    public function banned(): static
    {
        return $this->with(['status' => MessageStatus::BANNED]);
    }

    public function virus(): static
    {
        return $this->with(['status' => MessageStatus::VIRUS]);
    }
}
