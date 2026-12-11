<?php

namespace App\Tests\Entity;

use App\Entity\ProtectedLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProtectedLinkTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuv';

    public function testConstructInitializesTheProtectedLink(): void
    {
        $protectedLink = new ProtectedLink('https://Example.com/A?x=1', 'Alice@Example.ORG');

        self::assertTrue(ProtectedLink::isValidToken($protectedLink->getToken()));
        self::assertSame('https://Example.com/A?x=1', $protectedLink->getDestination());
        self::assertSame('alice@example.org', $protectedLink->getRecipient());
        self::assertEqualsWithDelta(new \DateTimeImmutable(), $protectedLink->getCreatedAt(), 5);
    }

    public function testConstructGeneratesADifferentTokenForEachLink(): void
    {
        $firstLink = new ProtectedLink('https://example.com', 'alice@example.org');
        $secondLink = new ProtectedLink('https://example.com', 'alice@example.org');

        self::assertNotSame($firstLink->getToken(), $secondLink->getToken());
    }

    public function testGenerateTokenReturnsAValidToken(): void
    {
        $token = ProtectedLink::generateToken();

        self::assertSame(ProtectedLink::TOKEN_LENGTH, strlen($token));
        self::assertTrue(ProtectedLink::isValidToken($token));
    }

    #[DataProvider('validTokenProvider')]
    public function testIsValidTokenAcceptsAValidToken(string $token): void
    {
        self::assertTrue(ProtectedLink::isValidToken($token));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validTokenProvider(): array
    {
        return [
            'lower case' => [self::TOKEN],
            'upper case' => [strtoupper(self::TOKEN)],
            'digits' => ['0123456789012345678901'],
            'base64url characters' => [substr(self::TOKEN, 0, -2) . '-_'],
        ];
    }

    #[DataProvider('malformedTokenProvider')]
    public function testIsValidTokenRejectsAMalformedToken(string $token): void
    {
        self::assertFalse(ProtectedLink::isValidToken($token));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedTokenProvider(): array
    {
        return [
            'empty' => [''],
            'too short' => [substr(self::TOKEN, 0, -1)],
            'too long' => [self::TOKEN . 'w'],
            'padding' => [substr(self::TOKEN, 0, -2) . '=='],
            'non-URL-safe base64 characters' => [substr(self::TOKEN, 0, -2) . '+/'],
            'trailing newline' => [self::TOKEN . "\n"],
            'trailing space' => [self::TOKEN . ' '],
            'non-ASCII character' => [substr(self::TOKEN, 0, -1) . 'é'],
        ];
    }
}
