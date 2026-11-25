<?php

namespace App\Service;

use App\Entity\Domain;
use App\Entity\Group;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Repository\GroupRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;

class UserService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $userRepository,
        private GroupRepository $groupRepository,
    ) {
    }

    /**
     * Update user and aliases policy with domain policy or group policy
     * @param User $user
     * @return void
     */
    public function updateUserAndAliasPolicy(User $user): void
    {
        $defaultGroup = $this->groupRepository->getMainUserGroup($user);

        $policy = $defaultGroup ? $defaultGroup->getPolicy() : $user->getDomain()->getPolicy();

        $user->setPolicy($policy);
        $this->em->persist($user);

        $aliases = $user->getAliases();
        foreach ($aliases as $alias) {
            $alias->setPolicy($policy);
            $this->em->persist($alias);
        }
    }

    /**
     * Update domain users policy with domain policy if user is not in a group
     * @param Domain $domain
     * @return void
     */
    public function updateUsersPolicyfromDomain(Domain $domain): void
    {
        $users = $this->userRepository->findBy([
            'domain' => $domain,
        ]);
        foreach ($users as $user) {
            /* @var $user User */
            $group = $this->groupRepository->getMainUserGroup($user);
            if (!$group) {
                $user->setPolicy($domain->getPolicy());
                $this->em->persist($user);
                $this->em->flush();
            }
        }
    }

    /**
     * Update groups and policy for user and its aliases
     */
    public function syncUserAndAliases(User $user): void
    {
        $parentUser = $user->getMainUser();

        if ($user->isAlias()) {
            // In alias case, we update the alias using groups, rules and policy from parent.
            $this->updateGroups($user, $parentUser->getGroups()->toArray());
            $this->updateSenderRules($user, $parentUser->getSenderRules()->toArray());
            $user->setPolicy($parentUser->getPolicy());
            $this->em->persist($user);
        } else {
            // Otherwise it's an original user, so we update all its aliases.
            $originalUserGroups = $parentUser->getGroups()->toArray();
            $originalUserSenderRules = $parentUser->getSenderRules()->toArray();

            $aliases = $parentUser->getAliases();
            foreach ($aliases as $alias) {
                $alias->setPolicy($parentUser->getPolicy());

                $this->updateGroups($alias, $originalUserGroups);
                $this->updateSenderRules($alias, $originalUserSenderRules);

                $this->em->persist($alias);
            }

            $this->updateUserAndAliasPolicy($user);
        }

        $this->em->flush();
    }

    /**
     * @param array<Group> $userGroups
     */
    private function updateGroups(User $user, array $userGroups): void
    {
        $aliasGroups = $user->getGroups()->toArray();

        $groupsToAdd = array_udiff(
            $userGroups,
            $aliasGroups,
            fn(Group $a, Group $b) => $a->getId() <=> $b->getId()
        );

        $groupsToRemove = array_udiff(
            $aliasGroups,
            $userGroups,
            fn(Group $a, Group $b) => $a->getId() <=> $b->getId()
        );

        foreach ($groupsToAdd as $group) {
            $user->addGroup($group);
        }

        foreach ($groupsToRemove as $group) {
            $user->removeGroup($group);
        }
    }

    /**
     * @param array<SenderRule> $userSenderRules
     */
    private function updateSenderRules(User $user, array $userSenderRules): void
    {
        $existingRules = $user->getSenderRules()->toArray();

        $rulesToAdd = array_udiff(
            $userSenderRules,
            $existingRules,
            fn(SenderRule $a, SenderRule $b) => $this->senderRuleKey($a) <=> $this->senderRuleKey($b),
        );

        // Add copies of missing rules.
        foreach ($rulesToAdd as $rule) {
            $newRule = SenderRule::copy($user, $rule);
            $this->em->persist($newRule);
            $user->addSenderRule($newRule);
        }

        $rulesToRemove = array_udiff(
            $existingRules,
            $userSenderRules,
            fn(SenderRule $a, SenderRule $b) => $this->senderRuleKey($a) <=> $this->senderRuleKey($b),
        );

        // Remove the rules that do not exist on parent user.
        foreach ($rulesToRemove as $rule) {
            $this->em->remove($rule);
            // The user is part of the SenderRule identifier, so it must not
            // be unset (as User::removeSenderRule does).
            $user->getSenderRules()->removeElement($rule);
        }
    }

    /**
     * Compute a key to compare SenderRules.
     *
     * User ID is not part of that key, to be able to compare
     * SenderRules between users.
     */
    private function senderRuleKey(SenderRule $rule): string
    {
        return sprintf(
            '%d:%d',
            $rule->getSenderRuleAddress()->getId(),
            $rule->getPriority()
        );
    }
}
