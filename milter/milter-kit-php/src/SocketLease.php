<?php
declare(strict_types=1);
namespace MilterKit;

/** @internal Exclusive ownership and crash recovery of this managed socket only. */
final class SocketLease
{
    private $lock;
    private ?array $owned = null;
    public readonly string $token;
    public $server;

    public function __construct(private string $path, int $mode)
    {
        $parent = stat(dirname($path));
        if (($parent['mode'] & 0022) !== 0 || $parent['uid'] !== posix_geteuid()) {
            throw new \RuntimeException('Socket directory must be owned and not group/world writable');
        }
        $lockPath = $path . '.lock';
        clearstatcache();
        $before = @lstat($lockPath);
        if ($before !== false && ($before['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('Invalid socket lock file');
        }
        $this->lock = @fopen($lockPath, $before === false ? 'x+b' : 'r+b');
        if ($this->lock === false) { throw new \RuntimeException('Cannot open socket lock'); }
        $after = fstat($this->lock);
        if (($before !== false && ($before['ino'] !== $after['ino'] || $before['dev'] !== $after['dev']))
            || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            fclose($this->lock);
            throw new \RuntimeException('Socket already owned or lock replaced');
        }
        try {
            $marker = $path . '.owner.json';
            $previous = self::record($marker);
            $this->token = $previous['token'] ?? bin2hex(random_bytes(16));
            $current = @lstat($path);
            if ($current !== false) {
                if (($current['mode'] & 0170000) !== 0140000 || $previous === null
                    || $current['dev'] !== $previous['device'] || $current['ino'] !== $previous['inode']) {
                    throw new \RuntimeException('Refusing to replace unrelated socket path');
                }
                if (!unlink($path)) { throw new \RuntimeException('Cannot reclaim managed socket'); }
            }
            $this->server = @stream_socket_server('unix://' . $path, $errno, $error,
                STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 64]]));
            if ($this->server === false) { throw new \RuntimeException('Cannot bind worker socket'); }
            $this->owned = lstat($path);
            if (!chmod($path, $mode)) { throw new \RuntimeException('Cannot protect worker socket'); }
            self::write($marker, ['version' => 1, 'token' => $this->token,
                'device' => $this->owned['dev'], 'inode' => $this->owned['ino']]);
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private static function record(string $path): ?array
    {
        $stat = @lstat($path);
        if ($stat === false) { return null; }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > 1024) {
            throw new \RuntimeException('Invalid socket ownership record');
        }
        $record = StrictJson::object(file_get_contents($path));
        Wire::keys($record, ['version', 'token', 'device', 'inode']);
        if ($record['version'] !== 1 || !is_string($record['token'])
            || !preg_match('/^[0-9a-f]{32}$/D', $record['token'])
            || !is_int($record['device']) || !is_int($record['inode'])) {
            throw new \RuntimeException('Invalid socket ownership record');
        }
        return $record;
    }

    public static function write(string $path, array $record): void
    {
        $temp = $path . '.tmp-' . bin2hex(random_bytes(8));
        $output = fopen($temp, 'x+b');
        try {
            $bytes = json_encode($record, JSON_THROW_ON_ERROR);
            if (fwrite($output, $bytes) !== strlen($bytes) || !fflush($output) || !rename($temp, $path)) {
                throw new \RuntimeException('Cannot publish worker state');
            }
        } finally {
            fclose($output);
            if (is_file($temp)) { unlink($temp); }
        }
    }

    public function close(): void
    {
        if (is_resource($this->server)) { fclose($this->server); }
        clearstatcache(true, $this->path);
        $current = @lstat($this->path);
        if ($this->owned !== null && $current !== false
            && $current['dev'] === $this->owned['dev'] && $current['ino'] === $this->owned['ino']) {
            unlink($this->path);
        }
        // Stable lock/owner records survive restarts; never unlink a live lock inode.
        if (is_resource($this->lock)) { fclose($this->lock); }
    }
}
