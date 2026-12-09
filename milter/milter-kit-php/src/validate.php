<?php

declare(strict_types=1);

// mailparse indexes parts even when a multipart has no closing delimiter.
// Check the raw delimiter lines against its index before trusting any offsets.
// Indexed child bodies are seeked over: large attachments are not scanned twice.
function validateMimeIndex($mime, $input, int $size): array
{
    $ids = mailparse_msg_get_structure($mime);
    if ($ids === [] || count($ids) > 1000 || $ids[0] !== '1') {
        throw new RuntimeException('Invalid MIME part count or root');
    }
    $parts = [];
    $children = [];
    $headerBytes = 0;
    foreach ($ids as $id) {
        if (!preg_match('/^1(?:\.[1-9][0-9]*)*$/D', $id) || substr_count($id, '.') > 20 || isset($parts[$id])) {
            throw new RuntimeException('Invalid MIME part identifier or depth');
        }
        $data = mailparse_msg_get_part_data(mailparse_msg_get_part($mime, $id));
        foreach (['starting-pos', 'starting-pos-body', 'ending-pos-body', 'ending-pos'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field])) {
                throw new RuntimeException('Missing MIME part position');
            }
        }
        if ($data['starting-pos'] < 0 || $data['starting-pos'] > $data['starting-pos-body']
            || $data['starting-pos-body'] > $data['ending-pos-body']
            || $data['ending-pos-body'] > $data['ending-pos'] || $data['ending-pos'] > $size
        ) {
            throw new RuntimeException('Invalid MIME part positions');
        }
        $length = $data['starting-pos-body'] - $data['starting-pos'];
        $headerBytes += $length;
        if ($length > 65536 || $headerBytes > (1 << 20)) {
            throw new RuntimeException('MIME headers exceed limit');
        }
        validateMimeHeaders($data['headers'] ?? []);
        if ($id === '1') {
            if ($data['starting-pos'] !== 0 || $data['ending-pos'] !== $size) {
                throw new RuntimeException('Incomplete MIME root');
            }
        } else {
            $parent = substr($id, 0, strrpos($id, '.'));
            if (!isset($parts[$parent]) || $data['starting-pos'] < $parts[$parent]['starting-pos-body']
                || $data['ending-pos'] > $parts[$parent]['ending-pos-body']
            ) {
                throw new RuntimeException('MIME child outside its parent');
            }
            $children[$parent][] = [$data['starting-pos'], $data['ending-pos']];
        }
        $parts[$id] = $data;
    }
    foreach ($parts as $id => $data) {
        if (in_array(strtolower($data['content-type'] ?? ''), ['message/rfc822', 'message/global'], true)) {
            // The encapsulated message remains opaque to rewriting. mailparse
            // may expose its one root; never accept multiple or external roots.
            $nested = $children[$id] ?? [];
            if (count($nested) > 1 || ($nested !== [] && ($nested[0][0] !== $data['starting-pos-body']
                || $nested[0][1] !== $data['ending-pos-body']))) {
                throw new RuntimeException('Invalid encapsulated message root');
            }
            continue;
        }
        if (!str_starts_with(strtolower($data['content-type'] ?? ''), 'multipart/')) {
            if (isset($children[$id])) {
                throw new RuntimeException('MIME children in non-multipart part');
            }
            continue;
        }
        $boundary = $data['content-boundary'] ?? null;
        // RFC 2046 bchars, at most 70 octets and no trailing space.
        if (!is_string($boundary) || !preg_match("/^[A-Za-z0-9'()+_,.\/ :=?-]{0,69}[A-Za-z0-9'()+_,.\/:=?-]$/D", $boundary)) {
            throw new RuntimeException('Missing or invalid MIME boundary');
        }
        validateMultipartDelimiters($input, $data['starting-pos-body'], $data['ending-pos-body'], $boundary, $children[$id] ?? []);
    }
    return $parts;
}

function validateMimeHeaders(array $headers): void
{
    foreach (['content-type', 'content-disposition', 'content-transfer-encoding', 'mime-version'] as $name) {
        if (!isset($headers[$name])) {
            continue;
        }
        $value = $headers[$name];
        if (!is_string($value) || strlen($value) > 65536) {
            throw new RuntimeException('Duplicate or oversized MIME header');
        }
        if ($name !== 'content-type' && $name !== 'content-disposition') {
            if (!preg_match('/^[A-Za-z0-9.\-]+$/D', trim($value))) {
                throw new RuntimeException('Ambiguous MIME header value');
            }
            continue;
        }
        $token = '[!#$%&\x27*+.^_`|\x7e0-9A-Za-z\-]+';
        $primary = $name === 'content-type' ? "$token/$token" : $token;
        if (!preg_match("~^\\s*$primary\\s*~", $value, $match)) {
            throw new RuntimeException('Invalid MIME media type or disposition');
        }
        $offset = strlen($match[0]);
        $seen = [];
        // Anchored scanning, no splitting on semicolons inside quoted strings.
        $parameter = '~\\G;\\s*(' . $token . ')\\s*=\\s*("(?:[^"\\\\\r\n]|\\\\[^\r\n])*"|' . $token . ')\\s*~';
        while ($offset < strlen($value)) {
            if (!preg_match($parameter, $value, $match, 0, $offset)) {
                throw new RuntimeException('Invalid MIME parameter');
            }
            $key = strtolower($match[1]);
            if (isset($seen[$key])) {
                throw new RuntimeException('Duplicate MIME parameter');
            }
            $seen[$key] = true;
            $offset += strlen($match[0]);
        }
    }
}

// An identity-encoded rewrite can create an enclosing delimiter even without
// inserting a newline (for example when a URL follows leading "--"). Preserve
// the CTE and refuse that proposal instead of silently changing MIME structure.
function validateDisplayBoundaries(string $html, array $parts, string $partID): void
{
    while (($separator = strrpos($partID, '.')) !== false) {
        $partID = substr($partID, 0, $separator);
        $boundary = $parts[$partID]['content-boundary'] ?? null;
        if (is_string($boundary) && (str_starts_with($html, '--' . $boundary)
            || strpos($html, "\r\n--" . $boundary) !== false)) {
            // Refuse prefixes too: mailparse may treat them as delimiters even
            // where the RFC grammar would not. No output reparse is needed.
            throw new RuntimeException('HTML rewrite would expose a MIME boundary');
        }
    }
}

function validateMultipartDelimiters($input, int $start, int $end, string $boundary, array $children): void
{
    if (fseek($input, $start) !== 0) {
        throw new RuntimeException('Cannot seek to multipart body');
    }
    $marker = '--' . $boundary;
    $seen = 0;
    $closed = false;
    $atLineStart = true;
    while (($position = ftell($input)) < $end) {
        // fgets is bounded even when an attachment uses one enormous encoded line.
        $line = fgets($input, min(8192, $end - $position + 1));
        if ($line === false || $line === '') {
            throw new RuntimeException('Truncated multipart body');
        }
        if ($atLineStart && str_starts_with($line, $marker)) {
            $suffix = substr($line, strlen($marker));
            $closing = str_starts_with($suffix, '--');
            if ($closing) {
                $suffix = substr($suffix, 2);
            }
            if (preg_match('/^[ \t]*(?:\r\n)?$/D', $suffix)) {
                if (!str_ends_with($line, "\r\n") && ftell($input) !== $end) {
                    throw new RuntimeException('Malformed MIME delimiter line');
                }
                if ($closed) {
                    throw new RuntimeException('MIME delimiter after closing boundary');
                }
                if ($closing) {
                    $closed = true;
                } else {
                    if (!isset($children[$seen]) || $children[$seen][0] !== ftell($input)) {
                        throw new RuntimeException('MIME boundary does not match indexed child');
                    }
                    $childEnd = $children[$seen][1];
                    ++$seen;
                    // mailparse already scanned the payload. Only inspect raw
                    // framing here; each multipart child is validated separately.
                    if ($childEnd <= ftell($input) || fseek($input, $childEnd - 1) !== 0) {
                        throw new RuntimeException('Empty or invalid MIME child range');
                    }
                    $atLineStart = fread($input, 1) === "\n";
                    continue;
                }
            }
        }
        $atLineStart = str_ends_with($line, "\n");
    }
    if (!$closed || $seen === 0 || $seen !== count($children)) {
        throw new RuntimeException('Unclosed multipart or missing MIME child');
    }
}
