<?php

namespace App\Tests\Controller;

use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class AccountControllerTest extends WebTestCase
{
    use Factories;
    use ClockSensitiveTrait;
    use ResetDatabase;

    public function testUserCanCustomizeScheduleAndRestoreDomainInheritance(): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportTimes' => ['09:00', '15:00']]);
        $user = UserFactory::new()->user($domain)->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="report-domain-schedule"]', '09:00, 15:00');
        self::assertSelectorTextContains('[data-test="report-domain-schedule"]', 'Every day');
        self::assertSelectorExists('input[name="user_preferences[reportScheduleMode]"][value="domain"]:checked');
        self::assertSelectorTextContains('#user_preferences_reportTimes_help', 'application time zone');
        self::assertSelectorNotExists('[data-test="report-preferences"] details');
        self::assertSelectorExists('input[name="user_preferences[report]"].form-check-input');
        self::assertSelectorExists('input[name="user_preferences[reportSkipWeekends]"].form-check-input');
        self::assertSelectorNotExists('input[name="user_preferences[report]"].form-control');
        self::assertSelectorNotExists('input[name="user_preferences[reportSkipWeekends]"].form-control');
        self::assertSelectorCount(1, 'label[for="user_preferences_report"]');
        self::assertSelectorCount(1, 'label[for="user_preferences_reportSkipWeekends"]');

        $form = $crawler->filter('form')->form([
            'user_preferences[report]' => true,
            'user_preferences[reportTimes]' => '11:00, 17:30',
            'user_preferences[reportSkipWeekends]' => true,
            'user_preferences[reportScheduleMode]' => 'personal',
        ]);
        $client->submit($form);

        self::assertResponseRedirects('account');
        $updatedUser = UserFactory::find($user->getId());
        self::assertSame(['11:00', '17:30'], $updatedUser->getEffectiveReportTimes());
        self::assertTrue($updatedUser->getEffectiveReportSkipWeekends());

        $crawler = $client->request('GET', '/account');
        $client->submit($crawler->filter('form')->form([
            'user_preferences[reportScheduleMode]' => 'domain',
        ]));

        self::assertResponseRedirects('account');
        $updatedUser = UserFactory::find($user->getId());
        self::assertNull($updatedUser->getReportTimes());
        self::assertNull($updatedUser->getReportSkipWeekends());
        self::assertSame(['09:00', '15:00'], $updatedUser->getEffectiveReportTimes());
        self::assertFalse($updatedUser->getEffectiveReportSkipWeekends());
    }

    #[DataProvider('invalidTimes')]
    public function testInvalidSchedulesAreNotSaved(string $times): void
    {
        $client = self::createClient();
        $user = UserFactory::new()->user()->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');

        $client->submit($crawler->filter('form')->form([
            'user_preferences[reportScheduleMode]' => 'personal',
            'user_preferences[reportTimes]' => $times,
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.report-preferences__personal .invalid-feedback');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(UserFactory::find($user->getId())->getReportTimes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTimes(): iterable
    {
        yield 'out of range' => ['24:00'];
        yield 'invalid minute' => ['09:60'];
        yield 'incomplete time' => ['9:00'];
        yield 'duplicate times' => ['09:00, 09:00'];
        yield 'empty entry' => ['09:00,'];
        yield 'no sending time' => [''];
    }

    public function testSavingOtherPreferencesPreservesWeekendInheritance(): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportSkipWeekends' => true]);
        $user = UserFactory::new()->user($domain)->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        self::assertSelectorExists('input[name="user_preferences[reportSkipWeekends]"]:checked');
        self::assertSelectorTextContains('[data-test="report-domain-schedule"]', 'Monday to Friday');

        $client->submit($crawler->filter('form[name="user_preferences"]')->form([
            'user_preferences[humanAuthenticationEnabled]' => false,
        ]));

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertNull($updated->getReportSkipWeekends());
        self::assertTrue($updated->getEffectiveReportSkipWeekends());
    }

    public function testPreviousWeekendOverrideDisplaysAnEquivalentPersonalSchedule(): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportSkipWeekends' => true]);
        $user = UserFactory::new()->user($domain)->create(['reportSkipWeekends' => false]);
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        self::assertSelectorExists('input[name="user_preferences[reportScheduleMode]"][value="personal"]:checked');
        self::assertSelectorExists('input[name="user_preferences[reportTimes]"][value="07:00"]');
        self::assertSelectorNotExists('input[name="user_preferences[reportSkipWeekends]"]:checked');

        $client->submit($crawler->filter('form[name="user_preferences"]')->form());

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertSame(['07:00'], $updated->getReportTimes());
        self::assertFalse($updated->getReportSkipWeekends());
    }

    #[DataProvider('personalWeekendChoices')]
    public function testChoiceMatchingTheDomainStillBecomesPersonal(bool $choice): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportSkipWeekends' => $choice]);
        $user = UserFactory::new()->user($domain)->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');

        $client->submit($crawler->filter('form[name="user_preferences"]')->form([
            'user_preferences[reportSkipWeekends]' => $choice,
            'user_preferences[reportScheduleMode]' => 'personal',
        ]));

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertSame($choice, $updated->getReportSkipWeekends());
        $currentDomain = $updated->getDomain();
        self::assertNotNull($currentDomain);
        $currentDomain->setReportSkipWeekends(!$choice);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame($choice, $updated->getEffectiveReportSkipWeekends());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function personalWeekendChoices(): iterable
    {
        yield 'checked' => [true];
        yield 'explicitly unchecked' => [false];
    }

    public function testDisablingReportsKeepsTheSavedSchedule(): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportTimes' => ['09:00'], 'reportSkipWeekends' => true]);
        $user = UserFactory::new()->user($domain)->create([
            'reportTimes' => ['11:00'],
            'reportSkipWeekends' => false,
        ]);
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        $client->submit($crawler->filter('form[name="user_preferences"]')->form([
            'user_preferences[report]' => false,
            'user_preferences[reportTimes]' => '',
            'user_preferences[reportScheduleMode]' => 'domain',
        ]));

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertFalse($updated->getReport());
        self::assertNull($updated->getReportNextAt());
        self::assertSame(['11:00'], $updated->getReportTimes());
        self::assertFalse($updated->getReportSkipWeekends());

        $crawler = $client->request('GET', '/account');
        self::assertSelectorNotExists('input[name="user_preferences[report]"]:checked');
        self::assertSelectorTextContains('.report-preferences__disabled-note', 'No reports will be sent');
        $client->submit($crawler->filter('form[name="user_preferences"]')->form([
            'user_preferences[report]' => true,
        ]));

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertTrue($updated->getReport());
        self::assertSame(['11:00'], $updated->getEffectiveReportTimes());
        self::assertFalse($updated->getEffectiveReportSkipWeekends());
    }

    public function testPersonalScheduleRecalculatesTheNextReport(): void
    {
        $client = self::createClient();
        self::mockTime('2026-10-10 08:00 Europe/Paris');
        $domain = DomainFactory::createOne(['reportTimes' => ['09:00'], 'reportSkipWeekends' => true]);
        $user = UserFactory::new()->user($domain)->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');

        $client->submit($crawler->filter('form[name="user_preferences"]')->form([
            'user_preferences[reportSkipWeekends]' => false,
            'user_preferences[reportScheduleMode]' => 'personal',
        ]));

        self::assertResponseRedirects('account');
        self::assertSame(
            new DateTimeImmutable('2026-10-10 09:00 Europe/Paris')->getTimestamp(),
            UserFactory::find($user->getId())->getReportNextAt(),
        );
    }

    public function testDomainChangeWhileTheFormIsOpenDoesNotCreateAPersonalChoice(): void
    {
        $client = self::createClient();
        $domain = DomainFactory::createOne(['reportSkipWeekends' => false]);
        $user = UserFactory::new()->user($domain)->create();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        $form = $crawler->filter('form[name="user_preferences"]')->form();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->update(
            'domain',
            ['report_skip_weekends' => 1],
            ['id' => $domain->getId()],
        );

        $client->submit($form);

        self::assertResponseRedirects('account');
        $updated = UserFactory::find($user->getId());
        self::assertNull($updated->getReportSkipWeekends());
        self::assertTrue($updated->getEffectiveReportSkipWeekends());
    }
}
