<?php
declare(strict_types=1);

use MilterKit\MimeRewriter;
use MilterKit\Session;
use MilterKit\Wire;

[$script, $socket, $root, $mode] = $argv + [null, '', '', 'mime'];
if (!str_starts_with($socket, '/') || file_exists($socket) || is_link($socket) || !is_dir($root)
    || !in_array($mode, ['mime', 'continue'], true)) {
    throw new InvalidArgumentException('Usage: worker.php unused-absolute-socket source-directory [mime|continue]');
}
$server = stream_socket_server('unix://' . $socket, $errno, $error);
if ($server === false || !chmod($socket, 0600)) {
    throw new RuntimeException('Cannot create policy socket');
}
$owned = lstat($socket);
register_shutdown_function(static function () use ($socket, $owned): void {
    clearstatcache(true, $socket);
    $current = @lstat($socket);
    if ($current !== false && $current['dev'] === $owned['dev'] && $current['ino'] === $owned['ino']) {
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
            $session = new Session(new Wire($connection), $root);
            $edits = [];
            $mutations = [];
            if ($mode === 'mime') {
                $input = $session->source();
                try {
                    $edits = MimeRewriter::plan($input, $session->metadata()['source']['size'],
                        static fn(string $html, array $part): string =>
                            str_replace('https://original.example.test/path', 'https://redirect.example.test/link', $html));
                } finally {
                    fclose($input);
                }
                $mutations[] = ['type' => 'add-header', 'header' => ['name' => 'X-Reference', 'value' => base64_encode(' yes')]];
            }
            $session->finish('continue', $mutations, $edits);
        }
    } catch (Throwable $error) {
        // No fallback result, partial response or implicit policy retry.
        if (!feof($connection)) {
            fwrite(STDERR, 'Policy: ' . $error->getMessage() . "\n");
        }
    } finally {
        fclose($connection);
    }
}
