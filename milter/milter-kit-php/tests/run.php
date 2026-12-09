<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';

use MilterKit\Compatibility;
use MilterKit\MimeRewriter;
use MilterKit\Session;
use MilterKit\StrictJson;
use MilterKit\Supervisor;
use MilterKit\Wire;
use MilterKit\WorkerOptions;

$checks = 0;
function check(bool $condition): void {
    global $checks;
    ++$checks;
    if (!$condition) { throw new RuntimeException('Check failed: ' . $checks); }
}
function fails(callable $fn, string $type, ?string $message = null): void {
    try {
        $fn();
    } catch (Throwable $error) {
        if ($error::class !== $type || ($message !== null && $error->getMessage() !== $message)) {
            throw new RuntimeException(
                'Expected ' . $type . ($message === null ? '' : ': ' . $message)
                . ', got ' . $error::class . ': ' . $error->getMessage(),
                0,
                $error,
            );
        }
        check(true);
        return;
    }
    throw new RuntimeException('Expected ' . $type . ($message === null ? '' : ': ' . $message));
}
check(Compatibility::WIRE_VERSION === 2);
$options = new WorkerOptions(socket: __DIR__.'/policy.sock', source: __DIR__, workers: 2, requestSeconds: 3,
    idleSeconds: 5, maxExchanges: 100, maxRequests: 1000, graceSeconds: 5, socketMode: 0600,
    restartLimit: 20, restartWindow: 60);
check(is_callable([new Supervisor($options), 'run']) && is_callable([MimeRewriter::class, 'plan']) && $options->workers === 2);

foreach (['{"a":1,"a":2}', '{"a":{"x":1,"x":2}}', '{"a":1,"\\u0061":2}'] as $json) {
    fails(static fn() => StrictJson::object($json), RuntimeException::class, 'Duplicate JSON key');
}
foreach (['[]', 'null'] as $json) {
    fails(static fn() => StrictJson::object($json), RuntimeException::class, 'Expected JSON object');
}
fails(static fn() => StrictJson::object('{'), JsonException::class);
fails(static fn() => StrictJson::object(str_repeat('{"x":', 40) . '0' . str_repeat('}', 40)), JsonException::class);
foreach (['quote"', 'backslash\\', "\n", 'comma,:{}[]', 'unicode-é', '0', ''] as $key) {
    $json = json_encode([$key => ['a' => 'escaped"\\', 'b' => [null, true, 1.5]]], JSON_FORCE_OBJECT);
    check(StrictJson::object($json) === json_decode($json, true));
    $encoded = json_encode($key);
    fails(static fn() => StrictJson::object('{' . $encoded . ':1,' . $encoded . ':2}'), RuntimeException::class, 'Duplicate JSON key');
}
foreach ([
    [pack('N', 0), 'IPC frame exceeds limit'],
    [pack('N', 262145), 'IPC frame exceeds limit'],
    [pack('N', 10) . '{}', 'Truncated or timed-out IPC read'],
] as [$bytes, $message]) {
    $input = fopen('php://temp', 'w+b');
    fwrite($input, $bytes);
    rewind($input);
    fails(static fn() => (new Wire($input))->receive(), RuntimeException::class, $message);
    fclose($input);
}
check(StrictJson::object(json_encode(['a' => [['b' => 'x;"y']], 'c' => new stdClass()]))['a'][0]['b'] === 'x;"y');
$stream = fopen('php://temp', 'w+b');
$wire = new Wire($stream, 262144);
$request = ['version' => 2, 'id' => str_repeat('a', 32), 'type' => 'evaluate', 'context' => new stdClass(),
    'message' => ['sender' => '', 'recipients' => [], 'headers' => [], 'leading_space' => true],
    'source' => ['size' => 10, 'body_offset' => 2]];
$wire->send($request);
rewind($stream);
$session = new Session($wire, '/not-used', 26214400, 1048576);
check($session->metadata()['source']['size'] === 10);
check(!$session->isComplete());
fails(static fn() => $session->finish('reject', [['type'=>'add-header']]), LogicException::class, 'Invalid result or session state');
$position = ftell($stream);
$session->finish();
check($session->isComplete());
fseek($stream, $position);
$reply = $wire->receive();
check($reply['type'] === 'result' && $reply['patches'] === [] && $reply['payload_bytes'] === 0);
fails(static fn() => $session->source(), LogicException::class, 'Source may be requested once before result');
fails(static fn() => $session->finish(), LogicException::class, 'Invalid result or session state');
fclose($stream);
foreach ([
    ['version', 1, 'Invalid evaluation envelope'],
    ['id', '../source', 'Invalid evaluation envelope'],
    ['type', 'body', 'Invalid evaluation envelope'],
    ['source', null, 'Invalid object/list shape'],
    ['context', [], 'Invalid object/list shape'],
    ['message', ['sender' => '', 'recipients' => new stdClass(), 'headers' => [], 'leading_space' => true], 'Invalid object/list shape'],
    ['extra', true, 'Missing or unknown IPC field'],
] as [$key, $value, $message]) {
    $invalid = $request;
    $invalid[$key] = $value;
    $stream = fopen('php://temp', 'w+b');
    $wire = new Wire($stream);
    $wire->send($invalid);
    rewind($stream);
    fails(static fn() => new Session($wire, '/not-used'), RuntimeException::class, $message);
    fclose($stream);
}
// Preload a duplex transcript for a source request.
function sourceSession($stream, array $request, string $root, string $name): Session {
    $wire = new Wire($stream);
    $wire->send($request);
    // Session writes need_body before reading the offer, so reserve its bytes.
    $wire->send(['version' => 2, 'id' => $request['id'], 'type' => 'need_body']);
    $wire->send(['version' => 2, 'id' => $request['id'], 'type' => 'body', 'file' => ['name' => $name]]);
    rewind($stream);
    return new Session($wire, $root);
}

$root = sys_get_temp_dir() . '/milter-sdk-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$name = 'message-' . str_repeat('b', 32) . '.eml';
$link = 'message-' . str_repeat('c', 32) . '.eml';
$missing = 'message-' . str_repeat('d', 32) . '.eml';
try {
    check(file_put_contents($root . '/' . $name, "\r\noriginal") === 10);
    check(symlink($name, $root . '/' . $link));
    foreach ([
        [$missing, 10, 'Source is not a regular file'],
        [$link, 10, 'Source is not a regular file'],
        [$name, 11, 'Source changed or has wrong size'],
    ] as [$offeredName, $size, $message]) {
        $offerRequest = $request;
        $offerRequest['source']['size'] = $size;
        $stream = fopen('php://temp', 'w+b');
        try {
            $session = sourceSession($stream, $offerRequest, $root, $offeredName);
            fails(static fn() => $session->source(), RuntimeException::class, $message);
            check(!$session->isComplete());
            fails(static fn() => $session->finish(), LogicException::class, 'Invalid result or session state');
        } finally {
            fclose($stream);
        }
    }

    $stream = fopen('php://temp', 'w+b');
    $session = sourceSession($stream, $request, $root, $name);
    $source = $session->source();
    check(stream_get_contents($source) === "\r\noriginal");
    fclose($source);
    fails(static fn() => $session->source(), LogicException::class, 'Source may be requested once before result');
    foreach ([[[0, 1, 'bad']], [[2, 2, 'a'], [2, 2, 'b']], [[2, 2, '']]] as $edits) {
        fails(static fn() => $session->finish('continue', [], $edits), InvalidArgumentException::class, 'Unordered or out-of-bounds edit');
    }
    $position = ftell($stream);
    $session->finish('continue', [], [[2, 10, 'reference']]);
    fseek($stream, $position);
    $response = new Wire($stream);
    check($response->receive()['payload_bytes'] === 9);
    check($response->read(9) === 'reference');
    fclose($stream);
} finally {
    if (is_link($root . '/' . $link)) { unlink($root . '/' . $link); }
    unlink($root . '/' . $name);
    rmdir($root);
}
echo "PASS: $checks SDK checks\n";
$vectorPath = dirname(__DIR__, 2) . '/milter-kit-go/contracts/vectors.json';
$vectors = json_decode(file_get_contents($vectorPath), true, 32, JSON_THROW_ON_ERROR);
foreach ($vectors['results'] as $expected) {
    $stream = fopen('php://temp', 'w+b');
    $wire = new Wire($stream);
    $request = $vectors['request'];
    $request['context'] = new stdClass();
    $wire->send($request);
    rewind($stream);
    $session = new Session($wire, '/unused');
    $position = ftell($stream);
    $session->finish($expected['decision']);
    fseek($stream, $position);
    check($wire->receive() === $expected);
    fclose($stream);
}
echo "PASS: shared baseline decision vectors\n";
