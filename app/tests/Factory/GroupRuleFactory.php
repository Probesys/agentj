<?php

namespace App\Tests\Factory;

use App\Entity\Group;
use App\Entity\GroupRule;
use App\Service\RuleAddressService;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<GroupRule>
 */
final class GroupRuleFactory extends PersistentObjectFactory
{
    public function __construct()
    {
    }

    #[\Override]
    public static function class(): string
    {
        return GroupRule::class;
    }

    #[\Override]
    protected function defaults(): array|callable
    {
        return [
            'group' => null, // TODO add App\Entity\Group type manually
            'ruleAddress' => null, // TODO add App\Entity\RuleAddress type manually
            'wb' => self::faker()->randomElement([
                'accept',
                'block',
                'allow',
                'enabled',
                'none',
            ]),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this
            ->afterInstantiate(function (GroupRule $groupRule): void {
                $wb = $groupRule->getWb();
                assert(in_array($wb, ['accept', 'allow', 'block', 'enabled', 'none'], true));
                $groupRule->setWbRule($wb);
            })
        ;
    }

    public function allow(Group $group, string $senderEmail): static
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($senderEmail),
            'email' => $senderEmail,
        ]);

        foreach ($group->getUsers() as $user) {
            SenderRuleFactory::new()
                ->allow($user, $senderEmail)
                ->withGroup($group)
                ->create();
        }

        return $this->with([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
    }

    public function accept(Group $group, string $senderEmail): static
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($senderEmail),
            'email' => $senderEmail,
        ]);

        foreach ($group->getUsers() as $user) {
            SenderRuleFactory::new()
                ->accept($user, $senderEmail)
                ->withGroup($group)
                ->create();
        }

        return $this->with([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
    }

    public function block(Group $group, string $senderEmail): static
    {
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => RuleAddressService::computePriority($senderEmail),
            'email' => $senderEmail,
        ]);

        foreach ($group->getUsers() as $user) {
            SenderRuleFactory::new()
                ->block($user, $senderEmail)
                ->withGroup($group)
                ->create();
        }

        return $this->with([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
    }
}
