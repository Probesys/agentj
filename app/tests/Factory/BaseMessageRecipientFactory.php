<?php

namespace App\Tests\Factory;

use App\Amavis\MessageStatus;
use App\Entity\BaseMessageRecipient;
use App\Entity\User;
use App\Util\Url;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @template T of BaseMessageRecipient
 * @extends PersistentObjectFactory<T>
 */
abstract class BaseMessageRecipientFactory extends PersistentObjectFactory
{
    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'partitionTag' => 0,
            'bspamLevel' => -1.2,
            'content' => self::faker()->randomElement([
                'V','B','U','S','Y','M','H','O','T','C',
            ]),
            'ds' => self::faker()->randomElement([
                'P','R','B','D','T',
            ]),
            'isLocal' => self::faker()->randomElement([
                ' ', 'Y', 'N',
            ]),
            'rs' => ' ',
            'sendCaptcha' => self::faker()->randomElement([0, self::faker()->unixTime()]),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this->instantiateWith(
            Instantiator::withConstructor()->alwaysForce(
                'partitionTag',
                'mailId',
                'rseqnum',
                'address'
            ),
        );
    }

    public function from(string $senderEmail, ?string $fromAddress = null): static
    {
        $message = MessageFactory::new()
            ->from($senderEmail, $fromAddress)
            ->create();

        return $this->with([
            'message' => $message,
            'rseqnum' => 1,
        ]);
    }

    public function to(User $recipient): static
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
}
