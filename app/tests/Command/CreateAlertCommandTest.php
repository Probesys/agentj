<?php

namespace App\Tests\Command;

use App\Tests\CommandHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Lock\LockFactory;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class CreateAlertCommandTest extends KernelTestCase
{
    use CommandHelper;
    use Factories;
    use ResetDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function commandNameProvider(): array
    {
        return [
            'user' => ['app:create-alert-for-user'],
            'admin' => ['app:create-alert-for-admin'],
        ];
    }

    #[DataProvider('commandNameProvider')]
    public function testCommandOutputsNothingWhenThereIsNothingToDo(string $commandName): void
    {
        $applicationTester = self::executeCommand($commandName);

        $applicationTester->assertCommandIsSuccessful();
        self::assertSame('', $applicationTester->getDisplay());
    }

    #[DataProvider('commandNameProvider')]
    public function testCommandOutputsDetailsInVerboseMode(string $commandName): void
    {
        $applicationTester = new ApplicationTester(self::$application);
        $applicationTester->run(['command' => $commandName], [
            'verbosity' => OutputInterface::VERBOSITY_VERBOSE,
        ]);

        $applicationTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Number of messages found: 0', $applicationTester->getDisplay());
    }

    #[DataProvider('commandNameProvider')]
    public function testCommandDoesNotRunTwiceAtTheSameTime(string $commandName): void
    {
        /** @var LockFactory $lockFactory */
        $lockFactory = self::getContainer()->get(LockFactory::class);
        $lockName = substr($commandName, strlen('app:'));
        $lock = $lockFactory->createLock($lockName);
        self::assertTrue($lock->acquire());

        try {
            $applicationTester = self::executeCommand($commandName);
        } finally {
            $lock->release();
        }

        self::assertSame(Command::FAILURE, $applicationTester->getStatusCode());
        self::assertStringContainsString(
            "Can't acquire the {$lockName} lock",
            $applicationTester->getDisplay(),
        );
    }
}
