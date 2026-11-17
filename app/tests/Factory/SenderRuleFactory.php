<?php

namespace App\Tests\Factory;

use App\Entity\Group;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Service\RuleAddressService;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<SenderRule>
 */
final class SenderRuleFactory extends PersistentObjectFactory
{
    public function __construct()
    {
    }

    #[\Override]
    public static function class(): string
    {
        return SenderRule::class;
    }

    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'user' => UserFactory::new(),
            'senderRuleAddress' => RuleAddressFactory::new(),
            'wb' => self::faker()->randomElement([
                'accept',
                'block',
                'allow',
                'enabled',
                'none',
            ]),
            'type' => null,
            'priority' => null,
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this
            ->instantiateWith(function (array $attributes) {
                $rule = new SenderRule(
                    $attributes['user'],
                    $attributes['senderRuleAddress'],
                );

                $rule->setWbRule($attributes['wb']);
                if ($attributes['type'] !== null) {
                    $rule->setType($attributes['type']);
                }

                if ($attributes['priority'] !== null) {
                    $rule->setPriority($attributes['priority']);
                }

                $rule->setGroup($attributes['group'] ?? null);

                return $rule;
            })
            ->afterInstantiate(function (SenderRule $senderRule): void {
                if ($senderRule->getPriority() === null) {
                    $senderRule->computePriority();
                }
            });
    }

    public function allow(User $recipient, string $senderEmail): self
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($recipient->getEmail()),
            'email' => $senderEmail,
        ]);

        return $this->with([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
    }

    public function accept(User $recipient, string $senderEmail): self
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($recipient->getEmail()),
            'email' => $senderEmail,
        ]);

        return $this->with([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
    }

    public function block(User $recipient, string $senderEmail): self
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($recipient->getEmail()),
            'email' => $senderEmail,
        ]);

        return $this->with([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
    }

    public function withGroup(Group $group): self
    {
        return $this->with([
            'group' => $group,
        ]);
    }
}
