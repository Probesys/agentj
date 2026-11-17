<?php

namespace App\Tests\Service;

use App\Entity\Address;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Service\AmavisProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmavisProcessTest extends TestCase
{
    private string $command;

    protected function setUp(): void
    {
        $this->command = (string) tempnam(sys_get_temp_dir(), 'amavisd-release');
    }

    protected function tearDown(): void
    {
        unlink($this->command);
    }

    #[DataProvider('provideReplies')]
    public function testRun(string $reply, int $exitCode, bool $expectedResult): void
    {
        $messageRecipient = $this->runScript("printf '%s\\n' '{$reply}'\nexit {$exitCode}", $result);

        self::assertSame($expectedResult, $result);
        self::assertSame("{$reply}\n", $messageRecipient->getAmavisOutput());
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function provideReplies(): iterable
    {
        yield 'accepted' => ['250 2.0.0 from MTA(smtp:[127.0.0.1]:10025): 250 2.0.0 Ok', 0, true];
        yield 'temporary failure' => ['452 4.3.1 Insufficient system storage', 0, false];
        yield 'permanent failure' => ['550 5.1.1 User unknown', 0, false];
        yield 'command failure' => ['250 2.0.0 Ok', 1, false];
        yield 'unexpected output' => ['Cannot connect to amavisd', 0, false];
    }

    public function testRunPassesTheMessageInformationToTheCommand(): void
    {
        $messageRecipient = $this->runScript('echo "250 $1 $2 $3"', $result);

        self::assertTrue($result);
        self::assertSame("250 quar-loc secret-id user@example.com\n", $messageRecipient->getAmavisOutput());
    }

    public function testRunAccumulatesTheOutput(): void
    {
        $messageRecipient = $this->runScript("echo '250 2.0.0 Ok'\nsleep 0.1\necho 'other line'", $result);

        self::assertTrue($result);
        self::assertSame("250 2.0.0 Ok\nother line\n", $messageRecipient->getAmavisOutput());
    }

    public function testRunSetsTheErrorOutput(): void
    {
        $messageRecipient = $this->runScript("echo 'Cannot connect to amavisd' >&2\nexit 2", $result);

        self::assertFalse($result);
        self::assertSame("Cannot connect to amavisd\n", $messageRecipient->getAmavisOutput());
    }

    public function testRunReadsTheReplyFromTheErrorOutput(): void
    {
        $messageRecipient = $this->runScript("echo '250 2.0.0 Ok' >&2", $result);

        self::assertTrue($result);
        self::assertSame("250 2.0.0 Ok\n", $messageRecipient->getAmavisOutput());
    }

    public function testRunTruncatesTheOutput(): void
    {
        $reply = '250 2.0.0 ' . str_repeat('a', 300);
        $messageRecipient = $this->runScript("echo '{$reply}' >&2", $result);

        self::assertTrue($result);
        self::assertSame(substr($reply, 0, 255), $messageRecipient->getAmavisOutput());
    }

    public function testRunReplacesThePreviousOutput(): void
    {
        $messageRecipient = $this->runScript('', $result);

        self::assertFalse($result);
        self::assertSame('', $messageRecipient->getAmavisOutput());
    }

    /**
     * @param-out bool $result
     */
    private function runScript(string $script, ?bool &$result): MessageRecipient
    {
        file_put_contents($this->command, "#!/bin/sh\n{$script}\n");
        chmod($this->command, 0700);

        $address = self::createStub(Address::class);
        $address->method('getEmail')->willReturn('user@example.com');
        $message = self::createStub(Message::class);
        $message->method('getPartitionTag')->willReturn(0);
        $message->method('getMailId')->willReturn('abcdef');
        $message->method('getQuarLoc')->willReturn('quar-loc');
        $message->method('getSecretId')->willReturn('secret-id');
        $messageRecipient = new MessageRecipient();
        $messageRecipient->setAddress($address);
        $messageRecipient->setMessage($message);
        $messageRecipient->setAmavisOutput('previous output');

        $result = (new AmavisProcess($this->command))->run($messageRecipient);

        return $messageRecipient;
    }
}
