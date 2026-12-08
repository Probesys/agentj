<?php

namespace App\Tests\Factory;

use App\Entity\Group;
use App\Entity\SenderRule;
use App\Entity\User;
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
            'priority' => SenderRule::PRIORITY_USER,
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this->instantiateWith(function (array $attributes) {
            $rule = new SenderRule(
                $attributes['user'],
                $attributes['senderRuleAddress'],
            );

            $rule->setWbRule($attributes['wb']);
            if ($attributes['type'] !== null) {
                $rule->setType($attributes['type']);
            }
            $rule->setPriority($attributes['priority']);

            return $rule;
        });
    }

    public function allow(User $recipient, string $senderEmail): self
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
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
            'priority' => 6,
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
            'priority' => 6,
            'email' => $senderEmail,
        ]);

        return $this->with([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
    }

    /**
     * @param 'user'|'group'|'groupOverride'|'domain' $type
     */
    public function priority(string $type): self
    {
        $priority = match ($type) {
            'user' => SenderRule::PRIORITY_USER,
            'group' => SenderRule::PRIORITY_GROUP,
            'groupOverride' => SenderRule::PRIORITY_GROUP_OVERRIDE,
            'domain' => SenderRule::PRIORITY_DOMAIN,
        };

        return $this->with([
            'priority' => $priority,
        ]);
    }

    public function withGroup(Group $group): self
    {
        return $this->with([
            'group' => $group,
        ]);
    }
}
