<?php

namespace App\Service;

/**
 * Rewrite the href of the links (<a> and <area>) of an HTML body.
 * When a link is rewritten, the HTML is serialized again (attributes are normalized),
 * otherwise it is returned unchanged.
 */
class HtmlLinkRewriter
{
    private const FALLBACK_CHARSET = 'ISO-8859-1';

    /** The characters to encode as numeric entities: all the non-ASCII ones. */
    private const NON_ASCII_CHARACTERS = [0x80, 0x10FFFF, 0, 0x1FFFFF];

    /**
     * Return the URLs of the links, in the order of the document.
     *
     * @param string $charset The charset of the HTML (from the Content-Type of the MIME part)
     *
     * @return list<string>
     */
    public function findUrls(string $html, string $charset): array
    {
        $charset = $this->resolveCharset($html, $charset);
        $utf8Html = (string) $this->convertEncoding($html, $charset, 'UTF-8');

        return array_column($this->findLinks($this->parse($utf8Html)), 'url');
    }

    /**
     * @param string $charset The charset of the HTML (from the Content-Type of the MIME part)
     * @param array<string, string> $protectedLinks The protected links, indexed by URL.
     *     The URLs without protected link are left unchanged.
     */
    public function rewrite(string $html, string $charset, array $protectedLinks): string
    {
        if ($protectedLinks === []) {
            return $html;
        }

        $charset = $this->resolveCharset($html, $charset);
        $utf8Html = (string) $this->convertEncoding($html, $charset, 'UTF-8');
        $document = $this->parse($utf8Html);

        $rewritten = false;
        foreach ($this->findLinks($document) as $link) {
            $protectedLink = $protectedLinks[$link['url']] ?? null;
            if ($protectedLink !== null) {
                $link['element']->setAttribute('href', $protectedLink);
                $rewritten = true;
            }
        }

        if (!$rewritten) {
            return $html;
        }

        $rewrittenHtml = $this->restoreFormat($document->saveHtml(), $utf8Html);

        return $this->convertEncoding($rewrittenHtml, 'UTF-8', $charset) ?? $html;
    }

    /**
     * Return the charset to read the HTML with: its declared charset, or
     * ISO-8859-1 if this charset is unknown or wrong.
     */
    private function resolveCharset(string $html, string $charset): string
    {
        try {
            $isValid = mb_check_encoding($html, $charset);
        } catch (\ValueError) {
            $isValid = false; // unknown charset
        }

        // The links must be protected anyway: ISO-8859-1 accepts all the bytes
        // and gives them back unchanged, and the links are in ASCII.
        return $isValid ? $charset : self::FALLBACK_CHARSET;
    }

    private function parse(string $utf8Html): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString(
            $utf8Html,
            LIBXML_NOERROR | LIBXML_HTML_NOIMPLIED,
            'UTF-8',
        );
    }

    /**
     * @return list<array{element: \Dom\Element, url: string}>
     */
    private function findLinks(\Dom\HTMLDocument $document): array
    {
        $links = [];
        foreach ($document->querySelectorAll('a[href], area[href]') as $element) {
            // getAttribute() returns the decoded value ("&amp;" is already "&").
            $url = trim((string) $element->getAttribute('href'), " \t\n\r\f");
            if ($url !== '') {
                $links[] = ['element' => $element, 'url' => $url];
            }
        }

        return $links;
    }

    /**
     * Give back to the serialized HTML the constraints of the original one,
     * which the HTML parser doesn't keep.
     */
    private function restoreFormat(string $serializedHtml, string $originalHtml): string
    {
        // The parser decodes the entities ("&eacute;" becomes "é"), but an ASCII
        // HTML (which can be in a 7bit MIME part) must stay in ASCII.
        $isAsciiHtml = mb_check_encoding($originalHtml, 'ASCII');
        if ($isAsciiHtml) {
            $serializedHtml = mb_encode_numericentity($serializedHtml, self::NON_ASCII_CHARACTERS, 'UTF-8');
        }

        // The parser normalizes the line breaks to "\n", but the lines of a MIME
        // part end with "\r\n".
        $hasCrlfLineBreaks = str_contains($originalHtml, "\r\n");
        if ($hasCrlfLineBreaks) {
            $serializedHtml = (string) preg_replace('/\r?\n/', "\r\n", $serializedHtml);
        }

        return $serializedHtml;
    }

    /**
     * Convert the string from a charset to another, or return null if it is
     * not valid in its charset or if a charset is unknown.
     *
     * The characters which don't exist in the target charset are replaced by
     * HTML entities.
     */
    private function convertEncoding(string $string, string $fromCharset, string $toCharset): ?string
    {
        try {
            if (!mb_check_encoding($string, $fromCharset)) {
                return null;
            }

            $previousSubstituteCharacter = mb_substitute_character();
            mb_substitute_character('entity');
            try {
                $result = mb_convert_encoding($string, $toCharset, $fromCharset);
            } finally {
                mb_substitute_character($previousSubstituteCharacter);
            }

            return $result === false ? null : $result;
        } catch (\ValueError) {
            return null; // unknown charset
        }
    }
}
