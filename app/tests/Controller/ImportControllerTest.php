<?php

namespace App\Tests\Controller;

use App\Amavis\MessageStatus;
use App\Entity\Domain;
use App\Entity\Group;
use App\Entity\SenderRule;
use App\Tests\Factory\AddressFactory;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\GroupFactory;
use App\Tests\Factory\GroupRuleFactory;
use App\Tests\Factory\MessageFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use App\Tests\SessionHelper;
use App\Util\Url;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class ImportControllerTest extends WebTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;
    use SessionHelper;

    private KernelBrowser $client;
    private TranslatorInterface $translator;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->translator = static::getContainer()->get(TranslatorInterface::class);
    }

    public function testUsersAreImportedFromACsvFile(): void
    {
        $this->client->loginUser(UserFactory::new()->superAdmin()->create());
        DomainFactory::createOne(['domain' => 'example.com']);

        // With ";" separators, the file is detected as text/plain.
        $this->importFile('/admin/import/users', 'john@example.com;Doe;John;Group' . "\n");

        self::assertSelectorTextContains(
            '.flash-success',
            str_replace('[NB_USER]', '1', $this->translator->trans('Generics.flash.ImportSuccess', locale: 'en')),
        );
        self::assertSame(1, UserFactory::count(['email' => 'john@example.com']));
    }

    public function testAnHtmlFileSentAsCsvIsRefused(): void
    {
        $this->client->loginUser(UserFactory::new()->superAdmin()->create());
        DomainFactory::createOne(['domain' => 'example.com']);

        $this->importFile('/admin/import/users', '<html><body><p>john@example.com;Doe;John;Group</p></body></html>');

        self::assertSelectorTextContains(
            '.alert-danger',
            $this->translator->trans('Generics.flash.BadCsvFormat', locale: 'en'),
        );
        self::assertSame(0, UserFactory::count(['email' => 'john@example.com']));
    }

    public function testAliasesAreImportedFromACsvFile(): void
    {
        $this->client->loginUser(UserFactory::new()->superAdmin()->create());
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        $user = UserFactory::createOne(['email' => 'john@example.com', 'domain' => $domain]);

        $this->importFile('/admin/import/users_alias', 'John;Doe;john@example.com;alias@example.com' . "\n");

        self::assertSelectorTextContains(
            '.flash-success',
            str_replace('[NB_USER]', '1', $this->translator->trans('Generics.flash.ImportSuccess', locale: 'en')),
        );
        $alias = UserFactory::find(['email' => 'alias@example.com']);
        self::assertSame($user->getId(), $alias->getOriginalUser()?->getId());
    }

    public function testAnHtmlFileSentAsCsvIsRefusedForAliases(): void
    {
        $this->client->loginUser(UserFactory::new()->superAdmin()->create());
        $domain = DomainFactory::createOne(['domain' => 'example.com']);
        UserFactory::createOne(['email' => 'john@example.com', 'domain' => $domain]);

        $this->importFile(
            '/admin/import/users_alias',
            '<html><body><p>John;Doe;john@example.com;alias@example.com</p></body></html>',
        );

        self::assertSelectorTextContains(
            '.alert-danger',
            $this->translator->trans('Generics.flash.BadCsvFormat', locale: 'en'),
        );
        self::assertSame(0, UserFactory::count(['email' => 'alias@example.com']));
    }

    public function testImportUsersInGroupShouldReprocessPendingEmailsBan(): void
    {
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user($domain)->create();
        $recipient = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::createOne([
            'domain' => $domain,
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create([
            'email' => 'group@' . $domain,
        ]);
        $admin = UserFactory::new()->admin([$domain])->create();
        // Add a GroupRule to block sender
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $sender->getEmail(),
        ]);
        GroupRuleFactory::createOne([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'block',
        ]);
        $this->client->loginUser($admin);
        // Send an email to recipient
        [$addrSender, $addrRecipient] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrSender, [$addrRecipient], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Send an email to recipient2
        $recipientAddress2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message2 = $this->setupMail($addrSender, [$recipientAddress2], status: MessageStatus::UNTREATED);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        // Get the page to retrieve CSRF token
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import/users');
        self::assertResponseIsSuccessful();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $initialUserCount = UserFactory::count();

        $path = sys_get_temp_dir() . '/importUsers_' . uniqid() . '.csv';
        file_put_contents(
            $path,
            implode(PHP_EOL, [
                $this->createCsvLine('test', $domain),
                $this->createCsvLine('group', $domain, $group),
            ])
        );
        $form = $crawler->filter('form[name="import"]')->form();
        $values = $form->getPhpValues(); // includes the CSRF token and domain
        $files = [
            'import' => [
                'attachment' => new UploadedFile($path, 'importUsers.csv', 'text/csv', null, true),
            ],
        ];
        $this->client->request($form->getMethod(), $form->getUri(), $values, $files);

        self::assertResponseRedirects();
        self::assertSame($initialUserCount + 1, UserFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        // Check that a SenderRule has been added to imported user with group
        $createdGroupUser = UserFactory::findBy(['email' => 'group@' . $domain])[0];
        SenderRuleFactory::assert()->count(1, [
            'user' => $createdGroupUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'B',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group->getPriority(),
        ]);
        // MessageRecipientRepository broke the Doctrine cache when we call
        // findSentToGroupMembersByEmail method. That's why we have to query
        // message again.
        $message2 = MessageFactory::findBy([
            'partitionTag' => $messageRecipient2->getPartitionTag(),
            'mailId' => $messageRecipient2->getMailId(),
        ])[0];
        self::assertNotFalse($message2);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        // FIXME: should be BANNED too
        // self::assertSame(MessageStatus::BANNED, $message2->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient2->getStatus());
    }

    public function testImportUsersInGroupShouldReprocessPendingEmailsAuthorizeAllow(): void
    {
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user($domain)->create();
        $recipient = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::createOne([
            'domain' => $domain,
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create([
            'email' => 'group@' . $domain,
        ]);
        $admin = UserFactory::new()->admin([$domain])->create();
        // Add a GroupRule to block sender
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $sender->getEmail(),
        ]);
        GroupRuleFactory::createOne([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'allow',
        ]);
        $this->client->loginUser($admin);
        // Send an email to recipient
        [$addrSender, $addrRecipient] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrSender, [$addrRecipient], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Send an email to recipient2
        $recipientAddress2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message2 = $this->setupMail($addrSender, [$recipientAddress2], status: MessageStatus::UNTREATED);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        // Get the page to retrieve CSRF token
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import/users');
        self::assertResponseIsSuccessful();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $initialUserCount = UserFactory::count();

        $path = sys_get_temp_dir() . '/importUsers_' . uniqid() . '.csv';
        file_put_contents(
            $path,
            implode(PHP_EOL, [
                $this->createCsvLine('test', $domain),
                $this->createCsvLine('group', $domain, $group),
            ])
        );
        $form = $crawler->filter('form[name="import"]')->form();
        $values = $form->getPhpValues(); // includes the CSRF token and domain
        $files = [
            'import' => [
                'attachment' => new UploadedFile($path, 'importUsers.csv', 'text/csv', null, true),
            ],
        ];
        $this->client->request($form->getMethod(), $form->getUri(), $values, $files);

        self::assertResponseRedirects();
        self::assertSame($initialUserCount + 1, UserFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        // Check that a SenderRule has been added to imported user with group
        $createdGroupUser = UserFactory::findBy(['email' => 'group@' . $domain])[0];
        SenderRuleFactory::assert()->count(1, [
            'user' => $createdGroupUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'W',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group->getPriority(),
        ]);
        // MessageRecipientRepository broke the Doctrine cache when we call
        // findSentToGroupMembersByEmail method. That's why we have to query
        // message again.
        $message2 = MessageFactory::findBy([
            'partitionTag' => $messageRecipient2->getPartitionTag(),
            'mailId' => $messageRecipient2->getMailId(),
        ])[0];
        self::assertNotFalse($message2);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        self::assertSame(MessageStatus::AUTHORIZED, $message2->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
    }

    public function testImportUsersInGroupShouldReprocessPendingEmailsAuthorizeAccept(): void
    {
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user($domain)->create();
        $recipient = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::createOne([
            'domain' => $domain,
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create([
            'email' => 'group@' . $domain,
        ]);
        $admin = UserFactory::new()->admin([$domain])->create();
        // Add a GroupRule to block sender
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $sender->getEmail(),
        ]);
        GroupRuleFactory::createOne([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
        $this->client->loginUser($admin);
        // Send an email to recipient
        [$addrSender, $addrRecipient] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrSender, [$addrRecipient], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Send an email to recipient2
        $recipientAddress2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message2 = $this->setupMail($addrSender, [$recipientAddress2], status: MessageStatus::UNTREATED);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        // Get the page to retrieve CSRF token
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import/users');
        self::assertResponseIsSuccessful();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $initialUserCount = UserFactory::count();

        $path = sys_get_temp_dir() . '/importUsers_' . uniqid() . '.csv';
        file_put_contents(
            $path,
            implode(PHP_EOL, [
                $this->createCsvLine('test', $domain),
                $this->createCsvLine('group', $domain, $group),
            ])
        );
        $form = $crawler->filter('form[name="import"]')->form();
        $values = $form->getPhpValues(); // includes the CSRF token and domain
        $files = [
            'import' => [
                'attachment' => new UploadedFile($path, 'importUsers.csv', 'text/csv', null, true),
            ],
        ];
        $this->client->request($form->getMethod(), $form->getUri(), $values, $files);

        self::assertResponseRedirects();
        self::assertSame($initialUserCount + 1, UserFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        // Check that a SenderRule has been added to imported user with group
        $createdGroupUser = UserFactory::findBy(['email' => 'group@' . $domain])[0];
        SenderRuleFactory::assert()->count(1, [
            'user' => $createdGroupUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => '',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group->getPriority(),
        ]);
        // MessageRecipientRepository broke the Doctrine cache when we call
        // findSentToGroupMembersByEmail method. That's why we have to query
        // message again.
        $message2 = MessageFactory::findBy([
            'partitionTag' => $messageRecipient2->getPartitionTag(),
            'mailId' => $messageRecipient2->getMailId(),
        ])[0];
        self::assertNotFalse($message2);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        self::assertSame(MessageStatus::AUTHORIZED, $message2->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
    }

    public function testImportUsersInGroupShouldNotReprocessPendingEmailsWhenMorePriorizedRuleExists(): void
    {
        $domain = DomainFactory::createOne();
        $sender = UserFactory::new()->user($domain)->create();
        $recipient = UserFactory::new()->user($domain)->create();
        $group = GroupFactory::createOne([
            'domain' => $domain,
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create([
            'email' => 'group@' . $domain,
        ]);
        $admin = UserFactory::new()->admin([$domain])->create();
        // Add a SenderRule to block sender for $recipient2
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'priority' => 6,
            'email' => $sender->getEmail(),
        ]);
        SenderRuleFactory::createOne([
            'user' => $recipient2,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'block',
            'priority' => SenderRule::PRIORITY_USER,
        ]);
        // Create a GroupRule that accept emails for group's member
        GroupRuleFactory::createOne([
            'group' => $group,
            'ruleAddress' => $senderRuleAddress,
            'wb' => 'accept',
        ]);
        $this->client->loginUser($admin);
        // Send an email to recipient
        [$addrSender, $addrRecipient] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrSender, [$addrRecipient], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Send an email to recipient2
        $recipientAddress2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message2 = $this->setupMail($addrSender, [$recipientAddress2], status: MessageStatus::UNTREATED);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        $message2->setStatus(MessageStatus::BANNED);
        $this->save($message2);
        $messageRecipient2->setStatus(MessageStatus::BANNED);
        $this->save($message2);
        // Get the page to retrieve CSRF token
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import/users');
        self::assertResponseIsSuccessful();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $initialUserCount = UserFactory::count();

        $path = sys_get_temp_dir() . '/importUsers_' . uniqid() . '.csv';
        file_put_contents(
            $path,
            implode(PHP_EOL, [
                $this->createCsvLine('test', $domain),
                $this->createCsvLine('group', $domain, $group),
            ])
        );
        $form = $crawler->filter('form[name="import"]')->form();
        $values = $form->getPhpValues(); // includes the CSRF token and domain
        $files = [
            'import' => [
                'attachment' => new UploadedFile($path, 'importUsers.csv', 'text/csv', null, true),
            ],
        ];
        $this->client->request($form->getMethod(), $form->getUri(), $values, $files);

        self::assertResponseRedirects();
        self::assertSame($initialUserCount + 1, UserFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        // Check that a SenderRule has been added to imported user with group
        $createdGroupUser = UserFactory::findBy(['email' => 'group@' . $domain])[0];
        SenderRuleFactory::assert()->count(1, [
            'user' => $createdGroupUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => '',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group->getPriority(),
        ]);
        // MessageRecipientRepository broke the Doctrine cache when we call
        // findSentToGroupMembersByEmail method. That's why we have to query
        // message again.
        $message2 = MessageFactory::findBy([
            'partitionTag' => $messageRecipient2->getPartitionTag(),
            'mailId' => $messageRecipient2->getMailId(),
        ])[0];
        self::assertNotFalse($message2);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);
        // Status is not updated as $recipient2 has User level block rule
        // that preveil over GroupRule (accept).
        self::assertSame(MessageStatus::BANNED, $message2->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient2->getStatus());
    }

    private function createCsvLine(string $name, Domain $domain, ?Group $group = null): string
    {
        return implode(';', [
            $name . '@' . $domain,
            $name,
            $name,
            $group?->getName() ?? '',
        ]);
    }

    private function importFile(string $url, string $content): void
    {
        $filePath = (string) tempnam(sys_get_temp_dir(), 'import');
        file_put_contents($filePath, $content);

        // The browser claims that the file is a CSV, whatever its content.
        $file = new UploadedFile($filePath, 'import.csv', 'text/csv', null, true);
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        $csrfToken = $crawler->filter('input[name="import[_token]"]')->attr('value');
        $this->client->request(Request::METHOD_POST, $url, [
            'import' => ['_token' => $csrfToken],
        ], [
            'import' => ['attachment' => $file],
        ], [
            // Go back to a page that displays the flash messages.
            'HTTP_REFERER' => 'http://localhost/',
        ]);

        @unlink($filePath);
        self::assertResponseRedirects();
        $this->client->followRedirect();
    }
}
