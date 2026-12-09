<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';
try {
    $socket = $argv[1] ?? '';
    $state = MilterKit\StrictJson::object(file_get_contents($socket . '.status.json'));
    $age=hrtime(true)-$state['updated_mono'];
    if ($state['version'] !== 1 || $age < 0 || $age > 5000000000 || count($state['workers']) !== $state['expected'] || !posix_kill($state['master'], 0)
        || (lstat($socket)['mode'] & 0170000) !== 0140000) { exit(1); }
    foreach ($state['workers'] as $pid) { if (!posix_kill($pid, 0)) { exit(1); } }
} catch (Throwable) { exit(1); }
