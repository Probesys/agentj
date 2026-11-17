<?php

namespace App\Tests\Factory;

use App\Entity\BaseMessage;
use App\Util\Email;
use App\Util\Url;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @template T of BaseMessage
 * @extends PersistentObjectFactory<T>
 */
abstract class BaseMessageFactory extends PersistentObjectFactory
{
    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'partitionTag' => 0,
            'mailId' => self::faker()->sha1(),
            'secretId' => self::faker()->sha1(),
            'amId' => self::faker()->text(20),
            'host' => self::faker()->text(255),
            'quarType' => 'Q',
            'quarLoc' => self::faker()->sha1(),
            'sendCaptcha' => self::faker()->unixTime('now'),
            'size' => self::faker()->randomNumber(),
            'timeIso' => self::faker()
                ->dateTime('now', 'UTC')
                ->format('Ymd\THis\Z'),
            'timeNum' => self::faker()->unixTime('now'),
            'validateCaptcha' => self::faker()->randomNumber(),
            'isMlist' => null,
        ];
    }

    public function from(string $senderEmail, ?string $fromAddress = null): static
    {
        $domainName = Email::extractDomain($senderEmail);

        if ($fromAddress === null) {
            $fromAddress = $senderEmail;
        }

        $senderAddress = AddressFactory::findOrCreate([
            'domain' => Url::reverseDomainName($domainName),
            'partitionTag' => 0,
            'email' => $senderEmail,
        ]);

        return $this->with([
            'senderAddress' => $senderAddress,
            'fromAddr' => $fromAddress,
        ]);
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this->instantiateWith(
            Instantiator::withConstructor()->alwaysForce(),
        );
    }
}
