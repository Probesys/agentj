<?php

namespace App\Tests\Command;

use App\Command\LdapImportCommand;
use App\Entity\Group;
use App\Entity\GroupRule;
use App\Entity\LdapConnector;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Message\SynchronizeConnectors;
use App\MessageHandler\SynchronizeConnectorsHandler;
use App\Service\GroupService;
use App\Service\LdapService;
use App\Service\UserService;
use App\Tests\CommandHelper;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\GroupFactory;
use App\Tests\Factory\LdapConnectorFactory;
use App\Tests\Factory\PolicyFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\MessageHelper;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Ldap\Adapter\AdapterInterface;
use Symfony\Component\Ldap\Adapter\CollectionInterface;
use Symfony\Component\Ldap\Adapter\QueryInterface;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\LdapException;
use Symfony\Component\Ldap\Ldap;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class LdapImportCommandTest extends KernelTestCase
{
    use CommandHelper;
    use Factories;
    use MessageHelper;
    use ResetDatabase;

    private const USER_FILTER = '(objectClass=inetOrgPerson)';
    private const GROUP_FILTER = '(objectClass=groupOfNames)';
    private const ACCOUNT_DN = 'uid=alix,ou=users,dc=example,dc=com';

    public function testReimportUpdatesExistingAccountAndKeepsAliasRulesAndSharedAccess(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
            'ldapSharedWithField' => 'sharedWith',
        ]);
        $user = UserFactory::new()->user($domain)->create([
            'email' => 'alix@example.com',
            'fullname' => 'Old name',
            'ldapDN' => 'uid=old,ou=users,dc=example,dc=com',
        ]);
        $previousOwner = UserFactory::new()->user($domain)->create(['email' => 'previous-owner@example.com']);
        $existingAlias = UserFactory::new()->alias($previousOwner)->create([
            'email' => 'existing-alias@example.com',
        ]);
        $this->createSenderRule('allowed@example.net', $user, 'allow', type: SenderRule::TYPE_USER);
        $this->createSenderRule('blocked@example.net', $existingAlias, 'block', type: SenderRule::TYPE_USER);

        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                new Entry('uid=previous-owner,ou=users,dc=example,dc=com', [
                    'mail' => ['previous-owner@example.com'],
                    'uid' => ['previous-owner'],
                ]),
                new Entry(self::ACCOUNT_DN, [
                    'mail' => ['alix@example.com', 'new-alias@example.com'],
                    'alias' => ['alix@example.com', 'existing-alias@example.com'],
                    'uid' => ['alix'],
                    'displayName' => ['Alix Example'],
                    'sharedWith' => ['delegate@example.com'],
                ]),
                new Entry('uid=delegate,ou=users,dc=example,dc=com', [
                    'mail' => ['delegate@example.com'],
                    'uid' => ['delegate'],
                    'displayName' => ['Delegate Example'],
                ]),
            ),
        ]);

        $delegateId = null;
        for ($import = 0; $import < 2; $import++) {
            self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()])
                ->assertCommandIsSuccessful();
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            $importedUser = UserFactory::repository()->find(['email' => 'alix@example.com']);
            self::assertSame($user->getId(), $importedUser->getId());
            self::assertSame('Alix Example', $importedUser->getFullname());
            self::assertSame('alix', $importedUser->getUid());
            self::assertSame(self::ACCOUNT_DN, $importedUser->getLdapDN());
            self::assertNull($importedUser->getOriginalUser());
            self::assertCount(2, $importedUser->getAliases());
            self::assertSame(
                ['delegate@example.com'],
                $importedUser->getSharedWith()->map(fn (User $delegate) => $delegate->getEmail())->toArray(),
            );
            $delegate = UserFactory::repository()->find(['email' => 'delegate@example.com']);
            $delegateId ??= $delegate->getId();
            self::assertSame($delegateId, $delegate->getId());
            self::assertSame('Delegate Example', $delegate->getFullname());
            self::assertSame($connector->getId(), $delegate->getOriginConnector()?->getId());

            $retargetedAlias = UserFactory::repository()->find(['email' => 'existing-alias@example.com']);
            self::assertSame($existingAlias->getId(), $retargetedAlias->getId());
            self::assertSame($user->getId(), $retargetedAlias->getOriginalUser()?->getId());
            self::assertEqualsCanonicalizing(
                ['allowed@example.net:allow', 'blocked@example.net:block'],
                $this->senderRules($retargetedAlias),
            );
            $newAlias = UserFactory::repository()->find(['email' => 'new-alias@example.com']);
            self::assertSame($user->getId(), $newAlias->getOriginalUser()?->getId());
            self::assertSame(['allowed@example.net:allow'], $this->senderRules($newAlias));

            $importedConnector = LdapConnectorFactory::repository()->find($connector->getId());
            self::assertSame([
                'nb_users_created' => $import === 0 ? 1 : 0,
                'nb_users_updated' => $import === 0 ? 2 : 3,
                'nb_aliases_created' => $import === 0 ? 1 : 0,
            ], $importedConnector->getLastSuccessResult()['users'] ?? null);
        }
    }

    public function testImportUsesTargetGroupPolicyAndMatchesLdapGroupMembersByUpdatedDn(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $policy = PolicyFactory::createOne();
        $targetGroup = GroupFactory::createOne([
            'domain' => $domain,
            'policy' => $policy,
            'active' => true,
            'overrideUser' => false,
        ]);
        $groupRule = (new GroupRule())
            ->setGroup($targetGroup)
            ->setRuleAddress(RuleAddressFactory::createOne(['email' => 'group-sender@example.net']))
            ->setWbRule('allow');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($groupRule);
        $em->flush();
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'targetGroups' => [$targetGroup],
            'ldapUserFilter' => self::USER_FILTER,
            'synchronize_group' => true,
            'ldapGroupFilter' => self::GROUP_FILTER,
            'ldapGroupNameField' => 'cn',
            'ldapGroupMemberField' => 'member',
        ]);
        UserFactory::new()->user($domain)->create([
            'email' => 'alix@example.com',
            'ldapDN' => 'uid=old,ou=users,dc=example,dc=com',
        ]);
        $groupDn = 'cn=imported,ou=users,dc=example,dc=com';
        $secondAccountDn = 'uid=charlie,ou=users,dc=example,dc=com';
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                new Entry(self::ACCOUNT_DN, [
                    'mail' => ['alix@example.com', 'alias@example.com'],
                    'uid' => ['alix'],
                    'displayName' => ['Alix Example'],
                ]),
                new Entry($secondAccountDn, [
                    'mail' => ['charlie@example.com'],
                    'uid' => ['charlie'],
                ]),
            ),
            self::GROUP_FILTER => $this->ldapResult(new Entry($groupDn, [
                'cn' => ['Imported'],
                'member' => [self::ACCOUNT_DN, $secondAccountDn],
            ])),
        ]);

        self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()])
            ->assertCommandIsSuccessful();
        $em->clear();

        $user = UserFactory::repository()->find(['email' => 'alix@example.com']);
        $alias = UserFactory::repository()->find(['email' => 'alias@example.com']);
        $secondUser = UserFactory::repository()->find(['email' => 'charlie@example.com']);
        self::assertSame($policy->getId(), $user->getPolicy()?->getId());
        self::assertSame($policy->getId(), $alias->getPolicy()?->getId());
        $group = GroupFactory::repository()->find(['ldapDN' => $groupDn]);
        self::assertEqualsCanonicalizing(
            [$targetGroup->getId(), $group->getId()],
            $user->getGroups()->map(fn (Group $group) => $group->getId())->toArray(),
        );
        self::assertSame(
            [$targetGroup->getId()],
            $alias->getGroups()->map(fn (Group $group) => $group->getId())->toArray(),
        );
        self::assertSame(['group-sender@example.net:allow'], $this->senderRules($user));
        self::assertSame(['group-sender@example.net:allow'], $this->senderRules($alias));
        self::assertEqualsCanonicalizing(
            [$user->getId(), $secondUser->getId()],
            $group->getUsers()->map(fn (User $member) => $member->getId())->toArray(),
        );
    }

    public function testCanRetryWhenGroupSearchFailsAfterUsersWereImported(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::new()->neverExecuted()->create([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
            'synchronize_group' => true,
            'ldapGroupFilter' => self::GROUP_FILTER,
            'ldapGroupNameField' => 'cn',
            'ldapGroupMemberField' => 'member',
        ]);
        $groupDn = 'cn=imported,ou=users,dc=example,dc=com';
        $groupResult = $this->ldapResult(new Entry($groupDn, [
            'cn' => ['Imported'],
            'member' => [self::ACCOUNT_DN],
        ]))->execute();
        $groupQuery = $this->createMock(QueryInterface::class);
        $groupSearches = $this->exactly(2);
        $groupQuery->expects($groupSearches)->method('execute')->willReturnCallback(
            static function () use ($groupSearches, $groupResult): CollectionInterface {
                if ($groupSearches->numberOfInvocations() === 1) {
                    throw new LdapException('LDAP group search failed');
                }

                return $groupResult;
            },
        );
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(new Entry(self::ACCOUNT_DN, [
                'mail' => ['alix@example.com', 'alias@example.com'],
                'uid' => ['alix'],
            ])),
            self::GROUP_FILTER => $groupQuery,
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $result = self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()]);
        self::assertNotSame(0, $result->getStatusCode());
        $em->clear();

        $failedConnector = LdapConnectorFactory::repository()->find($connector->getId());
        self::assertSame('LDAP group search failed', $failedConnector->getLastErrorResult());
        self::assertNull($failedConnector->getImportStartedAt());
        self::assertNull($failedConnector->getLastSuccessAt());
        $user = UserFactory::repository()->find(['email' => 'alix@example.com']);
        $alias = UserFactory::repository()->find(['email' => 'alias@example.com']);

        self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()])
            ->assertCommandIsSuccessful();
        $em->clear();

        $retriedConnector = LdapConnectorFactory::repository()->find($connector->getId());
        self::assertNotNull($retriedConnector->getLastSuccessAt());
        self::assertNull($retriedConnector->getImportStartedAt());
        self::assertSame([
            'nb_users_created' => 0,
            'nb_users_updated' => 1,
            'nb_aliases_created' => 0,
        ], $retriedConnector->getLastSuccessResult()['users'] ?? null);
        $group = GroupFactory::repository()->find(['ldapDN' => $groupDn]);
        self::assertSame(
            [$user->getId()],
            $group->getUsers()->map(fn (User $member) => $member->getId())->toArray(),
        );
        $retriedAlias = UserFactory::repository()->find(['email' => 'alias@example.com']);
        self::assertSame($alias->getId(), $retriedAlias->getId());
        self::assertSame($user->getId(), $retriedAlias->getOriginalUser()?->getId());
    }

    public function testKeepsTheSameReportSettingDuringTheImport(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
            'ldapReport' => true,
        ]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $firstEntry = $this->getMockBuilder(Entry::class)
            ->setConstructorArgs([self::ACCOUNT_DN, ['mail' => ['alix@example.com'], 'uid' => ['alix']]])
            ->onlyMethods(['getDn'])
            ->getMock();
        $firstEntry->method('getDn')->willReturnCallback(static function () use ($em, $connector): string {
            // Simulate a change saved by another process without updating the connector already loaded by Doctrine.
            $em->getConnection()->update('connector', ['ldap_report' => 0], ['id' => $connector->getId()]);

            return self::ACCOUNT_DN;
        });
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                $firstEntry,
                new Entry('uid=charlie,ou=users,dc=example,dc=com', [
                    'mail' => ['charlie@example.com'],
                    'uid' => ['charlie'],
                ]),
            ),
        ]);

        self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()])
            ->assertCommandIsSuccessful();
        $em->clear();

        self::assertFalse(LdapConnectorFactory::repository()->find($connector->getId())->isLdapReport());
        self::assertTrue(UserFactory::repository()->find(['email' => 'alix@example.com'])->getReport());
        self::assertTrue(UserFactory::repository()->find(['email' => 'charlie@example.com'])->getReport());
    }

    public function testScheduledSynchronizationImportsBothConnectors(): void
    {
        $firstDomain = DomainFactory::createOne(['domain' => 'example.com', 'active' => true]);
        $secondDomain = DomainFactory::createOne(['domain' => 'example.org', 'active' => true]);
        $firstConnector = LdapConnectorFactory::new()->neverExecuted()->create([
            'domain' => $firstDomain,
            'ldapUserFilter' => self::USER_FILTER,
        ]);
        $secondConnector = LdapConnectorFactory::new()->neverExecuted()->create([
            'domain' => $secondDomain,
            'ldapUserFilter' => self::USER_FILTER,
        ]);
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                new Entry(self::ACCOUNT_DN, ['mail' => ['alix@example.com'], 'uid' => ['alix']]),
                new Entry('uid=charlie,ou=users,dc=example,dc=org', [
                    'mail' => ['charlie@example.org'],
                    'uid' => ['charlie'],
                ]),
            ),
        ]);

        $handler = self::getContainer()->get(SynchronizeConnectorsHandler::class);
        $handler(new SynchronizeConnectors('all'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $connectorByEmail = [
            'alix@example.com' => $firstConnector->getId(),
            'charlie@example.org' => $secondConnector->getId(),
        ];
        foreach ($connectorByEmail as $email => $connectorId) {
            $user = UserFactory::repository()->find(['email' => $email]);
            self::assertSame($connectorId, $user->getOriginConnector()?->getId());
            $connector = LdapConnectorFactory::repository()->find($connectorId);
            self::assertNotNull($connector->getLastSuccessAt());
            self::assertNull($connector->getImportStartedAt());
            self::assertSame([
                'nb_users_created' => 1,
                'nb_users_updated' => 0,
                'nb_aliases_created' => 0,
            ], $connector->getLastSuccessResult()['users'] ?? null);
        }
    }

    public function testStopsWhenTheConnectorIsDeletedDuringImport(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
        ]);
        UserFactory::new()->user($domain)->create(['email' => 'alix@example.com']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $firstEntry = $this->getMockBuilder(Entry::class)
            ->setConstructorArgs([self::ACCOUNT_DN, ['mail' => ['alix@example.com'], 'uid' => ['alix']]])
            ->onlyMethods(['getDn'])
            ->getMock();
        $firstEntry->method('getDn')->willReturnCallback(static function () use ($em, $connector): string {
            $em->getConnection()->delete('connector', ['id' => $connector->getId()]);

            return self::ACCOUNT_DN;
        });
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                $firstEntry,
                new Entry('uid=charlie,ou=users,dc=example,dc=com', [
                    'mail' => ['charlie@example.com'],
                    'uid' => ['charlie'],
                ]),
            ),
        ]);

        $result = self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()]);

        self::assertSame(Command::FAILURE, $result->getStatusCode());
        self::assertStringContainsString('Could not reload the LDAP connector.', $result->getDisplay());
        LdapConnectorFactory::assert()->notExists(['id' => $connector->getId()]);
        UserFactory::assert()->notExists(['email' => 'charlie@example.com']);
    }

    public function testCanRetryWhenConnectorReloadFailsAfterClearingDoctrine(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::new()->neverExecuted()->create([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
        ]);
        $connectorId = $connector->getId();
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(new Entry(self::ACCOUNT_DN, [
                'mail' => ['alix@example.com'],
                'uid' => ['alix'],
            ])),
        ]);

        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $failingManager = $this->createStub(EntityManagerInterface::class);
        foreach (['getRepository', 'persist', 'flush', 'clear'] as $method) {
            $failingManager->method($method)->willReturnCallback($em->$method(...));
        }
        $failReload = true;
        $failingManager->method('find')->willReturnCallback(
            static function () use ($em, $connectorId, &$failReload): ?LdapConnector {
                if ($failReload) {
                    $failReload = false;
                    throw new RuntimeException('Transient connector read failure');
                }

                return $em->find(LdapConnector::class, $connectorId);
            },
        );
        $tester = new CommandTester(new LdapImportCommand(
            $failingManager,
            $container->get('translator'),
            $container->get(LdapService::class),
            $container->get(UserService::class),
            $container->get(GroupService::class),
        ));

        self::assertSame(Command::FAILURE, $tester->execute(['connectorId' => $connectorId]));
        self::assertStringContainsString('Could not reload the LDAP connector.', $tester->getDisplay());
        $em->clear();

        $failedConnector = LdapConnectorFactory::repository()->find($connectorId);
        self::assertSame('Transient connector read failure', $failedConnector->getLastErrorResult());
        self::assertNull($failedConnector->getImportStartedAt());
        $user = UserFactory::repository()->find(['email' => 'alix@example.com']);

        self::executeCommand('agentj:import-ldap', ['connectorId' => $connectorId])
            ->assertCommandIsSuccessful();
        $em->clear();

        $retriedUser = UserFactory::repository()->find(['email' => 'alix@example.com']);
        self::assertSame($user->getId(), $retriedUser->getId());
        self::assertNotNull(LdapConnectorFactory::repository()->find($connectorId)->getLastSuccessAt());
    }

    public function testFailedLdapSearchLeavesPreviouslyImportedAccountInPlace(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'ldapUserFilter' => self::USER_FILTER,
        ]);
        $user = UserFactory::new()->user($domain)->create([
            'email' => 'alix@example.com',
            'originConnector' => $connector,
            'ldapDN' => self::ACCOUNT_DN,
        ]);
        $error = 'LDAP search failed on ldap://internal for alix@example.com at ' . self::ACCOUNT_DN;
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willThrowException(new LdapException($error));
        $this->stubLdap([self::USER_FILTER => $query]);

        $tester = new CommandTester(self::$application->find('agentj:import-ldap'));
        $status = $tester->execute(['connectorId' => $connector->getId()], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $status);
        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();
        self::assertStringContainsString('Searching for LDAP users.', $stdout);
        self::assertStringNotContainsString('LDAP user import failed.', $stdout);
        self::assertStringContainsString('LDAP user import failed.', $stderr);
        foreach (['ldap://internal', 'alix@example.com', self::ACCOUNT_DN] as $privateDetail) {
            self::assertStringNotContainsString($privateDetail, $stdout . $stderr);
        }
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame($error, LdapConnectorFactory::repository()->find($connector->getId())->getLastErrorResult());
        $retainedUser = UserFactory::repository()->find(['email' => 'alix@example.com']);
        self::assertSame($user->getId(), $retainedUser->getId());
        self::assertSame(self::ACCOUNT_DN, $retainedUser->getLdapDN());
    }

    public function testStopImportOfCurrentEntryIfAliasLoopDetected(): void
    {
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connector = LdapConnectorFactory::createOne([
            'domain' => $domain,
            'targetGroups' => [],
            'ldapUserFilter' => self::USER_FILTER,
            'synchronize_group' => true,
            'ldapGroupFilter' => self::GROUP_FILTER,
            'ldapGroupNameField' => 'cn',
            'ldapGroupMemberField' => 'member',
        ]);
        $groupDn = 'cn=imported,ou=users,dc=example,dc=com';
        $secondAccountDn = 'uid=charlie,ou=users,dc=example,dc=com';
        $this->stubLdap([
            self::USER_FILTER => $this->ldapResult(
                new Entry(self::ACCOUNT_DN, [
                    'mail' => ['alix@example.com', 'alias@example.com'],
                    'uid' => ['alix'],
                    'displayName' => ['Alix Example'],
                    'alias' => ['charlie@example.com'],
                ]),
                new Entry($secondAccountDn, [
                    'mail' => ['charlie@example.com'],
                    'uid' => ['charlie'],
                    'alias' => ['alix@example.com'],
                ]),
            ),
            self::GROUP_FILTER => $this->ldapResult(new Entry($groupDn, [
                'cn' => ['Imported'],
                'member' => [self::ACCOUNT_DN, $secondAccountDn],
            ])),
        ]);

        self::executeCommand('agentj:import-ldap', ['connectorId' => $connector->getId()])
            ->assertCommandIsSuccessful();
        $em->clear();

        $user = UserFactory::repository()->find(['email' => 'alix@example.com']);
        $userCharlie = UserFactory::repository()->find(['email' => 'charlie@example.com']);
        $userAlias = UserFactory::repository()->find(['email' => 'alias@example.com']);
        $group = GroupFactory::repository()->find(['ldapDN' => $groupDn]);
        // Domain user, user alix, charlie and alias aliases
        UserFactory::assert()->count(4);
        self::assertNotNull($userCharlie->getLdapDN()); // Alias has been updated with LDAP User
        self::assertNull($userAlias->getLdapDN());
        self::assertEqualsCanonicalizing(
            [$group->getId()],
            $user->getGroups()->map(fn (Group $group) => $group->getId())->toArray(),
        );
        self::assertSame(
            [$group->getId()],
            $userCharlie->getGroups()->map(fn (Group $group) => $group->getId())->toArray(),
        );
        self::assertSame(
            [],
            $userAlias->getGroups()->map(fn (Group $group) => $group->getId())->toArray(),
        );
        self::assertEqualsCanonicalizing(
            [$user->getId(), $userCharlie->getId()],
            $group->getUsers()->map(fn (User $member) => $member->getId())->toArray(),
        );
    }

    /**
     * @param array<string, QueryInterface> $queries
     */
    private function stubLdap(array $queries): void
    {
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('createQuery')->willReturnCallback(fn (string $dn, string $filter) => $queries[$filter]);
        $service = $this->createPartialMock(LdapService::class, ['bind']);
        $service->method('bind')->willReturn(new Ldap($adapter));
        self::getContainer()->set(LdapService::class, $service);
    }

    private function ldapResult(Entry ...$entries): QueryInterface
    {
        $collection = $this->createStub(CollectionInterface::class);
        $collection->method('toArray')->willReturn($entries);
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willReturn($collection);

        return $query;
    }

    /**
     * @return list<string>
     */
    private function senderRules(User $user): array
    {
        $rules = $user->getSenderRules();
        self::assertNotNull($rules);

        return array_values($rules->map(
            fn (SenderRule $rule) => $rule->getSenderRuleAddress()->getEmail() . ':' . $rule->getWbRule(),
        )->toArray());
    }
}
