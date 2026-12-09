<?php

namespace App\Tests\Factory;

use App\Amavis\MessageStatus;
use App\Entity\MessageRecipient;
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
    ): static {
        $releaseStart = $amavisReleaseStartedAt ?:
            new DateTimeImmutable()->modify('-1 minutes');
        $releaseEnd = $amavisReleaseEndedAt ?:
            new DateTimeImmutable();

        return $this->with([
            'amavisReleaseStartedAt' => $releaseStart,
            'amavisReleaseEndedAt' => $releaseEnd,
        ]);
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

    public function spamLevel(float $level): static
    {
        return $this->with(['bspamLevel' => $level]);
    }
}
