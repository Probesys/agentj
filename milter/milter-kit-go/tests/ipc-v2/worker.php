<?php

declare(strict_types=1);

$sdkRoot = dirname(__DIR__, 3) . '/milter-kit-php';
require $sdkRoot . '/autoload.php';
// Exercise the real SDK for positive MIME conformance.
if (($argv[3] ?? '') === 'mime') {
    require __DIR__ . '/sdk-worker.php';
    exit(0);
}

// Standalone conformity fixture, NOT a general MIME/business policy engine.
// No Composer package, sibling repository or application is needed.
const FRAME_LIMIT = 262144;
const SOURCE_LIMIT = 26214400;

final class EndOfConnection extends RuntimeException {}

function readExact($stream, int $length, bool $cleanEOF = false): string
{
    $bytes = '';
    while (strlen($bytes) < $length) {
        $chunk = fread($stream, min(65536, $length - strlen($bytes)));
        if ($chunk === false || $chunk === '') {
            if ($cleanEOF && $bytes === '' && feof($stream)) {
                throw new EndOfConnection();
            }
            throw new RuntimeException('Truncated IPC frame');
        }
        $bytes .= $chunk;
    }
    return $bytes;
}

function writeExact($stream, string $bytes): void
{
    $offset = 0;
    while ($offset < strlen($bytes)) {
        $written = fwrite($stream, substr($bytes, $offset, 65536));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Short IPC write');
        }
        $offset += $written;
    }
}

function frame($stream, array $value): void
{
    $json = json_encode($value, JSON_THROW_ON_ERROR);
    if (strlen($json) > FRAME_LIMIT) {
        throw new RuntimeException('Outgoing frame exceeds limit');
    }
    writeExact($stream, pack('N', strlen($json)) . $json);
}

function readFrame($stream): array
{
    $length = unpack('N', readExact($stream, 4, true))[1];
    if ($length < 1 || $length > FRAME_LIMIT) {
        throw new RuntimeException('Incoming frame exceeds limit');
    }
    $value = \MilterKit\StrictJson::object(readExact($stream, $length));
    if (!is_array($value) || array_is_list($value)) {
        throw new RuntimeException('Expected IPC object');
    }
    return $value;
}

function requireKeys(array $value, array $keys): void
{
    $actual = array_keys($value);
    sort($actual);
    sort($keys);
    if ($actual !== $keys) {
        throw new RuntimeException('Missing or unknown IPC field');
    }
}

function evaluate($connection, string $root, string $policy): void
{
    $request = readFrame($connection);
    requireKeys($request, ['version', 'id', 'type', 'context', 'message', 'source']);
    if ($request['version'] !== 2 || $request['type'] !== 'evaluate'
        || !is_string($request['id']) || !preg_match('/^[0-9a-f]{32}$/D', $request['id'])
        || !is_array($request['source']) || !is_array($request['message'])
    ) {
        throw new RuntimeException('Invalid evaluation envelope');
    }
    requireKeys($request['source'], ['size', 'body_offset']);
    requireKeys($request['message'], ['sender', 'recipients', 'headers', 'leading_space']);
    $source = $request['source'];
    if (!is_int($source['size']) || !is_int($source['body_offset']) || $source['size'] > SOURCE_LIMIT
        || $source['body_offset'] < 2 || $source['body_offset'] > $source['size']
        || !is_string($request['message']['sender']) || !is_bool($request['message']['leading_space'])
        || !is_array($request['message']['recipients']) || !array_is_list($request['message']['recipients'])
        || !is_array($request['message']['headers']) || !array_is_list($request['message']['headers'])
    ) {
        throw new RuntimeException('Invalid message metadata');
    }
    foreach ($request['message']['recipients'] as $recipient) {
        if (!is_string($recipient)) {
            throw new RuntimeException('Invalid recipient');
        }
    }
    foreach ($request['message']['headers'] as $header) {
        if (!is_array($header)) {
            throw new RuntimeException('Invalid header');
        }
        requireKeys($header, ['name', 'value']);
        if (!is_string($header['name']) || !is_string($header['value']) || base64_decode($header['value'], true) === false) {
            throw new RuntimeException('Invalid header encoding');
        }
    }
    $base = ['version' => 2, 'id' => $request['id']];
    $result = $base + ['type' => 'result', 'decision' => 'continue', 'mutations' => [], 'patches' => [], 'payload_bytes' => 0];
    if (in_array($policy, ['accept', 'reject', 'tempfail', 'discard'], true)) {
        $result['decision'] = $policy;
    }
    if (in_array($policy, ['headers', 'patch-headers'], true)) {
        $result['mutations'][] = ['type' => 'add-header', 'header' => ['name' => 'X-Reference', 'value' => base64_encode(' yes')]];
    }
    if ($policy === 'wrong-id') {
        $result['id'] = 'wrong';
    }
    if ($policy === 'disconnect') {
        throw new EndOfConnection();
    }
    if ($policy === 'delay') {
        usleep(300000);
    }
    if (in_array($policy, ['patch', 'patch-headers', 'body-unchanged', 'partial-payload'], true)) {
        frame($connection, $base + ['type' => 'need_body']);
        $offer = readFrame($connection);
        requireKeys($offer, ['version', 'id', 'type', 'file']);
        if ($offer['version'] !== 2 || $offer['id'] !== $request['id'] || $offer['type'] !== 'body' || !is_array($offer['file'])) {
            throw new RuntimeException('Invalid source offer');
        }
        requireKeys($offer['file'], ['name']);
        $name = $offer['file']['name'];
        if (!is_string($name) || !preg_match('/^message-[0-9a-f]{32}\.eml$/D', $name)) {
            throw new RuntimeException('Invalid source basename');
        }
        $path = $root . '/' . $name;
        $before = lstat($path);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('Source is not a regular file');
        }
        $input = fopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open source');
        }
        try {
            $stat = fstat($input);
            if ($stat['dev'] !== $before['dev'] || $stat['ino'] !== $before['ino'] || $stat['size'] !== $source['size']) {
                throw new RuntimeException('Source changed or has wrong size');
            }
            // Fixture policy only: replace one sentinel in a small BODY. This
            // deliberately does not claim to select arbitrary MIME display parts.
            if ($source['size'] - $source['body_offset'] > 65536 || fseek($input, $source['body_offset']) !== 0) {
                throw new RuntimeException('Reference fixture body outside limits');
            }
            $body = readExact($input, $source['size'] - $source['body_offset']);
        } finally {
            fclose($input);
        }
        if ($policy !== 'body-unchanged') {
            $offset = strpos($body, 'original');
            if ($offset === false) {
                throw new RuntimeException('Reference sentinel absent');
            }
            $result['patches'][] = ['start' => $source['body_offset'] + $offset,
                'end' => $source['body_offset'] + $offset + 8, 'length' => 9];
            $result['payload_bytes'] = 9;
            frame($connection, $result);
            writeExact($connection, $policy === 'partial-payload' ? 'ref' : 'reference');
            if ($policy === 'partial-payload') {
                throw new EndOfConnection();
            }
            return;
        }
    }
    frame($connection, $result);
}

[$script, $socket, $root, $policy] = $argv + [null, '', '', ''];
$policies = ['continue', 'accept', 'reject', 'tempfail', 'discard', 'headers', 'body-unchanged', 'patch', 'patch-headers',
    'wrong-id', 'disconnect', 'delay', 'partial-payload'];
if (!str_starts_with($socket, '/') || !is_dir($root) || file_exists($socket) || !in_array($policy, $policies, true)) {
    throw new InvalidArgumentException('Expected unused absolute socket, shared directory and reference policy');
}
$server = stream_socket_server('unix://' . $socket, $errno, $error);
if ($server === false || !chmod($socket, 0600)) {
    throw new RuntimeException('Cannot create reference socket');
}
$ownedSocket = lstat($socket);
register_shutdown_function(static function () use ($socket, $ownedSocket): void {
    $current = @lstat($socket);
    if ($current !== false && $current['dev'] === $ownedSocket['dev'] && $current['ino'] === $ownedSocket['ino']) {
        unlink($socket);
    }
});
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static fn() => exit(0));
    pcntl_signal(SIGINT, static fn() => exit(0));
}
fwrite(STDOUT, "READY\n");
while (($connection = @stream_socket_accept($server, -1)) !== false) {
    stream_set_timeout($connection, 2);
    try {
        for ($exchange = 0; $exchange < 100; ++$exchange) {
            evaluate($connection, $root, $policy);
        }
    } catch (EndOfConnection) {
        // Clean closure or intentional fault-injection fixture.
    } catch (Throwable $error) {
        fwrite(STDERR, 'IPC reference: ' . $error->getMessage() . "\n");
    } finally {
        fclose($connection);
    }
}
