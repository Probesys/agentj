<?php

namespace App\Command;

use App\Entity\Domain;
use App\Entity\Group;
use App\Entity\LdapConnector;
use App\Entity\User as User;
use App\Service\GroupService;
use App\Service\LdapService;
use App\Service\RuleAddressService;
use App\Service\UserService;
use App\Util\Email;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\ConnectionException;
use Symfony\Component\Ldap\Exception\LdapException;
use Symfony\Component\Ldap\Exception\NotBoundException;
use Symfony\Component\Ldap\Ldap;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'agentj:import-ldap',
    description: 'import users from LDAP',
)]
class LdapImportCommand extends Command
{
    private ?LdapConnector $connector = null;
    private Ldap $ldap;
    private SymfonyStyle $io;
    private int $nbUserUpdated;
    private int $nbUserCreated;
    private int $nbAliasCreated;

    /** @var array<int, true> */
    private array $newUserIds = [];

    public function __construct(
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
        private LdapService $ldapService,
        private UserService $userService,
        private GroupService $groupService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('connectorId', InputArgument::REQUIRED, 'Connector from which import users');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->nbUserUpdated = 0;
        $this->nbUserCreated = 0;
        $this->nbAliasCreated = 0;
        $this->newUserIds = [];

        $this->io = new SymfonyStyle($input, $output);
        $connectorId = $input->getArgument('connectorId');
        $this->io->writeln(sprintf('Starting LDAP import for connector %d.', $connectorId));

        // Keep the LDAP configuration read at the start even when the managed connector is reloaded.
        $configuration = $this->em->getRepository(LdapConnector::class)->find($connectorId);
        $this->connector = $configuration;
        if (!$configuration) {
            $this->io->getErrorStyle()->error('Connector not found');
            return Command::FAILURE;
        }

        if ($this->connector->isImportOngoing()) {
            $this->io->getErrorStyle()->error('An import is already running for this connector.');
            return Command::FAILURE;
        }

        $this->io->writeln('Saving the import marker.');
        $this->connector->startImport();
        $this->em->persist($this->connector);
        $this->em->flush();

        $this->io->writeln('Connecting to LDAP.');
        try {
            $this->ldap = $this->ldapService->bind($this->connector);
        } catch (ConnectionException $exception) {
            $this->handleError('Could not connect to LDAP.', $exception->getMessage());
            return Command::FAILURE;
        }

        $usersResult = [];
        try {
            $usersResult = $this->importUsers($configuration);
        } catch (Exception $e) {
            $summary = $this->connector === null ? 'Could not reload the LDAP connector.' : 'LDAP user import failed.';
            $this->handleError($summary, $e->getMessage(), $configuration);
            return Command::FAILURE;
        }

        $groupsResult = [];
        if ($configuration->isSynchronizeGroup()) {
            try {
                $groupsResult = $this->importGroups($configuration);
            } catch (Exception $e) {
                $this->handleError('LDAP group import failed.', $e->getMessage());
                return Command::FAILURE;
            }
        }

        $this->io->writeln('Rebuilding group sender rules.');
        $this->groupService->updateSenderRules();

        $this->connector->finishImportWithSuccess([
            'users' => $usersResult,
            'groups' => $groupsResult,
        ]);
        $this->em->persist($this->connector);
        $this->em->flush();
        $this->io->writeln('LDAP import completed.');

        return Command::SUCCESS;
    }

    /**
     * @return array<string, int>
     *
     * @throws NotBoundException
     * @throws LdapException
     */
    private function importUsers(LdapConnector $configuration): array
    {
        $mailAttribute = $configuration->getLdapEmailField();
        $aliasAttribute = $configuration->getLdapAliasField();
        $sharedWithAttribute = $configuration->getLdapSharedWithField();

        if ($ldapQuery = $configuration->getLdapUserFilter()) {
            $this->io->writeln('Searching for LDAP users.');
            $query = $this->ldap->query($configuration->getLdapBaseDN(), $ldapQuery);

            $results = $query->execute();
            $results = $this->ldapService->filterUserResultOnDomain($results, $configuration);
            $total = count($results);
            $this->io->writeln(sprintf('LDAP user entries to process: %d.', $total));
            $targetGroupIds = $configuration->getTargetGroups()
                ->map(static fn (Group $group) => $group->getId())
                ->toArray();
            $connectorId = $configuration->getId();

            $entryNumber = 0;
            foreach ($results as $entry) {
                if (++$entryNumber % 100 === 0) {
                    $this->io->writeln(sprintf('Processing LDAP user entry %d/%d.', $entryNumber, $total));
                }

                $listEmails = $entry->getAttribute($mailAttribute) ?? [];

                if (count($listEmails) === 0) {
                    continue;
                }

                // We consider that the first email of the list is the main email of the user.
                $emailAddress = $listEmails[0];

                $listAliases = [];
                if ($aliasAttribute) {
                    $listAliases = $entry->getAttribute($aliasAttribute) ?? [];
                }

                $user = $this->findOrCreateUser($emailAddress, $configuration, $listAliases);

                if (!$user) {
                    continue;
                }

                $this->updateUserFromLdap($user, $entry, $emailAddress, $configuration->getLdapRealNameField());

                $this->em->persist($user);

                $listAliases = array_merge($listAliases, $listEmails);
                $listAliases = array_unique($listAliases);

                foreach ($listAliases as $aliasEmail) {
                    $this->createAlias($user, $aliasEmail);
                }

                if ($sharedWithAttribute) {
                    $listSharedWith = $entry->getAttribute($sharedWithAttribute) ?? [];
                    $listSharedWith = array_reduce($listSharedWith, function ($carry, $item) {
                        $emails = array_map('trim', explode(',', $item));
                        return array_merge($carry, $emails);
                    }, []);

                    foreach ($listSharedWith as $sharedWithEmail) {
                        $sharedUser = $this->findOrCreateUser($sharedWithEmail, $configuration);

                        if ($sharedUser) {
                            $sharedUser->addOwnedSharedBox($user);
                        }
                    }
                }

                $this->assignTargetGroupsToUser($user, $targetGroupIds);

                $this->userService->syncUserAndAliases($user);

                // The user and aliases have been flushed; keep their rules out of subsequent flushes.
                $this->connector = null;
                $this->em->clear();
                $this->connector = $this->em->find(LdapConnector::class, $connectorId);
                if (!$this->connector) {
                    throw new RuntimeException('Connector no longer exists');
                }
            }
        }

        $result = [
            'nb_users_created' => $this->nbUserCreated,
            'nb_users_updated' => $this->nbUserUpdated,
            'nb_aliases_created' => $this->nbAliasCreated,
        ];

        $this->io->writeln($this->translator->trans('Message.Connector.resultImportUsers', $result));

        $this->em->flush();

        return $result;
    }

    private function updateUserFromLdap(
        User $user,
        Entry $entry,
        string $emailAddress,
        ?string $realNameAttribute,
    ): void {
        $attribute = $entry->getAttribute($realNameAttribute);
        $fullname = $attribute ? $attribute[0] : null;

        $user->setLdapDN($entry->getDN());
        $user->setUid($entry->getAttribute('uid')[0]);
        $user->setFullname($fullname);
        $user->setUsername($emailAddress);

        if (!isset($this->newUserIds[$user->getId()])) {
            $this->nbUserUpdated++;
        }
    }

    /**
     * @param array<int, string> $aliases
     */
    private function findOrCreateUser(
        string $emailAddress,
        LdapConnector $configuration,
        array $aliases = [],
    ): ?User {
        if (!Email::validate($emailAddress)) {
            return null;
        }

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $emailAddress]);

        if ($user) {
            return $user;
        }

        // Verify and recover the email domain
        $domainName = Email::extractDomain($emailAddress);

        if (!$domainName) {
            return null;
        }

        $domain = $this->em->getRepository(Domain::class)->findOneByDomain($domainName);

        // If the domain does not exist in AgentJ, ignore the user.
        if (!$domain) {
            return null;
        }

        if (count($aliases) > 0) {
            $parentCandidates = $this->em->getRepository(User::class)->findBy([
                'email' => $aliases,
            ]);

            if (count($parentCandidates) > 0) {
                // Compute if at least one linked user is a regular user (not alias).
                $atLeastOneOriginalUser = array_any($parentCandidates, function (User $parent) {
                    return $parent->getOriginalUser() === null;
                });

                // If all parents are aliases, do not create user.
                if (!$atLeastOneOriginalUser) {
                    $this->io->getErrorStyle()->warning('Cannot create an alias linked only to aliases.');
                    return null;
                }
            }
        }

        $user = new User();
        $user->setPolicy($domain->getPolicy());
        $user->setOriginConnector($this->connector);
        $user->setEmail($emailAddress);
        $user->setDomain($domain);
        $user->setPriority(RuleAddressService::computePriority($emailAddress));
        $user->setRoles('["ROLE_USER"]');
        $user->setHumanAuthenticationEnabled($configuration->isLdapHumanAuthenticationEnabled());
        $user->setReport($configuration->isLdapReport());
        $this->em->persist($user);
        $this->em->flush();
        $this->nbUserCreated++;
        $this->newUserIds[(int) $user->getId()] = true;

        return $user;
    }

    private function createAlias(User $user, string $aliasEmail): void
    {
        // It's not possible to create alias of alias
        if ($user->isAlias()) {
            return;
        }

        if (!Email::validate($aliasEmail)) {
            return;
        }

        // Make sure to not mark the base user as an alias of himself
        if ($aliasEmail === $user->getEmail()) {
            return;
        }

        // Alias domain verification
        $domainName = Email::extractDomain($aliasEmail);

        if (!$domainName) {
            return;
        }

        $domain = $this->em->getRepository(Domain::class)->findOneByDomain($domainName);

        // If the domain is not managed, the alias is ignored.
        if (!$domain) {
            return;
        }

        $alias = $this->em->getRepository(User::class)->findOneBy(['email' => $aliasEmail]);

        // Prevent the alias to be created if it creates a loop with its parent.
        if ($alias && $user->getOriginalUser() === $alias) {
            return;
        }

        if (!$alias) {
            $alias = new User();
            $alias->setOriginConnector($this->connector);
            $this->nbAliasCreated++;
        } elseif (
            $alias->getUsername() === $aliasEmail
            && $alias->getOriginalUser() === $user
            && $alias->getDomain() === $domain
        ) {
            $user->addAlias($alias);
            return;
        }

        $alias->setEmail($aliasEmail);
        $alias->setUsername($aliasEmail);
        $alias->setOriginalUser($user);
        $alias->setDomain($domain);
        $this->em->persist($alias);

        $user->addAlias($alias);

        $this->em->flush();
    }

    /** @param array<int, int|null> $targetGroupIds */
    private function assignTargetGroupsToUser(User $user, array $targetGroupIds): void
    {
        if ($targetGroupIds === []) {
            return;
        }

        $targetGroups = $this->em->getRepository(Group::class)->findBy(['id' => $targetGroupIds]);
        foreach ($targetGroups as $group) {
            $user->addGroup($group);
        }

        $this->em->persist($user);
        $this->em->flush();
    }

    /**
     * @return array<string, int>|null
     */
    private function importGroups(LdapConnector $configuration): ?array
    {
        $realNameAttribute = $configuration->getLdapGroupNameField();
        $groupMemberAttribute = $configuration->getLdapGroupMemberField();

        if ($ldapQuery = $configuration->getLdapGroupFilter()) {
            $query = $this->ldap->query($configuration->getLdapBaseDN(), $ldapQuery);

            $domain = $this->em->find(Domain::class, $configuration->getDomain()->getId());
            if (!$domain) {
                throw new RuntimeException('Connector domain no longer exists');
            }
            $priorityMax = $this->em->getRepository(Group::class)->getMaxPriorityforDomain($domain);

            $this->io->writeln('Searching for LDAP groups.');
            $results = $query->execute();
            $nbGroupUpdated = 0;
            $nbGroupCreated = 0;
            $results = $this->ldapService->filterGroupResultWihtoutMembers($results, $groupMemberAttribute);
            $this->io->writeln(sprintf('LDAP groups to process: %d.', count($results)));

            foreach ($results as $ldapGroup) {
                /* @var $ldapGroup Entry */
                $isNew = false;
                $group = $this->em->getRepository(Group::class)->findOneByLdapDN($ldapGroup->getDN());
                if (!$group) {
                    $group = new Group();
                    $group->setLdapDN($ldapGroup->getDn());
                    $group->setPolicy($domain->getPolicy());
                    $group->setActive(false);
                    $group->setPriority($priorityMax);
                    $group->setOverrideUser(false);
                    $group->setDomain($domain);
                    $group->setWbRule('none');
                    $group->setOriginConnector($this->connector);
                    $isNew = true;
                    $priorityMax++;
                }

                $group->setName($ldapGroup->getAttribute($realNameAttribute)[0]);
                $this->em->persist($group);
                $nbGroupUpdated = $isNew ? $nbGroupUpdated : $nbGroupUpdated = $nbGroupUpdated + 1;
                $nbGroupCreated = $isNew ? $nbGroupCreated = $nbGroupCreated + 1 : $nbGroupCreated;
                $this->addMembersToLdapGroup($ldapGroup, $group, $groupMemberAttribute);
            }

            $result = [
                'nb_groups_created' => $nbGroupCreated,
                'nb_groups_updated' => $nbGroupUpdated,
            ];

            $this->io->writeln($this->translator->trans('Message.Connector.resultImportGroups', $result));

            $this->em->flush();

            return $result;
        }

        return null;
    }

    private function addMembersToLdapGroup(Entry $ldapGroup, Group $group, ?string $groupMemberAttribute): void
    {
        $members = $ldapGroup->getAttribute($groupMemberAttribute) ?: [];
        foreach ($members as $member) {
            $user = $this->em->getRepository(User::class)->findOneByLdapDN($member);
            if ($user) {
                $group->addUser($user);
            }
        }
    }

    private function handleError(string $summary, string $message, ?LdapConnector $configuration = null): void
    {
        $this->io->getErrorStyle()->error($summary);

        $connector = $this->connector;
        if ($connector === null && $configuration !== null) {
            // A failed read after clear() has left us without a managed connector.
            try {
                $connector = $this->em->find(LdapConnector::class, $configuration->getId());
            } catch (Exception) {
                return;
            }

            $startedAt = $configuration->getImportStartedAt();
            if ($connector?->getImportStartedAt()?->getTimestamp() !== $startedAt?->getTimestamp()) {
                return;
            }
        }

        if ($connector === null) {
            return;
        }

        $connector->finishImportWithError($message);
        $this->em->persist($connector);
        $this->em->flush();
    }
}
