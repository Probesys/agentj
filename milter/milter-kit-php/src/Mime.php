<?php

declare(strict_types=1);

require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/transfer.php';

// PECL mailparse scans the source stream in C and provides part byte ranges.
// Only the requested HTML is decoded. Unchanged MIME ranges are copied raw;
// the extension does not supply an RFC 5322 message serializer.
function mimeRewritePlan($input, int $size, callable $rewrite, int $maxMessage): array
{
    if ($size < 2 || $size > $maxMessage) {
        throw new RuntimeException('MIME source outside limits');
    }
    $mime = mailparse_msg_create();
    try {
        rewind($input);
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            if ($chunk === false) {
                throw new RuntimeException('Cannot read MIME input');
            }
            if ($chunk !== '' && !mailparse_msg_parse($mime, $chunk)) {
                throw new RuntimeException('Native MIME parse failed');
            }
            // Stop index growth during parsing rather than discovering an
            // adversarial part count only after the entire message was read.
            // Overshoot remains limited to one 64 KiB parse chunk; the worker
            // must still run under process/container resource limits.
            $structure = mailparse_msg_get_structure($mime);
            if (count($structure) > 1000) {
                throw new RuntimeException('MIME part count exceeds limit while parsing');
            }
            foreach ($structure as $partID) {
                if (substr_count($partID, '.') > 20) {
                    throw new RuntimeException('MIME nesting exceeds limit while parsing');
                }
            }
        }
        // Validate the complete structure before even an "unchanged" reply.
        // A mailparse index alone does not prove multipart delimiters close.
        $parts = validateMimeIndex($mime, $input, $size);
        $edits = [];
        $replacementBytes = 0;
        $outputSize = $size;
        $opaque = [];
        foreach ($parts as $partID => $data) {
            $partID = (string) $partID;
            $separator = strrpos($partID, '.');
            $parent = $separator === false ? '' : substr($partID, 0, $separator);
            $type = strtolower($data['content-type'] ?? '');
            $disposition = strtolower($data['content-disposition'] ?? '');
            // Propagate opacity once per part, rather than comparing every ID
            // against every protected prefix. Attached multipart subtrees count.
            $opaque[$partID] = ($opaque[$parent] ?? false)
                || in_array($type, ['multipart/signed', 'multipart/encrypted', 'application/pkcs7-mime',
                    'application/x-pkcs7-mime', 'message/rfc822', 'message/global'], true)
                || ($disposition !== '' && $disposition !== 'inline')
                || isset($data['disposition-filename']) || isset($data['content-name']);
            if ($opaque[$partID] || $type !== 'text/html') {
                continue;
            }
            // RFC 2045 defaults an absent CTE to 7bit. mailparse's metadata
            // defaults to 8bit, so use the validated source header instead.
            $encoding = strtolower(trim($data['headers']['content-transfer-encoding'] ?? '7bit'));
            $start = $data['starting-pos-body'] ?? -1;
            $end = $data['ending-pos-body'] ?? -1;
            if (!is_int($start) || !is_int($end) || $start < 0 || $end < $start || $end > $size || $end - $start > (1 << 20)) {
                throw new RuntimeException('Invalid MIME part range');
            }
            fseek($input, $start);
            $encoded = mimeReadExactly($input, $end - $start);
            $html = decodeDisplayHTML($encoded, $encoding);
            $new = $rewrite($html, $data);
            if (!is_string($new) || strlen($new) > (1 << 20)) {
                throw new RuntimeException('Policy returned invalid or oversized HTML');
            }
            if ($new !== $html) {
                $replacement = encodeDisplayHTML($new, $encoding, $encoded);
                if ($encoding === '7bit' || $encoding === '8bit') {
                    validateDisplayBoundaries($replacement, $parts, $partID);
                }
                $replacementBytes += strlen($replacement);
                $outputSize += strlen($replacement) - ($end - $start);
                if ($replacementBytes > (1 << 20) || $outputSize > $maxMessage) {
                    throw new RuntimeException('MIME replacements exceed total size limit');
                }
                $edits[] = [$start, $end, $replacement];
            }
        }
        usort($edits, static fn($a, $b) => $a[0] <=> $b[0]);
        $previous = 0;
        foreach ($edits as [$start, $end, $replacement]) {
            if ($start < $previous) { throw new RuntimeException('Overlapping MIME edits'); }
            $previous = $end;
        }
        return $edits;
    } finally {
        mailparse_msg_free($mime);
    }
}

function mimeReadExactly($input, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = fread($input, min(65536, $length - strlen($result)));
        if ($chunk === false || $chunk === '') { throw new RuntimeException('Truncated MIME part'); }
        $result .= $chunk;
    }
    return $result;
}
