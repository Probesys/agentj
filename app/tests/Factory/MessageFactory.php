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
