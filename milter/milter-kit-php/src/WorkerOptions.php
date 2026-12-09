<?php
declare(strict_types=1);
namespace MilterKit;

/** Process bounds, separate from the IPC wire format. Linux/Unix + pcntl. */
final class WorkerOptions
{
    public function __construct(
        public readonly string $socket,
        public readonly string $source,
        public readonly int $workers = 4,
        public readonly int $requestSeconds = 10,
        public readonly int $idleSeconds = 5,
        public readonly int $maxExchanges = 100,
        public readonly int $maxRequests = 1000,
        public readonly int $graceSeconds = 15,
        public readonly int $socketMode = 0600,
        public readonly int $restartLimit = 20,
        public readonly int $restartWindow = 60,
    ) {
        if (!str_starts_with($socket, '/') || !is_dir(dirname($socket)) || !is_dir($source)
            || $workers < 1 || $workers > 64 || $requestSeconds < 1 || $requestSeconds > 300
            || $idleSeconds < 1 || $idleSeconds > 300 || $maxExchanges < 1 || $maxExchanges > 100000
            || $maxRequests < 1 || $maxRequests > 100000 || $graceSeconds < 1 || $graceSeconds > 300
            || !in_array($socketMode, [0600, 0660], true) || $restartLimit < 1 || $restartLimit > 1000
            || $restartWindow < 1 || $restartWindow > 3600) {
            throw new \InvalidArgumentException('Invalid worker options');
        }
    }
}
