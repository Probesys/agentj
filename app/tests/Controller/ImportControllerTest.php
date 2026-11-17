<?php

namespace App\Tests\Controller;

use App\Amavis\MessageStatus;
use App\Entity\SenderRule;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\GroupFactory;
use App\Tests\Factory\GroupRuleFactory;
use App\Tests\Factory\MessageRecipientFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use App\Tests\SessionHelper;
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

    public function testImportUsersInGroupShouldReprocessPendingEmails(): void
    {
        $domain = DomainFactory::createOne();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        $sender = UserFactory::new()->user($domain)->create();
        $domainName = $domain->getDomain();
        $email = "user@{$domainName}";
        $recipient = UserFactory::new()->user($domain)->create([
            'email' => $email,
        ]);
        $group = GroupFactory::createOne([
            'domain' => $domain,
        ]);
        GroupRuleFactory::new()
            ->block($group, $sender->getEmail())
            ->create();
        $messageRecipient = MessageRecipientFactory::new()
            ->to($recipient)
            ->from($sender->getEmail())
            ->untreated()
            ->create();

        // The import will attach the user recipient to the group
        $this->importFile('/admin/import/users', "{$email};Doe;John;{$group->getName()}\n");

        // Check that a SenderRule has been added to imported user with group
        $senderRuleAddress = RuleAddressFactory::findOrCreate([
            'email' => $sender->getEmail(),
        ]);
        SenderRuleFactory::assert()->exists([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'B',
            'type' => SenderRule::TYPE_GROUP,
            'priority' => SenderRule::PRIORITY_GROUP + $group->getPriority(),
        ]);
        // reprocessMessagesForUser broke the Doctrine cache, so we have to
        // refresh the entity manually.
        $messageRecipient = MessageRecipientFactory::find([
            'partitionTag' => $messageRecipient->getPartitionTag(),
            'mailId' => $messageRecipient->getMailId(),
            'rseqnum' => $messageRecipient->getRseqnum(),
        ]);
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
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
