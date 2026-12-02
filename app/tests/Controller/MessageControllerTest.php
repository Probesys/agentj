<?php

namespace App\Tests\Controller;

use App\Amavis\MessageStatus;
use App\Entity\MessageRecipient;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Model\LogAction;
use App\Util\Url;
use App\Tests\Factory\AddressFactory;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\LogFactory;
use App\Tests\Factory\MessageFactory;
use App\Tests\Factory\MessageRecipientFactory;
use App\Tests\Factory\RuleAddressFactory;
use App\Tests\Factory\SenderRuleFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use App\Tests\SessionHelper;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class MessageControllerTest extends WebTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;
    use SessionHelper;

    private KernelBrowser $client;
    private TranslatorInterface $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->translator = self::getContainer()->get(TranslatorInterface::class);
    }

    public function testUserCanHtmlBodyIsSanitized(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$senderAddress, $recipientAddress] = $this->setupAddresses($sender, $recipient);
        $body = <<<'HTML'
            <strong>Security test</strong>
            <p>If this message is printed correcly, your email client is well configured.</p>
            <img src="x" onerror="alert('Demo XSS')">
            <a hrel="https://threat.security.com/exploit">More information here.</a>
            The security team
        HTML;
        $message = $this->setupMail(
            $senderAddress,
            [$recipientAddress],
            body: $body,
            status: MessageStatus::AUTHORIZED,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $url = sprintf(
            "/message/%s/%s/%s/iframe-content",
            $message->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $this->client->request(Request::METHOD_GET, $url);

        $content = $this->client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertStringContainsString('<strong>Security test</strong>', $content);
        self::assertStringNotContainsString('<img', $content);
        self::assertStringContainsString('[IMAGE]', $content);
        self::assertStringNotContainsString('onerror=', $content);
        self::assertStringContainsString('[URL] More information here.', $content);
    }

    public function testUserCanListItsUntreatedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsBannedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::BANNED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/banned');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsAuthorizedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/authorized');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsDeletedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::DELETED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/delete');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsRestoredMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::RESTORED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/restored');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsSpamMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/spam');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanListItsVirusMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::VIRUS);

        $crawler = $this->client->request(Request::METHOD_GET, '/message/virus');

        $messages = $crawler
            ->filter('[data-test="subject"]')
            ->each(fn($node) => trim($node->text()));
        self::assertCount(1, $messages);
        self::assertSame('test', $messages[0]);
    }

    public function testUserCanGetMessageStatsCount(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $this->setupMail($addrS, [$addrR], status: MessageStatus::VIRUS);

        $this->client->request(Request::METHOD_GET, '/message/stats/counts');

        self::assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertJsonStringEqualsJsonString(
            '{
                "authorized": 1,
                "banned": 0,
                "deleted": 0,
                "restored": 0,
                "spammed": 2,
                "untreated": 1,
                "virus": 1
            }',
            $content,
        );
    }

    public function testUserCanShowItsMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user()->create([
            'domain' => $domain,
        ]);
        $sender = UserFactory::new()->user()->create([
            'domain' => $domain,
        ]);
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $date = DateTimeImmutable::createFromFormat(
            'Ymd\THis\Z',
            $message->getTimeIso(),
            new DateTimeZone('UTC'),
        );
        self::assertInstanceOf(DateTimeImmutable::class, $date);
        $date = $date->setTimezone(new DateTimeZone('Europe/Paris'));
        $dateFormatted = $date->format('n/j/y, g:i') . "\u{202F}" . $date->format('A');
        $authReqDate = new DateTimeImmutable()->setTimestamp($message->getSendCaptcha());
        $expectedAuthReqDate = $authReqDate->format('n/j/y, g:i') . "\u{202F}" . $authReqDate->format('A');
        $recipient = $message->getMessageRecipients()->first();
        $expectedSpamRating = $recipient !== false
            ? (string)$recipient->getBspamLevel()
            : '';
        self::assertSelectorTextContains('[data-test=content-date]', $dateFormatted);
        self::assertSelectorTextContains('[data-test=content-from]', $addrS->getEmail());
        self::assertSelectorTextContains('[data-test=content-recipient-email]', $addrR->getEmail());
        self::assertSelectorTextContains('[data-test=content-spam-rating]', $expectedSpamRating);
        self::assertSelectorNotExists('[data-test="spam-indicators-toggle"]');
        self::assertSelectorNotExists('[data-test="spam-indicators"]');
        self::assertSelectorTextContains('[data-test=content-auth-request-date]', $expectedAuthReqDate);
        self::assertSelectorTextContains('[data-test=content-mailing-list]', 'No.');
        self::assertSelectorTextContains('[data-test=content-status]', 'Authorized');
    }

    public function testUserCanDisplayMatchingRuleEnvelopeAddress(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        $mailingListEmail = 'my-list@' . $otherDomain->getDomain();
        $mailingListSender = UserFactory::new()->user($otherDomain)->create([
            'email' => $mailingListEmail,
        ]);
        [$addrS, $addrR] = $this->setupAddresses($mailingListSender, $recipient);
        $fromEmail = 'address@' . $otherDomain->getDomain();
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED, messageAttributes: [
            'fromAddr' => $fromEmail,
        ]);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Allow the sender from envelope address
        $this->createSenderRule($addrS->getEmail(), $recipient, 'accept');

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $highestPrioRuleEmail = $crawler
            ->filter('[data-test="sender-email"]')
            ->each(fn($node) => trim($node->text()));
        $highestPrioRulePriority = $crawler
            ->filter('[data-test="rule-priority"]')
            ->each(fn($node) => trim($node->text()));
        self::assertSame(SenderRule::PRIORITY_USER, (int)$highestPrioRulePriority[0]);
        self::assertSame($addrS->getEmail(), $highestPrioRuleEmail[0]);
    }

    public function testUserCanDisplayMatchingRuleFromAddress(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        $mailingListEmail = 'my-list@' . $otherDomain->getDomain();
        $mailingListSender = UserFactory::new()->user($otherDomain)->create([
            'email' => $mailingListEmail,
        ]);
        [$addrS, $addrR] = $this->setupAddresses($mailingListSender, $recipient);
        $fromEmail = 'address@' . $otherDomain->getDomain();
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED, messageAttributes: [
            'fromAddr' => $fromEmail,
        ]);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        // Allow the sender from header and envelope addresses
        $this->createSenderRule($fromEmail, $recipient, 'accept', SenderRule::PRIORITY_USER);
        $this->createSenderRule($addrS->getEmail(), $recipient, 'accept', SenderRule::PRIORITY_USER);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $highestPrioRuleEmail = $crawler
            ->filter('[data-test="sender-email"]')
            ->each(fn($node) => trim($node->text()));
        $highestPrioRulePriority = $crawler
            ->filter('[data-test="rule-priority"]')
            ->each(fn($node) => trim($node->text()));
        // We consider rules applying to the From header in priority
        self::assertSame(SenderRule::PRIORITY_USER, (int)$highestPrioRulePriority[0]);
        self::assertSame($fromEmail, $highestPrioRuleEmail[0]);
    }

    public function testUserDoesNotDisplayEnvelopeFromIfIdenticalToFromAddress(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        $email = 'address@' . $otherDomain->getDomain();
        $sender = UserFactory::new()->user($otherDomain)->create([
            'email' => $email,
        ]);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED, messageAttributes: [
            'fromAddr' => $email,
        ]);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $envelopeFromAddress = $crawler
            ->filter('[data-test="content-envelope-from"]')
            ->each(fn($node) => trim($node->text()));
        $fromAddress = $crawler
            ->filter('[data-test="content-from"]')
            ->each(fn($node) => trim($node->text()));
        self::assertContains($email, $fromAddress);
        // FromEnvelopeAddress and FromAddress are identical, so FromEnvelopeAddress not displayed in popup
        self::assertEmpty($envelopeFromAddress);
    }

    public function testUserDisplaysEnvelopeFromIfNotIdenticalToFromAddress(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        $mailingListEmail = 'my-list@' . $otherDomain->getDomain();
        $email = 'address@' . $otherDomain->getDomain();
        $mailingListSender = UserFactory::new()->user($otherDomain)->create([
            'email' => $mailingListEmail,
        ]);
        [$addrS, $addrR] = $this->setupAddresses($mailingListSender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED, messageAttributes: [
            'fromAddr' => $email,
        ]);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $envelopeFromAddress = $crawler
            ->filter('[data-test="content-envelope-from"]')
            ->each(fn($node) => trim($node->text()));
        $fromAddress = $crawler
            ->filter('[data-test="content-from"]')
            ->each(fn($node) => trim($node->text()));
        self::assertContains($email, $fromAddress);
        // FromEnvelopeAddress and FromAddress are not identical, so FromEnvelopeAddress is displayed in popup
        self::assertContains($mailingListEmail, $envelopeFromAddress);
    }

    public function testUserCanShowItsMessageSpamIndicators(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED, headers: [
            'X-Spam-Status' => "Yes, score=2.6 tag=-60 tag2=-55 kill=-50.9999999\r\n"
                . "\ttests=[DKIM_SIGNED=0.1, DKIM_VALID=-0.1, SPF_FAIL=3,\r\n"
                . "\tTRACKER_ID=0.1] autolearn=no autolearn_force=no",
        ]);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/show/';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $indicators = $crawler
            ->filter('[data-test="spam-indicator"]')
            ->each(fn($node) => trim((string) preg_replace('/\s+/', ' ', $node->text())));
        self::assertSame([
            "+3 The sending server is not authorized by the sender's domain (SPF failed). (SPF_FAIL)",
            '+0.1 The message carries a DKIM signature. (DKIM_SIGNED)',
            '-0.1 The message carries a valid DKIM signature. (DKIM_VALID)',
            '+0.1 Tracking mechanism detected. (TRACKER_ID)',
        ], $indicators);
    }

    public function testUserCanDeleteItsMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        $quarantineChunks = $message->getQuarantineChunks();
        self::assertCount(1, $quarantineChunks);
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/delete/';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_delete'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        // Since status update is done directly with Doctrine, we have to refresh entities.
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::DELETED, $messageRecipient->getStatus());
        // There is a cascade on Message deletion, but since message is not deleted but
        // MessageRecipient status updated to DELETED, OutQuarantine remains unchanged.
        self::assertCount(1, $quarantineChunks);
        LogFactory::assert()->exists([
            'action' => LogAction::Delete->value,
            'domain' => $domain,
        ]);
    }

    public function testUserCannotDeleteItsMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        $this->client->request(Request::METHOD_GET, '/');
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/delete/';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        $message = MessageFactory::findBy([
            'mailId' => $message->getMailId(),
        ])[0];
        $messageRecipient = MessageRecipientFactory::findBy([
            'mailId' => $messageRecipient->getMailId(),
        ])[0];
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
    }

    public function testSecondRecipientCannotDeleteMessageForFirstRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::AUTHORIZED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' .  $messageRecipient1->getRseqnum() . '/delete/';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_delete'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        // Since status update is done directly with Doctrine, we have to refresh entities.
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
    }

    public function testUserCanAuthorizeItsMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipientAlias = UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/authorized';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 2, SenderRuleFactory::count());
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::Authorized->value,
            'domain' => $domain,
        ]);
        $senderRuleAddress = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $recipientRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipient,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $recipientRule);
        $aliasRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipientAlias,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $aliasRule);
    }

    public function testUserCannotAuthorizeItsMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/authorized';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testSecondRecipientCannotAuthorizeMessageForFirstRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient1,
        ]);
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient1->getRseqnum() . '/authorized';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
    }

    public function testAuthorizeMessagesFromSameSenderWithDifferentCase(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create([
            'email' => 'AddressCaseTest@' . $domain->getDomain(),
        ]);
        $this->client->loginUser($recipient);
        [$senderAddress, $recipientAddress] = $this->setupAddresses($sender, $recipient);
        $lowercaseSenderAddress = AddressFactory::createOne([
            'domain' => $senderAddress->getDomain(),
            'partitionTag' => 0,
            'email' => strtolower($senderAddress->getEmail()),
        ]);
        $message = $this->setupMail($senderAddress, [$recipientAddress], status: MessageStatus::UNTREATED);
        $lowercaseMessage = $this->setupMail(
            $lowercaseSenderAddress,
            [$recipientAddress],
            status: MessageStatus::UNTREATED,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        $lowercaseMessageRecipient = $lowercaseMessage->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        self::assertNotFalse($lowercaseMessageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/authorized';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $lowercaseMessageRecipient->getStatus());
        self::assertSame(1, RuleAddressFactory::count([
            'email' => strtolower($senderAddress->getEmail()),
        ]));
    }

    public function testAdminCanAuthorizedDomainMessageForItsDomain(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$otherDomain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient2->getRseqnum() . '/authorizedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize_domain'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
        // No SenderRule has been created for other domain
        $domainRecipient1 = UserFactory::findBy(['email' => '@' . $recipient1->getDomain()]);
        $senderRuleAddress1 = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $domainRule = SenderRuleFactory::findBy([
            'user' => $domainRecipient1[0],
            'senderRuleAddress' => $senderRuleAddress1,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_DOMAIN,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(0, $domainRule);
        // A SenderRule has been created for admin's domain
        $domainRecipient2 = UserFactory::findBy(['email' => '@' . $recipient2->getDomain()]);
        $senderRuleAddress2 = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $domainRule = SenderRuleFactory::findBy([
            'user' => $domainRecipient2[0],
            'senderRuleAddress' => $senderRuleAddress2,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_DOMAIN,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $domainRule);
        LogFactory::assert()->exists([
            'action' => LogAction::AuthorizedForDomain->value,
            'domain' => $otherDomain,
        ]);
    }

    public function testAdminCannotAuthorizedDomainMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$otherDomain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient2->getRseqnum() . '/authorizedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
    }

    public function testAdminCannotAuthorizedDomainMessageForOtherDomain(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient2->getRseqnum() . '/authorizedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize_domain'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient1);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
    }

    public function testAdminCanBatchAuthorizeMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipientAlias = UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/authorized', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 2, SenderRuleFactory::count());
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $message2->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
        $senderRuleAddress = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $recipientRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipient,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $recipientRule);
        $aliasRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipientAlias,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $aliasRule);
    }

    #[DataProvider('batchMessageActionProvider')]
    public function testAdminCannotBatchMessageActionWithoutValidCsrfToken(string $action): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/' . $action, [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        $this->refresh($message2);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $message2->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
    }

    public function testUserCanBanItsMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipientAlias = UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/banned';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_ban'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame(MessageStatus::BANNED, $message->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
        $senderRuleAddress = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $recipientRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipient,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => 'B',
        ]);
        self::assertCount(1, $recipientRule);
        $aliasRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipientAlias,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => 'B',
        ]);
        self::assertCount(1, $aliasRule);
        LogFactory::assert()->exists([
            'action' => LogAction::Banned->value,
            'domain' => $domain,
        ]);
    }

    public function testUserCannotBanItsMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/banned';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testSecondRecipientCannotBanMessageForFirstRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient1->getRseqnum() . '/banned';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_ban'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
    }

    public function testAdminCanBannedDomainMessageForItsDomain(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$otherDomain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient2->getRseqnum() . '/bannedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_ban_domain'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 1, SenderRuleFactory::count());
        self::assertSame(MessageStatus::BANNED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient2->getStatus());
        // No SenderRule has been created for other domain
        $domainRecipient1 = UserFactory::findBy(['email' => '@' . $recipient1->getDomain()]);
        $senderRuleAddress1 = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $domainRule = SenderRuleFactory::findBy([
            'user' => $domainRecipient1[0],
            'senderRuleAddress' => $senderRuleAddress1,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_DOMAIN,
            'wb' => 'B',
        ]);
        self::assertCount(0, $domainRule);
        // A SenderRule has been created for admin's domain
        $domainRecipient2 = UserFactory::findBy(['email' => '@' . $recipient2->getDomain()]);
        $senderRuleAddress2 = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $domainRule = SenderRuleFactory::findBy([
            'user' => $domainRecipient2[0],
            'senderRuleAddress' => $senderRuleAddress2,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_DOMAIN,
            'wb' => 'B',
        ]);
        self::assertCount(1, $domainRule);
        LogFactory::assert()->exists([
            'action' => LogAction::BannedForDomain->value,
            'domain' => $otherDomain,
        ]);
    }

    public function testAdminCannotBannedDomainMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$otherDomain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR1], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/bannedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testAdminCannotBannedDomainMessageForOtherDomain(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $messageRecipient2 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 2,
        )->first();
        self::assertNotFalse($messageRecipient2);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient2->getRseqnum() . '/bannedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_ban_domain'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient1->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient2->getStatus());
    }

    public function testUserCanRestoreItsMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNRELEASED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/restore';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_restore'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertNull($message->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::Restore->value,
            'domain' => $domain,
        ]);
    }

    public function testUserCannotRestoreItsMessageWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNRELEASED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/restore';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNRELEASED, $message->getStatus());
        self::assertSame(MessageStatus::UNRELEASED, $messageRecipient->getStatus());
    }

    public function testSecondRecipientCannotRestoreMessageForFirstRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNRELEASED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient1->getRseqnum() . '/restore';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_restore'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertNull($message->getStatus());
        self::assertSame(MessageStatus::UNRELEASED, $messageRecipient1->getStatus());
    }

    public function testAdminCanMarkMessageAsSpam(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsSpam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_spam'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertNull($message->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::MarkedAsSpam->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCannotMarkMessageAsSpamWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsSpam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testMarkMessageAsSpamOnlyAffectsRecipientsOfManagedDomains(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsSpam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_spam'),
        ]);

        self::assertResponseRedirects('/');
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $otherMessageRecipient->getStatus());
    }

    public function testUserCannotMarkMessageAsSpam(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsSpam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_spam'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testAdminCannotMarkReleasedMessageAsSpam(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::RESTORED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsSpam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_spam'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertNull($message->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
    }

    public function testAdminCanMarkMessageAsHam(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsHam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_ham'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertNull($message->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::MarkedAsHam->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCannotMarkMessageAsHamWithoutValidCsrfToken(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $message->setStatus(null);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsHam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => 'invalid CSRF token',
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::SPAMMED, $message->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
    }

    public function testMarkMessageAsHamOnlyAffectsRecipientsOfManagedDomains(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::SPAMMED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/markAsHam';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_mark_as_ham'),
        ]);

        self::assertResponseRedirects('/');
        $this->refresh($message);
        $this->refresh($messageRecipient);
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $otherMessageRecipient->getStatus());
    }

    public function testUserCanShowItsMessageDetail(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/content';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $recover = $crawler
            ->filter('[data-test="restore-button"]')
            ->first();
        self::assertSame('Recover', $recover->text());
        $authorize = $crawler
            ->filter('[data-test="authorize-button"]')
            ->first();
        self::assertSame('Authorize', $authorize->text());
        $ban = $crawler
            ->filter('[data-test="ban-button"]')
            ->first();
        self::assertSame('Ban', $ban->text());
        $delete = $crawler
            ->filter('[data-test="delete-button"]')
            ->first();
        self::assertSame('Delete', $delete->text());
        $iframeSrc = $crawler->filter('iframe');
        $crawler = $this->client->request(Request::METHOD_GET, $iframeSrc->attr('src'));
        self::assertStringContainsString(
            $sender->getEmail(),
            $crawler->filter('body')->text()
        );
        self::assertStringContainsString(
            $message->getSubject(),
            $crawler->filter('body')->text()
        );
    }

    public function testSecondRecipientCannotShowMessageDetailForSecondRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient1->getRseqnum() . '/content';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testUserCanGetItsMessageReleaseStatus(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::AUTHORIZED);
        $mailRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($mailRecipient);
        $now = new DateTimeImmutable();
        $endDate = $now;
        $startDate = $now->sub(new DateInterval('PT1M'));
        $mailRecipient->setAmavisReleaseStartedAt($startDate);
        $mailRecipient->setAmavisReleaseEndedAt($endDate);

        $url = '/message/0/' . $message->getMailId() . '/' . $mailRecipient->getRseqnum() . '/release-status';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        self::assertNotFalse($content);
        $json = json_decode($content, true);
        self::assertTrue($json['released']);
        self::assertEquals($startDate, new DateTimeImmutable($json['releaseStartedAt']['date']));
        self::assertEquals($endDate, new DateTimeImmutable($json['releaseEndedAt']['date']));
    }

    public function testSecondRecipientCannotGetMessageReleaseStatusForFirstRecipient(): void
    {
        $domain = DomainFactory::createOne();
        $recipient1 = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient2);
        [$addrS, $addrR1] = $this->setupAddresses($sender, $recipient1);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($recipient2->getDomain()->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR1,$addrR2], status: MessageStatus::UNTREATED);
        $messageRecipient1 = $message->getMessageRecipients()->filter(
            fn ($messageRcpt) => $messageRcpt->getRseqnum() === 1,
        )->first();
        self::assertNotFalse($messageRecipient1);
        $now = new DateTimeImmutable();
        $endDate = $now;
        $startDate = $now->sub(new DateInterval('PT1M'));
        $messageRecipient1->setAmavisReleaseStartedAt($startDate);
        $messageRecipient1->setAmavisReleaseEndedAt($endDate);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient1->getRseqnum() . '/release-status';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdminCanBatchAuthorizedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipientAlias = UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/authorized', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 2, SenderRuleFactory::count());
        self::assertSame(MessageStatus::AUTHORIZED, $message->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $message2->getStatus());
        self::assertSame(MessageStatus::AUTHORIZED, $messageRecipient2->getStatus());
        $senderRuleAddress = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $recipientRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipient,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $recipientRule);
        $aliasRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipientAlias,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => ' ', // Mapped from 'accept' by RuleTrait
        ]);
        self::assertCount(1, $aliasRule);
        LogFactory::assert()->exists([
            'action' => LogAction::AuthorizedBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCanBatchBannedMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipientAlias = UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/banned', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount + 2, SenderRuleFactory::count());
        self::assertSame(MessageStatus::BANNED, $message->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::BANNED, $message2->getStatus());
        self::assertSame(MessageStatus::BANNED, $messageRecipient2->getStatus());
        $senderRuleAddress = RuleAddressFactory::findBy([
            'email' => strtolower($sender->getEmail()),
        ])[0];
        $recipientRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipient,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => 'B',
        ]);
        self::assertCount(1, $recipientRule);
        $aliasRule = SenderRuleFactory::findBy([
            'senderRuleAddress' => $senderRuleAddress,
            'user' => $recipientAlias,
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
            'wb' => 'B',
        ]);
        self::assertCount(1, $aliasRule);
        LogFactory::assert()->exists([
            'action' => LogAction::BannedBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCanBatchRestoreMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/restore', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()]),
                json_encode([0, $message2->getMailId(), $addrR->getId()]),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $message2->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient2->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::RestoreBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCanBatchDeleteMessages(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        UserFactory::new()->user()->create([
            'domain' => $domain,
            'originalUser' => $recipient,
        ]);
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/delete', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        // Since status update is done directly with Doctrine, we have to refresh entities.
        $this->refresh($message);
        $this->refresh($messageRecipient);
        $this->refresh($message2);
        $this->refresh($messageRecipient2);
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::DELETED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $message2->getStatus());
        self::assertSame(MessageStatus::DELETED, $messageRecipient2->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::DeleteBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testAdminCanBatchMarkAsSpamMessages(): void
    {
        $domain = DomainFactory::createOne();
        $domain2 = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain2)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain, $domain2])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain2->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::UNTREATED);
        $message2 = $this->setupMail($addrS, [$addrR2], status: MessageStatus::UNTREATED);
        $otherMessageRecipient2 = $this->setupMailRecipient($message2, $addrOtherR, 2, MessageStatus::UNTREATED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/mark%20as%20spam', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR2->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient2->getStatus());
        // Recipients of a domain not managed by the admin are left untouched.
        self::assertSame(MessageStatus::UNTREATED, $otherMessageRecipient->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $otherMessageRecipient2->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::MarkedAsSpamBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testBatchMarkAsSpamMessagesAsSuperAdmin(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $this->client->request(Request::METHOD_POST, '/message/batch/mark%20as%20spam', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        // A super admin manages every domain, so all recipients are affected.
        self::assertSame(MessageStatus::SPAMMED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $otherMessageRecipient->getStatus());
    }

    public function testCannotBatchMarkAsSpamMessagesWhenLoggedAsUser(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $this->client->request(Request::METHOD_POST, '/message/batch/mark%20as%20spam', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
    }

    public function testAdminCanBatchMarkAsHamMessages(): void
    {
        $domain = DomainFactory::createOne();
        $domain2 = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $recipient2 = UserFactory::new()->user($domain2)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain, $domain2])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrR2 = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($domain2->getDomain()),
            'partitionTag' => 0,
            'email' => $recipient2->getEmail(),
        ]);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::SPAMMED);
        $message2 = $this->setupMail($addrS, [$addrR2], status: MessageStatus::SPAMMED);
        $otherMessageRecipient2 = $this->setupMailRecipient($message2, $addrOtherR, 2, MessageStatus::SPAMMED);
        $initialMessageCount = MessageFactory::count();
        $initialMessageRecipientCount = MessageRecipientFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient2 = $message2->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient2);

        $this->client->request(Request::METHOD_POST, '/message/batch/mark%20as%20ham', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
                json_encode([0, $message2->getMailId(), $addrR2->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialMessageCount, MessageFactory::count());
        self::assertSame($initialMessageRecipientCount, MessageRecipientFactory::count());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::RESTORED, $messageRecipient2->getStatus());
        // Recipients of a domain not managed by the admin are left untouched.
        self::assertSame(MessageStatus::SPAMMED, $otherMessageRecipient->getStatus());
        self::assertSame(MessageStatus::SPAMMED, $otherMessageRecipient2->getStatus());
        LogFactory::assert()->exists([
            'action' => LogAction::MarkedAsHamBatch->value,
            'domain' => $domain,
        ]);
    }

    public function testBatchMarkAsHamMessagesAsSuperAdmin(): void
    {
        $domain = DomainFactory::createOne();
        $otherDomain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $otherRecipient = UserFactory::new()->user($otherDomain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->client->loginUser($superAdmin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $addrOtherR = AddressFactory::createOne([
            'domain' => Url::reverseDomainName($otherDomain->getDomain()),
            'partitionTag' => 0,
            'email' => $otherRecipient->getEmail(),
        ]);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::SPAMMED);
        $otherMessageRecipient = $this->setupMailRecipient($message, $addrOtherR, 2, MessageStatus::SPAMMED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $this->client->request(Request::METHOD_POST, '/message/batch/mark%20as%20ham', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects('/');
        // A super admin manages every domain, so all recipients are affected.
        self::assertSame(MessageStatus::RESTORED, $messageRecipient->getStatus());
        self::assertSame(MessageStatus::RESTORED, $otherMessageRecipient->getStatus());
    }

    public function testAdminShouldBeWarnedBeforeAccessingUserEmailContent(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $mailSubject = 'test subject';
        $mailBody = 'test body';
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            subject: $mailSubject,
            body: $mailBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/content';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        $pageBody = $crawler->filter('body')->text();
        $expectedContent = $this->translator->trans('Entities.Message.warning.content', locale: 'en');
        $this->assertStringContainsString(
            $expectedContent,
            $pageBody,
        );
        // iFrame is not displayed
        $iframe = $crawler
            ->filter('[data-test="iframe-message-content"]')
            ->first();
        self::assertEmpty($iframe);
        // No access yet, no log
        $logs = LogFactory::all();
        self::assertCount(0, $logs);
    }

    public function testAdminAlreadyWarnedCanAccessUserEmailContent(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $mailSubject = 'test subject';
        $mailBody = 'test body';
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            subject: $mailSubject,
            body: $mailBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/content?warned=1';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        // iFrame is displayed
        $iframe = $crawler
            ->filter('[data-test="iframe-message-content"]')
            ->first();
        self::assertNotEmpty($iframe);
        // We cannot assert on logs here, since logs are inserted after the
        // iframe content has been fetched.
    }

    public function testUserOtherThanRecipientAndNotAdminHasNoAccessToMailContent(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $user = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($user);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            subject: 'test subject',
            body: 'test body',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/content';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testUserOtherThanRecipientAndNotAdminHasNoAccessToMailContentIframe(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $user = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($user);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            subject: 'test subject',
            body: 'test body',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/iframe-content';
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdminActionShouldBeLoggedWhenAccessingUserEmailIframe(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $mailSubject = 'test subject';
        $mailBody = 'test body';
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            subject: $mailSubject,
            body: $mailBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $logs = LogFactory::all();
        self::assertEmpty($logs);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/iframe-content';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        // iFrame is displayed, so does the message content and access is logged
        $this->assertIframeDisplayed($crawler, $addrS->getEmail(), $mailSubject, $mailBody);
        $this->assertLogCreated($messageRecipient, $admin);
    }

    public function testUserActionShouldNotBeLoggedWhenAccessingItsEmailIframe(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create([
            'domain' => $domain,
        ]);
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $mailSubject = 'test subject';
        $mailBody = 'test body';
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::AUTHORIZED,
            subject: $mailSubject,
            body: $mailBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $logs = LogFactory::all();
        self::assertEmpty($logs);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/iframe-content';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        // iFrame is displayed, so does the message content
        $this->assertIframeDisplayed($crawler, $addrS->getEmail(), $mailSubject, $mailBody);
        // Access is not logged
        $logs = LogFactory::all();
        self::assertCount(0, $logs);
    }

    public function testGetIframeContentHasAStrictContentSecurityPolicy(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame(
            'Content-Security-Policy',
            "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'",
        );
        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
    }

    public function testUserActionShouldNotBeLoggedWhenAccessingItsAliasesEmailIframe(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $alias = UserFactory::new()->alias($recipient)->create();
        $sender = UserFactory::new()->user($domain)->create([
            'domain' => $domain,
        ]);
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $alias);
        $mailSubject = 'test subject';
        $mailBody = 'test body';
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::AUTHORIZED,
            subject: $mailSubject,
            body: $mailBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $logs = LogFactory::all();
        self::assertEmpty($logs);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/iframe-content';
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        // iFrame is displayed, so does the message content
        $this->assertIframeDisplayed($crawler, $addrS->getEmail(), $mailSubject, $mailBody);
        // Access is not logged
        $logs = LogFactory::all();
        self::assertCount(0, $logs);
    }

    public function testGetIframeContentDisplaysTheTextPartIfTheHtmlIsTooLarge(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Larger than app.message_preview_max_length in the test environment
        $htmlBody = str_repeat('<b>bold</b>', 100);
        $mailBody = "--boundary\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "text body\r\n"
            . "--boundary\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
            . "{$htmlBody}\r\n"
            . "--boundary--\r\n";
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: $mailBody,
            contentType: 'multipart/alternative; boundary="boundary"',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSame(
            $this->translator->trans('Generics.messages.htmlPreviewTooLarge', locale: 'en'),
            $crawler->filter('[data-test="content-preview-warning"]')->text(),
        );
        self::assertSame('text body', $crawler->filter('[data-test="content-body"]')->text());
    }

    public function testGetIframeContentDisplaysTheEscapedHtmlIfTooLargeAndWithoutTextPart(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Larger than app.message_preview_max_length in the test environment
        $htmlBody = str_repeat('<b>bold</b>', 100);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: $htmlBody,
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        // The escaped HTML is also too large to be displayed entirely
        self::assertSame(
            $this->translator->trans('Generics.messages.htmlPreviewTooLargeTruncated', locale: 'en'),
            $crawler->filter('[data-test="content-preview-warning"]')->text(),
        );
        self::assertSelectorNotExists('[data-test="content-body"] b');
        self::assertSame(substr($htmlBody, 0, 1000), $crawler->filter('[data-test="content-body"]')->text());
    }

    public function testGetIframeContentTruncatesATooLargeText(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // 1200 bytes, larger than app.message_preview_max_length in the test
        // environment: the text must not be cut in the middle of a character
        $textBody = str_repeat('é', 600);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: $textBody,
            contentType: 'text/plain; charset=UTF-8',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSame(
            $this->translator->trans('Generics.messages.previewTruncated', locale: 'en'),
            $crawler->filter('[data-test="content-preview-warning"]')->text(),
        );
        self::assertSame(str_repeat('é', 500), $crawler->filter('[data-test="content-body"]')->text());
    }

    public function testGetIframeContentTruncatesTheTextPartIfBothPartsAreTooLarge(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Both larger than app.message_preview_max_length in the test environment
        $htmlBody = str_repeat('<b>bold</b>', 100);
        $textBody = str_repeat('a', 1200);
        $mailBody = "--boundary\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "{$textBody}\r\n"
            . "--boundary\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
            . "{$htmlBody}\r\n"
            . "--boundary--\r\n";
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: $mailBody,
            contentType: 'multipart/alternative; boundary="boundary"',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSame(
            $this->translator->trans('Generics.messages.htmlPreviewTooLargeTruncated', locale: 'en'),
            $crawler->filter('[data-test="content-preview-warning"]')->text(),
        );
        self::assertSame(str_repeat('a', 1000), $crawler->filter('[data-test="content-body"]')->text());
    }

    public function testGetIframeContentDisplaysTheSanitizedHtml(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: '<b style="color: red">bold</b> text<script>alert(1)</script>',
            contentType: 'text/html; charset=UTF-8',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test="content-preview-warning"]');
        self::assertSelectorTextSame('[data-test="content-body"] b', 'bold');
        self::assertSelectorExists('[data-test="content-body"] b[style="color: red"]');
        self::assertSelectorNotExists('[data-test="content-body"] script');
        self::assertSame('bold text', $crawler->filter('[data-test="content-body"]')->text());
    }

    public function testGetIframeContentDisplaysTheText(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail(
            $addrS,
            [$addrR],
            status: MessageStatus::UNTREATED,
            body: 'text with <b>tags</b>',
            contentType: 'text/plain; charset=UTF-8',
        );
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = sprintf(
            '/message/%s/%s/%s/iframe-content',
            $messageRecipient->getPartitionTag(),
            $message->getMailId(),
            $messageRecipient->getRseqnum(),
        );
        $crawler = $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-test="content-preview-warning"]');
        self::assertSelectorNotExists('[data-test="content-body"] b');
        self::assertSame('text with <b>tags</b>', $crawler->filter('[data-test="content-body"]')->text());
    }

    /**
     * @return array<string, list<string>>
     */
    public static function batchMessageActionProvider(): array
    {
        return [
            'authorized' => ['authorized'],
            'banned' => ['banned'],
            'restore' => ['restore'],
            'mark as spam' => ['mark_as_spam'],
            'mark as ham' => ['mark_as_ham'],
        ];
    }

    private function assertIframeDisplayed(
        Crawler $crawler,
        string $senderEmail,
        string $mailSubject,
        string $mailBody,
    ): void {
        // iFrame is displayed, so does the message content
        $sender = $crawler
            ->filter('[data-test="content-sender"]')
            ->first()
            ->text();
        self::assertSame($senderEmail, $sender);
        $subject = $crawler
            ->filter('[data-test="content-subject"]')
            ->first()
            ->text();
        self::assertSame($mailSubject, $subject);
        $body = $crawler
            ->filter('[data-test="content-body"]')
            ->first()
            ->text();
        self::assertSame($mailBody, $body);
        self::assertSame($senderEmail, $sender);
        self::assertSelectorNotExists('[data-test="content-preview-warning"]');
    }

    private function assertLogCreated(MessageRecipient $messageRecipient, User $admin): void
    {
        $logs = LogFactory::all();
        self::assertCount(1, $logs);
        $log = $logs[0];
        self::assertSame(LogAction::MessageContentDisplayed->value, $log->getAction());
        self::assertSame($messageRecipient->getMailId(), $log->getMailId());
        $expectedDetails = sprintf(
            "recipient=%s user=%s (%d)",
            $messageRecipient->getAddress()->getEmail(),
            $admin->getUserIdentifier(),
            $admin->getId(),
        );
        self::assertSame($expectedDetails, $log->getDetails());
        self::assertNotNull($log->getCreated());
    }

    public function testCannotAuthorizeSenderBannedForDomain(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $this->banSenderForDomain($sender->getEmail(), $domain->getDomain());
        $initialSenderRuleCount = SenderRuleFactory::count();
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/authorized';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_authorize'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame($initialSenderRuleCount, SenderRuleFactory::count());
        self::assertSame(MessageStatus::UNTREATED, $message->getStatus());
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
        self::assertNull($messageRecipient->getAmavisReleaseStartedAt());
        $this->assertRefusalLogged('authorized', $message->getMailId());
    }

    public function testCannotRestoreMessageFromSenderBannedForDomain(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::BANNED);
        $this->banSenderForDomain($sender->getEmail(), $domain->getDomain());
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/restore';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_restore'),
        ]);

        self::assertResponseRedirects('/');
        self::assertSame(MessageStatus::BANNED, $messageRecipient->getStatus());
        self::assertNull($messageRecipient->getAmavisReleaseStartedAt());
        $this->assertRefusalLogged('restore', $message->getMailId());
    }

    public function testCannotBatchRestoreMessageFromSenderBannedForParentDomain(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $this->client->loginUser($recipient);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        // A "@.domain.tld" rule matches the domain and all its subdomains.
        $senderDomain = explode('@', strtolower($sender->getEmail()))[1];
        $this->banSenderForDomain('@.' . $senderDomain, $domain->getDomain());
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $this->client->request(Request::METHOD_POST, '/message/batch/restore', [
            'id' => [
                json_encode([0, $message->getMailId(), $addrR->getId()], JSON_THROW_ON_ERROR),
            ],
            '_token' => $this->generateCsrfToken($this->client, 'batch'),
        ]);

        self::assertResponseRedirects();
        self::assertSame(MessageStatus::UNTREATED, $messageRecipient->getStatus());
        self::assertNull($messageRecipient->getAmavisReleaseStartedAt());
        $this->assertRefusalLogged('restore batch', $message->getMailId());
    }

    public function testBanForDomainDeletesUsersRules(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $otherUser = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], status: MessageStatus::UNTREATED);
        $senderRuleAddress = RuleAddressFactory::createOne([
            'email' => strtolower($sender->getEmail()),
            'priority' => 7,
        ]);
        // E.g. created by the human authentication (captcha).
        SenderRuleFactory::createOne([
            'user' => $recipient,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'accept',
            'type' => SenderRule::TYPE_AUTHENTICATION,
            'priority' => SenderRule::PRIORITY_USER,
        ]);
        SenderRuleFactory::createOne([
            'user' => $otherUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'allow',
            'type' => SenderRule::TYPE_USER,
            'priority' => SenderRule::PRIORITY_USER,
        ]);

        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);

        $url = '/message/0/' . $message->getMailId() . '/' . $messageRecipient->getRseqnum() . '/bannedDomain';
        $this->client->request(Request::METHOD_POST, $url, [
            '_token' => $this->generateCsrfToken($this->client, 'message_ban_domain'),
        ]);

        self::assertResponseRedirects('/');
        self::assertFalse($this->fetchSenderRuleWb($recipient->getId(), $senderRuleAddress->getId()));
        self::assertFalse($this->fetchSenderRuleWb($otherUser->getId(), $senderRuleAddress->getId()));
    }

    public function testNewDomainBanOnDomainDeletesUsersRulesForItsAddresses(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $admin = UserFactory::new()->admin([$domain])->create();
        $this->client->loginUser($admin);
        $bannedAddress = RuleAddressFactory::createOne(['email' => 'scam@mail.banned.example', 'priority' => 7]);
        $otherAddress = RuleAddressFactory::createOne(['email' => 'friend@notbanned.example', 'priority' => 7]);
        SenderRuleFactory::createOne([
            'user' => $recipient,
            'senderRuleAddress' => $bannedAddress,
            'wb' => 'accept',
            'type' => SenderRule::TYPE_AUTHENTICATION,
            'priority' => SenderRule::PRIORITY_USER,
        ]);
        SenderRuleFactory::createOne([
            'user' => $recipient,
            'senderRuleAddress' => $otherAddress,
            'wb' => 'accept',
            'type' => SenderRule::TYPE_AUTHENTICATION,
            'priority' => SenderRule::PRIORITY_USER,
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/domain/' . $domain->getId() . '/rules/new');
        $form = $crawler->filter('form')->form([
            'form[email]' => '@.banned.example',
            'form[wbRule]' => 'block',
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertFalse($this->fetchSenderRuleWb($recipient->getId(), $bannedAddress->getId()));
        self::assertSame(' ', $this->fetchSenderRuleWb($recipient->getId(), $otherAddress->getId()));
    }

    private function fetchSenderRuleWb(?int $userId, int $senderRuleAddressId): string|false
    {
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        return $connection->fetchOne(
            'SELECT wb FROM wblist WHERE rid = ? AND sid = ?',
            [$userId, $senderRuleAddressId],
        );
    }

    private function assertRefusalLogged(string $action, string $mailId): void
    {
        $logs = LogFactory::findBy([
            'action' => LogAction::RefusedSenderBlockedByDomain->value,
            'mailId' => $mailId,
        ]);
        self::assertCount(1, $logs);
        self::assertStringStartsWith("action: {$action}, ", $logs[0]->getDetails());
    }

    private function banSenderForDomain(string $senderEmail, string $domainName): void
    {
        $domainUser = UserFactory::findBy(['email' => '@' . $domainName])[0];
        $senderRuleAddress = RuleAddressFactory::createOne([
            'email' => strtolower($senderEmail),
            'priority' => str_starts_with($senderEmail, '@') ? 5 : 7,
        ]);
        SenderRuleFactory::createOne([
            'user' => $domainUser,
            'senderRuleAddress' => $senderRuleAddress,
            'wb' => 'block',
            'type' => SenderRule::TYPE_ADMIN,
            'priority' => SenderRule::PRIORITY_USER,
        ]);
    }
}
