<?php
declare(strict_types=1);

namespace MilterKit;

/** One connection, no retries. The caller owns and closes the stream. */
final class Wire
{
    public function __construct(private $stream, private int $frameLimit = 262144)
    {
        if (!is_resource($stream) || $frameLimit < 1) {
            throw new \InvalidArgumentException('Expected stream and positive frame limit');
        }
    }

    public function read(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = fread($this->stream, min(65536, $length - strlen($bytes)));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('Truncated or timed-out IPC read');
            }
            $bytes .= $chunk;
        }
        return $bytes;
    }

    public function write(string $bytes): void
    {
        for ($offset = 0; $offset < strlen($bytes); $offset += $written) {
            $written = fwrite($this->stream, substr($bytes, $offset, 65536));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Short or timed-out IPC write');
            }
        }
    }

    public function receive(?callable $checkShape = null): array
    {
        $length = unpack('N', $this->read(4))[1];
        if ($length < 1 || $length > $this->frameLimit) {
            throw new \RuntimeException('IPC frame exceeds limit');
        }
        return StrictJson::object($this->read($length), $checkShape);
    }

    public function send(array $value): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        if (strlen($json) > $this->frameLimit) {
            throw new \RuntimeException('IPC frame exceeds limit');
        }
        $this->write(pack('N', strlen($json)) . $json);
    }

    public static function keys(array $value, array $expected): void
    {
        $actual = array_keys($value);
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new \RuntimeException('Missing or unknown IPC field');
        }
    }
}
