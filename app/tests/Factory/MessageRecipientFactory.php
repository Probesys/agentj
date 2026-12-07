<?php

namespace App\Tests\Factory;

use App\Amavis\MessageStatus;
use App\Entity\MessageRecipient;
use App\Entity\User;
use App\Util\Url;
use DateTimeImmutable;

/**
 * @extends BaseMessageRecipientFactory<MessageRecipient>
 */
final class MessageRecipientFactory extends BaseMessageRecipientFactory
{
    #[\Override]
    public static function class(): string
    {
        return MessageRecipient::class;
    }

    public function amavisRelease(
        ?DateTimeImmutable $amavisReleaseStartedAt = null,
        ?DateTimeImmutable $amavisReleaseEndedAt = null,
    ): self {
        $releaseStart = $amavisReleaseStartedAt ?:
            new DateTimeImmutable()->modify('-1 minutes');
        $releaseEnd = $amavisReleaseEndedAt ?:
            new DateTimeImmutable();

        return $this->with([
            'amavisReleaseStartedAt' => $releaseStart,
            'amavisReleaseEndedAt' => $releaseEnd,
        ]);
    }

    public function from(string $senderEmail): self
    {
        $domainParts = explode('@', $senderEmail);

        $senderAddress = AddressFactory::findOrCreate([
            'domain' => Url::reverseDomainName($domainParts[1]),
            'partitionTag' => 0,
            'email' => $senderEmail,
        ]);

        $mailId = bin2hex(random_bytes(8));

        $message = MessageFactory::new()->create([
            'partitionTag' => 0,
            'mailId' => $mailId,
            'senderAddress' => $senderAddress,
            'subject' => 'test message',
            'fromAddr' => $senderEmail,
            'status' => MessageStatus::UNTREATED,
        ]);

        return $this->with([
            'message' => $message,
            'partitionTag' => $message->getPartitionTag(),
            'mailId' => $message->getMailId(),
            'rseqnum' => 1,
        ]);
    }

    public function to(User $recipient): self
    {
        $recipientAddress = AddressFactory::findOrCreate([
            'domain' => Url::reverseDomainName($recipient->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient->getEmail(),
        ]);

        return $this->with([
            'address' => $recipientAddress,
        ]);
    }

    public function untreated(): self
    {
        return $this->with(['status' => MessageStatus::UNTREATED]);
    }

    public function authorized(): self
    {
        return $this->with(['status' => MessageStatus::AUTHORIZED]);
    }

    public function restored(): self
    {
        return $this->with(['status' => MessageStatus::RESTORED]);
    }

    public function banned(): self
    {
        return $this->with(['status' => MessageStatus::BANNED]);
    }

    public function virus(): self
    {
        return $this->with(['status' => MessageStatus::VIRUS]);
    }

    public function spamLevel(float $level): self
    {
        return $this->with(['bspamLevel' => $level]);
    }
}
