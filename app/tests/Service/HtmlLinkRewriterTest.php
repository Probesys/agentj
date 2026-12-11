<?php

namespace App\Tests\Service;

use App\Service\HtmlLinkRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlLinkRewriterTest extends TestCase
{
    private const LINK = 'https://agentj.example.org/i/token';

    public function testFindUrlsReturnsTheUrlsOfTheLinksInOrder(): void
    {
        $html = '<a href="https://example.com/a">a</a><map><area href="https://example.com/b"></map>'
            . '<a href="mailto:a@example.com">b</a><a href="https://example.com/a">c</a>';

        $urls = (new HtmlLinkRewriter())->findUrls($html, 'utf-8');

        self::assertSame([
            'https://example.com/a',
            'https://example.com/b',
            'mailto:a@example.com',
            'https://example.com/a',
        ], $urls);
    }

    public function testFindUrlsDecodesHtmlEntitiesAndTrimsUrls(): void
    {
        $html = '<a href=" https://example.com/a?x=1&amp;y=2 ">a</a><a href=" ">b</a>';

        $urls = (new HtmlLinkRewriter())->findUrls($html, 'utf-8');

        self::assertSame(['https://example.com/a?x=1&y=2'], $urls);
    }

    public function testFindUrlsConvertsNonAsciiUrlsToUtf8(): void
    {
        $html = '<a href="https://example.com/caf' . "\xE9" . '">a</a>';

        $urls = (new HtmlLinkRewriter())->findUrls($html, 'ISO-8859-1');

        self::assertSame(['https://example.com/café'], $urls);
    }

    public function testFindUrlsIgnoresHrefOfOtherTagsAndAttributes(): void
    {
        $html = '<link href="https://example.com/style.css"><base href="https://example.com/">'
            . '<abbr data-href="https://example.com/a">a</abbr><a data-href="https://example.com/a">b</a>';

        $urls = (new HtmlLinkRewriter())->findUrls($html, 'utf-8');

        self::assertSame([], $urls);
    }

    public function testRewriteReplacesHrefOfLinks(): void
    {
        $html = '<p>Hello <a href="https://example.com/a">here</a>.</p>';

        $result = $this->rewrite($html);

        self::assertSame('<p>Hello <a href="' . self::LINK . '">here</a>.</p>', $result);
    }

    public function testRewriteReplacesHrefOfAreaTags(): void
    {
        $html = '<map><area shape="rect" href="https://example.com/a"></map>';

        $result = $this->rewrite($html);

        self::assertSame('<map><area shape="rect" href="' . self::LINK . '"></map>', $result);
    }

    public function testRewriteReplacesUnquotedAndUpperCaseHrefs(): void
    {
        $html = "<A HREF='https://example.com/a'>a</A> <a class=x href = https://example.com/a>b</a>";

        $result = $this->rewrite($html);

        self::assertSame('<a href="' . self::LINK . '">a</a> <a class="x" href="' . self::LINK . '">b</a>', $result);
    }

    public function testRewriteKeepsTheCrlfLineBreaks(): void
    {
        // The HTML parser normalizes the line breaks to "\n", but the lines of a MIME text end with "\r\n".
        $html = "<p>\r\n<a href=\"https://example.com/a\">a</a>\r\n</p>";

        $result = $this->rewrite($html);

        self::assertSame("<p>\r\n<a href=\"" . self::LINK . "\">a</a>\r\n</p>", $result);
    }

    public function testRewriteKeepsAnAsciiHtmlInAscii(): void
    {
        // A 7bit MIME part cannot contain the characters decoded from the entities.
        $html = '<a href="https://example.com/a">caf&eacute; &#8364;</a>';

        $result = $this->rewrite($html);

        self::assertSame('<a href="' . self::LINK . '">caf&#233; &#8364;</a>', $result);
    }

    public function testRewriteEscapesTheLinks(): void
    {
        $html = '<a href="https://example.com/a">a</a>';

        $result = $this->rewrite($html, ['https://example.com/a' => 'https://agentj.example.org/i/a"b&c']);

        self::assertSame('<a href="https://agentj.example.org/i/a&quot;b&amp;c">a</a>', $result);
    }

    public function testRewriteLeavesUrlsWithoutProtectedLinkUnchanged(): void
    {
        $html = '<a href="https://example.com/a">a</a><a href="mailto:a@example.com">b</a>';

        $result = $this->rewrite($html, ['https://example.com/a' => self::LINK]);

        self::assertSame('<a href="' . self::LINK . '">a</a><a href="mailto:a@example.com">b</a>', $result);
    }

    public function testRewriteKeepsTheHtmlUnchangedWithoutProtectedLinks(): void
    {
        $html = "<HTML>\r\n<body title='a > b'>\r\n  <a\r\n   href=mailto:a@example.com>&eacute;</a>\r\n</body>";

        $result = $this->rewrite($html, ['https://example.com/a' => self::LINK]);

        self::assertSame($html, $result);
    }

    public function testRewriteKeepsTheHtmlUnchangedWithAnEmptyListOfProtectedLinks(): void
    {
        $html = "<a\r\n href=https://example.com/a>&eacute;</a>";

        $result = $this->rewrite($html, []);

        self::assertSame($html, $result);
    }

    public function testRewriteIgnoresHrefOfOtherTagsAndAttributes(): void
    {
        $html = '<link href="https://example.com/style.css"><base href="https://example.com/">'
            . '<abbr data-href="https://example.com/a">a</abbr><a data-href="https://example.com/a">b</a>';

        $result = $this->rewrite($html, [
            'https://example.com/style.css' => self::LINK,
            'https://example.com/' => self::LINK,
            'https://example.com/a' => self::LINK,
        ]);

        self::assertSame($html, $result);
    }

    public function testRewriteConvertsNonAsciiUrlsToUtf8(): void
    {
        $html = '<a href="https://example.com/caf' . "\xE9" . '">a</a>';

        $result = $this->rewrite($html, ['https://example.com/café' => self::LINK], 'ISO-8859-1');

        self::assertSame('<a href="' . self::LINK . '">a</a>', $result);
    }

    public function testRewriteReturnsTheHtmlInItsCharset(): void
    {
        $html = '<a href="https://example.com/a">caf' . "\xE9" . ' &#8364;</a>';

        $result = $this->rewrite($html, charset: 'ISO-8859-1');

        // The euro sign does not exist in ISO-8859-1: it stays an entity.
        self::assertSame('<a href="' . self::LINK . '">caf' . "\xE9" . ' &#x20AC;</a>', $result);
    }

    public function testRewriteAcceptsCharsetsThatAreNotAsciiCompatible(): void
    {
        $html = mb_convert_encoding('<a href="https://example.com/a">a</a>', 'UTF-16', 'UTF-8');

        $result = $this->rewrite($html, charset: 'UTF-16');

        self::assertSame(mb_convert_encoding('<a href="' . self::LINK . '">a</a>', 'UTF-16', 'UTF-8'), $result);
    }

    #[DataProvider('unknownOrInvalidCharsetProvider')]
    public function testRewriteKeepsTheBytesOfHtmlInAnUnknownOrInvalidCharset(string $charset): void
    {
        // A sender must not be able to avoid the protection with a wrong charset.
        $html = '<a href="https://example.com/a">caf' . "\xE9" . '</a>';

        $result = $this->rewrite($html, charset: $charset);

        self::assertSame('<a href="' . self::LINK . '">caf' . "\xE9" . '</a>', $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownOrInvalidCharsetProvider(): array
    {
        return [
            'unknown charset' => ['x-unknown'],
            'HTML invalid in its charset' => ['us-ascii'],
        ];
    }

    /**
     * Rewrite the HTML with the protected links, by default the same link for
     * the URL https://example.com/a.
     *
     * @param array<string, string> $protectedLinks
     */
    private function rewrite(
        string $html,
        array $protectedLinks = ['https://example.com/a' => self::LINK],
        string $charset = 'utf-8',
    ): string {
        return (new HtmlLinkRewriter())->rewrite($html, $charset, $protectedLinks);
    }
}
