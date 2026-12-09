<?php

declare(strict_types=1);

// Native codecs operate on bytes: charset conversion belongs to the real
// business policy, not to this fixed-URL transport experiment.
function decodeDisplayHTML(string $encoded, string $encoding): string
{
    if ($encoding === 'base64') {
        $html = base64_decode($encoded, true);
        if ($html === false) {
            throw new RuntimeException('Invalid base64 HTML');
        }
    } elseif ($encoding === 'quoted-printable') {
        // PHP's decoder is intentionally permissive. Refuse malformed escape
        // sequences, bare newlines, binary literals and oversized physical lines.
        // Separate patterns let PCRE skip directly to escape/newline candidates;
        // the equivalent combined alternation tests every ordinary HTML byte.
        foreach (['/=(?![0-9A-Fa-f]{2}|\r\n)/', '/\r(?!\n)|(?<!\r)\n/',
            '/[^\x09\x20-\x7e\r\n]/', '/(?:\A|\r\n)[^\r\n]{77}/', '/[ \t](?:\r\n|\z)/'] as $invalid) {
            if (preg_match($invalid, $encoded) !== 0) {
                throw new RuntimeException('Invalid quoted-printable HTML');
            }
        }
        $html = quoted_printable_decode($encoded);
    } elseif ($encoding === '7bit' || $encoding === '8bit') {
        validateIdentityHTML($encoded, $encoding);
        $html = $encoded;
    } else {
        throw new RuntimeException('Unsupported display HTML transfer encoding');
    }
    if (strlen($html) > (1 << 20)) {
        throw new RuntimeException('Decoded HTML exceeds limit');
    }
    return $html;
}

function encodeDisplayHTML(string $html, string $encoding, string $original): string
{
    if ($encoding === '7bit' || $encoding === '8bit') {
        // Identity transfer: PHP shares the string until it is modified. Do not
        // wrap lines or normalize bytes just to satisfy transport constraints.
        validateIdentityHTML($html, $encoding);
        return $html;
    }
    if ($encoding === 'base64') {
        $encoded = rtrim(chunk_split(base64_encode($html), 76, "\r\n"), "\r\n");
        return $encoded . (str_ends_with($original, "\r\n") ? "\r\n" : '');
    }
    if ($encoding !== 'quoted-printable') {
        throw new RuntimeException('Unsupported display HTML transfer encoding');
    }
    $encoded = quoted_printable_encode($html);
    // Re-encoding can expose a boundary-looking line that was escaped in the
    // original. Encode leading hyphens and wrap on escape-token boundaries.
    // Ordinary HTML needs no extra wrapping after the native encoder.
    $safe = preg_replace_callback('/(?m)^(-+)([^\r\n]*)/', static function (array $match): string {
        return chunk_split(str_repeat('=2D', strlen($match[1])), 72, "=\r\n") . $match[2];
    }, $encoded);
    if ($safe === null) {
        throw new RuntimeException('Cannot encode HTML safely');
    }
    return $safe;
}

function validateIdentityHTML(string $html, string $encoding): void
{
    $invalidByte = $encoding === '7bit' ? '/[\x00\x80-\xff]/' : '/\x00/';
    foreach ([$invalidByte, '/\r(?!\n)|(?<!\r)\n/'] as $invalid) {
        if (preg_match($invalid, $html) !== 0) {
            throw new RuntimeException('Invalid identity-encoded HTML bytes or line length');
        }
    }
    // Separate the first line so PCRE can use a literal CRLF search for every
    // subsequent one; an alternation with \A defeats that skip optimization.
    if (strcspn($html, "\r\n", 0, 999) === 999 || preg_match('/\r\n[^\r\n]{999}/', $html) !== 0) {
        throw new RuntimeException('Identity-encoded HTML line exceeds 998 octets');
    }
}
