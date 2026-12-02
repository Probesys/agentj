<?php

namespace App\Tests\Util;

use App\Util\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UrlTest extends TestCase
{
    /**
     * @param string[] $schemes
     */
    #[DataProvider('validUrlProvider')]
    public function testValidateAcceptsAValidUrl(string $url, array $schemes): void
    {
        self::assertTrue(Url::validate($url, $schemes));
    }

    /**
     * @return array<string, array{string, string[]}>
     */
    public static function validUrlProvider(): array
    {
        return [
            'http' => ['http://example.com', ['http', 'https']],
            'https' => ['https://example.com/a?x=1#b', ['http', 'https']],
            'upper case scheme' => ['HTTPS://example.com', ['http', 'https']],
            'upper case given schemes' => ['https://example.com', ['HTTP', 'HTTPS']],
            'non-ASCII characters' => ['https://exämple.fr/é', ['http', 'https']],
            'any scheme' => ['ftp://example.com/file', []],
        ];
    }

    #[DataProvider('invalidUrlProvider')]
    public function testValidateRefusesAnInvalidUrl(string $url): void
    {
        self::assertFalse(Url::validate($url));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUrlProvider(): array
    {
        return [
            'empty' => [''],
            'no scheme' => ['example.com/a'],
            'no scheme with a host' => ['//example.com/a'],
            'no host' => ['https:///a'],
            'space' => ['https://example.com/a b'],
            'control character' => ["https://example.com/a\x01"],
            'trailing newline' => ["https://example.com/a\n"],
            'backslash' => ['https://evil.com\\@example.com/a'],
        ];
    }

    #[DataProvider('notAllowedSchemeProvider')]
    public function testValidateRefusesANotAllowedScheme(string $url): void
    {
        self::assertFalse(Url::validate($url, ['http', 'https']));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAllowedSchemeProvider(): array
    {
        return [
            'mailto' => ['mailto:bob@example.com'],
            'ftp' => ['ftp://example.com/file'],
            'javascript' => ['javascript:alert(1)'],
        ];
    }
}
