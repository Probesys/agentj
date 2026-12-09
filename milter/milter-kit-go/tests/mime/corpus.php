<?php

declare(strict_types=1);

use MilterKit\MimeRewriter;

$sdkRoot = dirname(__DIR__, 3) . '/milter-kit-php';
require $sdkRoot . '/autoload.php';

const NEEDLE = 'https://original.example.test/path';
const REPLACEMENT = 'https://redirect.example.test/link';

// Promote parser warnings to failures; accepting malformed input silently is
// precisely the regression these tests guard against.
set_error_handler(static function (int $severity, string $message): never {
    throw new RuntimeException($message);
});

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function html(string $text = NEEDLE, string $headers = ''): string
{
    return "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n"
        . $headers . "\r\n" . base64_encode($text);
}

function multipart(array $parts, string $boundary = 'outer', string $type = 'mixed'): string
{
    return "Content-Type: multipart/$type; boundary=\"$boundary\"\r\n\r\nPreamble\r\n--$boundary\r\n"
        . implode("\r\n--$boundary\r\n", $parts) . "\r\n--$boundary--\r\nEpilogue\r\n";
}

function qpHTML(string $encoded, string $charset = 'utf-8'): string
{
    return "Content-Type: text/html; charset=$charset\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $encoded;
}

function identityHTML(string $text, ?string $encoding = '7bit', string $charset = 'utf-8'): string
{
    return "Content-Type: text/html; charset=$charset\r\n"
        . ($encoding === null ? '' : "Content-Transfer-Encoding: $encoding\r\n") . "\r\n" . $text;
}

function rewrite(string $source, bool $reject = false): string
{
    $input = fopen('php://temp', 'w+b');
    try {
        check(fwrite($input, $source) === strlen($source), 'Could not write fixture');
        try {
            $edits = MimeRewriter::plan(
                $input,
                strlen($source),
                static fn(string $html): string => str_replace(NEEDLE, REPLACEMENT, $html),
            );
        } catch (RuntimeException $error) {
            if ($reject) {
                return $source;
            }
            throw $error;
        }
        check(!$reject, 'Malformed or unsupported MIME accepted');

        $result = '';
        $cursor = 0;
        foreach ($edits as [$start, $end, $replacement]) {
            check($start >= $cursor && $end >= $start && $end <= strlen($source), 'Invalid patch range');
            $result .= substr($source, $cursor, $start - $cursor) . $replacement;
            $cursor = $end;
        }
        return $result . substr($source, $cursor);
    } finally {
        fclose($input);
    }
}

$basic = multipart([html()]);
$html = html();
$changedHTML = str_replace(base64_encode(NEEDLE), base64_encode(REPLACEMENT), $html);
$attachment = "Content-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=data.bin\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(str_repeat("\x00\xff\x80", 4096)), 76, "\r\n");
$protected = multipart([html(), 'Content-Type: application/pgp-signature' . "\r\n\r\nopaque"], 'signed', 'signed');
$attached = "Content-Type: message/rfc822\r\nContent-Disposition: attachment; filename=mail.eml\r\n\r\n"
    . "From: sender@example.test\r\n" . $html . "\r\n";
$attachedMultipart = str_replace('Content-Type: multipart/', "Content-Disposition: attachment; filename=parts.mime\r\nContent-Type: multipart/",
    multipart([$html], 'attached'));
$rawAttachment = str_replace("\r\n\r\n", "\r\nContent-Disposition: attachment\r\n\r\n", identityHTML("\x00\xff\n" . NEEDLE));
$cases = [
    'single-html' => [$html . "\r\n", $changedHTML . "\r\n"],
    'multipart' => [$basic, multipart([$changedHTML])],
    'multiple-html' => [multipart([$html, $html]), multipart([$changedHTML, $changedHTML])],
    'nested-alternative' => [multipart([multipart([$html], 'inner', 'alternative'), $attachment]),
        multipart([multipart([$changedHTML], 'inner', 'alternative'), $attachment])],
    'cid-image' => [multipart([$html, "Content-Type: image/png\r\nContent-ID: <image>\r\n\r\nraw"], 'related', 'related'),
        multipart([$changedHTML, "Content-Type: image/png\r\nContent-ID: <image>\r\n\r\nraw"], 'related', 'related')],
    'binary-attachment' => [multipart([$html, $attachment]), multipart([$changedHTML, $attachment])],
    'html-attachment' => [multipart([html(NEEDLE, "Content-Disposition: attachment; filename=page.html\r\n")]), null],
    'zero-filename' => [multipart([html(NEEDLE, "Content-Disposition: inline; filename=0\r\n")]), null],
    'empty-filename' => [multipart([html(NEEDLE, "Content-Disposition: inline; filename=\"\"\r\n")]), null],
    'unknown-disposition' => [multipart([html(NEEDLE, "Content-Disposition: x-download\r\n")]), null],
    'named-html' => [multipart([str_replace('charset=utf-8', 'charset=utf-8; name=page.html', $html)]), null],
    'unchanged' => [multipart([html('no link')]), null],
    'text-plain-opaque' => ["Content-Type: text/plain\r\n\r\n" . NEEDLE . "\r\n", null],
    'signed-opaque' => [$protected, null],
    'nested-signed' => [multipart([$html, $protected]), multipart([$changedHTML, $protected])],
    'encrypted-opaque' => [multipart([$html], 'encrypted', 'encrypted'), null],
    'smime-opaque' => ["Content-Type: application/pkcs7-mime\r\n\r\nopaque\r\n", null],
    'latin1-bytes' => [str_replace('utf-8', 'iso-8859-1', html("caf\xe9 " . NEEDLE)) . "\r\n",
        str_replace('utf-8', 'iso-8859-1', html("caf\xe9 " . REPLACEMENT)) . "\r\n"],
    'boundary-padding' => [str_replace('--outer--', "--outer-- \t", $basic),
        str_replace('--outer--', "--outer-- \t", multipart([$changedHTML]))],
    'folded-content-type' => [str_replace('; boundary=', ";\r\n\tboundary=", $basic),
        str_replace('; boundary=', ";\r\n\tboundary=", multipart([$changedHTML]))],
    'qp-html' => [multipart([qpHTML(NEEDLE)]), multipart([qpHTML(REPLACEMENT)])],
    'qp-soft-break' => [multipart([qpHTML("https://original.example.=\r\ntest/path")]), multipart([qpHTML(REPLACEMENT)])],
    'qp-hex-escapes' => [multipart([qpHTML(str_replace('https', '=68=74=74=70=73', NEEDLE))]), multipart([qpHTML(REPLACEMENT)])],
    'qp-unchanged-octets' => [multipart([qpHTML('caf=e9 =6Eo link', 'iso-8859-1')]), null],
    'qp-latin1' => [multipart([qpHTML('caf=E9 ' . NEEDLE, 'iso-8859-1')]),
        multipart([qpHTML('caf=E9 ' . REPLACEMENT, 'iso-8859-1')])],
    'qp-utf8' => [multipart([qpHTML('caf=C3=A9 ' . NEEDLE)]), multipart([qpHTML('caf=C3=A9 ' . REPLACEMENT)])],
    'qp-single-html' => [qpHTML(NEEDLE . "\r\n"), qpHTML(REPLACEMENT . "\r\n")],
    'qp-boundary-injection' => [multipart([qpHTML(NEEDLE . "\r\n=2D-outer")]),
        multipart([qpHTML(REPLACEMENT . "\r\n=2D=2D=\r\nouter")])],
    'qp-long-line' => [multipart([qpHTML(quoted_printable_encode(str_repeat('x', 160) . NEEDLE))]),
        multipart([qpHTML(quoted_printable_encode(str_repeat('x', 160) . REPLACEMENT))])],
    'qp-hyphens-at-eof' => [multipart([qpHTML(NEEDLE . "\r\n=2D=2D")]),
        multipart([qpHTML(REPLACEMENT . "\r\n=2D=2D=\r\n")])],
    'qp-protected' => [multipart([qpHTML(NEEDLE)], 'qp-signed', 'signed'), null],
    '7bit-html' => [multipart([identityHTML(NEEDLE)]), multipart([identityHTML(REPLACEMENT)])],
    '7bit-default' => [multipart([identityHTML(NEEDLE, null)]), multipart([identityHTML(REPLACEMENT, null)])],
    '7bit-uppercase' => [multipart([identityHTML(NEEDLE, '7BIT')]), multipart([identityHTML(REPLACEMENT, '7BIT')])],
    '7bit-single-html' => [identityHTML(NEEDLE . "\r\n"), identityHTML(REPLACEMENT . "\r\n")],
    '7bit-empty' => [identityHTML(''), null],
    '7bit-line-limit' => [multipart([identityHTML(str_repeat('x', 998 - strlen(NEEDLE)) . NEEDLE)]),
        multipart([identityHTML(str_repeat('x', 998 - strlen(NEEDLE)) . REPLACEMENT)])],
    '7bit-unchanged-octets' => [multipart([identityHTML("no link \t\r\n..text")]), null],
    '7bit-boundary-like-other' => [multipart([identityHTML(NEEDLE . "\r\n--unrelated")]),
        multipart([identityHTML(REPLACEMENT . "\r\n--unrelated")])],
    '8bit-utf8' => [multipart([identityHTML("caf\xc3\xa9 " . NEEDLE, '8bit')]),
        multipart([identityHTML("caf\xc3\xa9 " . REPLACEMENT, '8bit')])],
    '8bit-latin1' => [multipart([identityHTML("caf\xe9 " . NEEDLE, '8bit', 'iso-8859-1')]),
        multipart([identityHTML("caf\xe9 " . REPLACEMENT, '8bit', 'iso-8859-1')])],
    '8bit-unchanged-octets' => [identityHTML("\xff\x80 no link\r\n", '8bit', 'iso-8859-1'), null],
    'identity-attachment-opaque' => [multipart([$html, $rawAttachment]), multipart([$changedHTML, $rawAttachment])],
    'mixed-encodings' => [multipart([$html, qpHTML(NEEDLE)]), multipart([$changedHTML, qpHTML(REPLACEMENT)])],
    'attached-message' => [multipart([$html, $attached]), multipart([$changedHTML, $attached])],
    'attached-message-only' => [$attached, null],
    'inline-encapsulated-message' => [multipart([$html, "Content-Type: message/rfc822\r\n\r\n" . $html . "\r\n"]),
        multipart([$changedHTML, "Content-Type: message/rfc822\r\n\r\n" . $html . "\r\n"])],
    'attached-nested-message' => [multipart([$html, "Content-Type: message/rfc822\r\n\r\n"
        . "From: sender@example.test\r\n" . multipart([qpHTML(NEEDLE)], 'inside-message')]),
        multipart([$changedHTML, "Content-Type: message/rfc822\r\n\r\n"
        . "From: sender@example.test\r\n" . multipart([qpHTML(NEEDLE)], 'inside-message')])],
    'attached-multipart' => [multipart([$html, $attachedMultipart]), multipart([$changedHTML, $attachedMultipart])],
    'attached-unsupported-html' => [multipart([$html, "Content-Type: multipart/mixed; boundary=attached\r\nContent-Disposition: attachment\r\n\r\n--attached\r\n"
        . "Content-Type: text/html\r\nContent-Transfer-Encoding: unsupported\r\n\r\n!!opaque!!\r\n--attached--\r\n"]),
        multipart([$changedHTML, "Content-Type: multipart/mixed; boundary=attached\r\nContent-Disposition: attachment\r\n\r\n--attached\r\n"
        . "Content-Type: text/html\r\nContent-Transfer-Encoding: unsupported\r\n\r\n!!opaque!!\r\n--attached--\r\n"])],
];
$reject = [
    // Valid MIME, but mailparse 3.2.0 treats a boundary prefix as a delimiter.
    // Reject the parser disagreement rather than rewrite misleading offsets.
    'unsupported-boundary-prefix' => multipart([$html, "Content-Type: text/plain\r\n\r\n--outer-not-a-delimiter\r\n"]),
    'missing-close' => str_replace("--outer--\r\n", '', $basic),
    'missing-inner-close' => multipart([str_replace("--inner--\r\n", '', multipart([$html], 'inner'))]),
    'wrong-close' => str_replace('--outer--', '--other--', $basic),
    'missing-boundary' => str_replace('; boundary="outer"', '', $basic),
    'duplicate-boundary' => str_replace('boundary="outer"', 'boundary="outer"; boundary="other"', $basic),
    'duplicate-content-type' => str_replace('Content-Type: text/html;', "Content-Type: text/plain\r\nContent-Type: text/html;", $basic),
    'duplicate-encoding' => str_replace('Content-Transfer-Encoding: base64', "Content-Transfer-Encoding: 7bit\r\nContent-Transfer-Encoding: base64", $basic),
    'boundary-reused' => multipart([multipart([$html])]),
    'delimiter-after-close' => $basic . "--outer\r\n" . $html . "\r\n--outer--\r\n",
    'invalid-base64' => multipart([str_replace(base64_encode(NEEDLE), '!!bad!!', $html)]),
    'qp-invalid-escape' => multipart([$html, qpHTML(NEEDLE . '=ZZ')]),
    'qp-truncated-escape' => multipart([qpHTML(NEEDLE . '=A')]),
    'qp-bare-lf' => multipart([qpHTML(NEEDLE . "\ninvalid")]),
    'qp-overlong-line' => multipart([qpHTML(str_repeat('x', 77))]),
    'qp-literal-binary' => multipart([qpHTML("caf\xe9 " . NEEDLE)]),
    'qp-trailing-space' => multipart([qpHTML(NEEDLE . ' ')]),
    'unsupported-display-encoding' => multipart(["Content-Type: text/html\r\nContent-Transfer-Encoding: binary\r\n\r\n" . NEEDLE]),
    '7bit-high-byte' => multipart([identityHTML("\xe9 " . NEEDLE)]),
    '7bit-default-high-byte' => multipart([identityHTML("\xe9 " . NEEDLE, null)]),
    '7bit-nul' => multipart([identityHTML(NEEDLE . "\x00")]),
    '8bit-nul' => multipart([identityHTML(NEEDLE . "\x00", '8bit')]),
    '7bit-bare-lf' => multipart([identityHTML(NEEDLE . "\nnext")]),
    '8bit-bare-cr' => multipart([identityHTML(NEEDLE . "\rnext", '8bit')]),
    '7bit-overlong-line' => multipart([identityHTML(str_repeat('x', 999))]),
    '8bit-overlong-line' => multipart([identityHTML(str_repeat('x', 999), '8bit')]),
    '7bit-boundary-injection' => multipart([identityHTML('--' . NEEDLE)], REPLACEMENT),
    '8bit-ancestor-boundary-injection' => multipart([multipart([identityHTML('--' . NEEDLE, '8bit')], 'inner')], REPLACEMENT),
    '7bit-late-invalid' => multipart([$html, identityHTML(NEEDLE . "\x00")]),
    'late-invalid-html' => multipart([$html, str_replace(base64_encode(NEEDLE), '!!bad!!', $html)]),
    'too-many-parts' => multipart(array_fill(0, 1001, 'Content-Type: text/plain' . "\r\n\r\nx")),
    'oversized-headers' => multipart([$html, "X-Large: " . str_repeat('x', 65536) . "\r\n\r\nx"]),
    'oversized-html' => multipart([html(str_repeat('x', 1 << 20) . NEEDLE)]),
    'total-replacement-limit' => multipart([html(str_repeat('x', 400000) . NEEDLE), html(str_repeat('x', 400000) . NEEDLE)]),
];
$nested = $html;
for ($i = 0; $i < 22; ++$i) {
    $nested = multipart([$nested], "depth-$i");
}
$reject['too-deep'] = $nested;
foreach ($cases as $name => [$source, $expected]) {
    try {
        check(rewrite($source) === ($expected ?? $source), 'Changed bytes outside expected HTML region');
    } catch (RuntimeException $error) {
        throw new RuntimeException("$name: " . $error->getMessage(), 0, $error);
    }
}
foreach ($reject as $name => $source) {
    try {
        rewrite($source, true);
    } catch (RuntimeException $error) {
        throw new RuntimeException("$name: " . $error->getMessage(), 0, $error);
    }
}
echo 'PASS: ' . (count($cases) + count($reject)) . " MIME corpus cases against the PHP SDK\n";
