<?php
declare(strict_types=1);
namespace MilterKit;

/** Bounded prefork service. Callback must finish a Session; errors never accept mail. */
final class Supervisor
{
    private bool $stopping = false;
    private array $children = [];
    private bool $started = false;
    private array $counters = ['requests_started'=>0, 'results_written'=>0, 'exchange_errors'=>0,
        'timeouts'=>0, 'workers_started'=>0, 'worker_abnormal_exits'=>0];

    public function __construct(private WorkerOptions $options) {}

    public function run(callable $policy): void
    {
        if ($this->started) { throw new \LogicException('Create a new supervisor for each service run'); }
        $this->started = true;
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            throw new \RuntimeException('Supervisor requires pcntl and posix');
        }
        $mask = umask(0077);
        $async = pcntl_async_signals();
        $term = pcntl_signal_get_handler(SIGTERM);
        $interrupt = pcntl_signal_get_handler(SIGINT);
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void { $this->stopping = true; });
        pcntl_signal(SIGINT, function (): void { $this->stopping = true; });
        try {
            $this->serve($policy);
        } finally {
            pcntl_signal(SIGTERM, $term);
            pcntl_signal(SIGINT, $interrupt);
            pcntl_async_signals($async);
            umask($mask);
        }
    }

    private function serve(callable $policy): void
    {
        $lease = new SocketLease($this->options->socket, $this->options->socketMode);
        $status = $this->options->socket . '.status.json';
        $crashes = [];
        $nextSpawn = 0;
        $managedStatus = false;
        try {
            if (file_exists($status) || is_link($status)) {
                $stat = lstat($status);
                if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > 16384) { throw new \RuntimeException('Unrelated worker state path'); }
                $record = StrictJson::object(file_get_contents($status));
                if (($record['version'] ?? null) !== 1 || ($record['token'] ?? null) !== $lease->token) { throw new \RuntimeException('Unrelated worker state record'); }
            }
            $managedStatus = true;
            while (!$this->stopping) {
                foreach (array_keys($this->children) as $pid) {
                    if (pcntl_waitpid($pid, $exit, WNOHANG) !== $pid) { continue; }
                    $this->events($this->children[$pid], hrtime(true));
                    fclose($this->children[$pid]['channel']);
                    unset($this->children[$pid]);
                    $this->log('worker_exit', ['worker' => $pid, 'status' => $exit]);
                    if (!pcntl_wifexited($exit) || pcntl_wexitstatus($exit) !== 0) {
                        $crashes[] = hrtime(true);
                        ++$this->counters['worker_abnormal_exits'];
                        if (pcntl_wifexited($exit) && pcntl_wexitstatus($exit) === 124) { ++$this->counters['timeouts']; }
                    }
                }
                $now = hrtime(true);
                foreach ($this->children as $pid => &$child) {
                    $this->events($child, $now);
                    if ($child['deadline'] !== null && $now >= $child['deadline']) {
                        $this->log('request_timeout', ['worker' => $pid]);
                        ++$this->counters['timeouts'];
                        posix_kill($pid, SIGKILL);
                        $child['deadline'] = null;
                    }
                }
                unset($child);
                $crashes = array_values(array_filter($crashes, fn(int $at): bool => $now - $at < $this->options->restartWindow * 1e9));
                if (count($crashes) >= $this->options->restartLimit) {
                    throw new \RuntimeException('Worker crash budget exhausted');
                }
                if (count($this->children) < $this->options->workers && $now >= $nextSpawn) {
                    $channels = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
                    if ($channels === false) { throw new \RuntimeException('Cannot create worker watchdog'); }
                    foreach ($channels as $channel) { stream_set_blocking($channel, false); }
                    $pid = pcntl_fork();
                    if ($pid === -1) {
                        foreach ($channels as $channel) { fclose($channel); }
                        throw new \RuntimeException('Cannot fork worker');
                    }
                    if ($pid === 0) {
                        // Keep the inherited lock: an orphaned generation must block a second master.
                        fclose($channels[0]);
                        foreach ($this->children as $child) { fclose($child['channel']); }
                        $this->children = [];
                        $this->work($lease->server, $channels[1], $policy);
                        exit(0);
                    }
                    fclose($channels[1]);
                    $this->children[$pid] = ['channel' => $channels[0], 'deadline' => null];
                    ++$this->counters['workers_started'];
                    $nextSpawn = $now + 100000000;
                    $this->log('worker_start', ['worker' => $pid]);
                }
                SocketLease::write($status, ['version' => 1, 'token' => $lease->token,
                    'master' => getmypid(), 'workers' => array_keys($this->children), 'expected' => $this->options->workers,
                    'updated_at' => time(), 'updated_mono' => hrtime(true), 'counters' => $this->counters]);
                usleep(100000);
            }
        } finally {
            $this->log('draining', ['workers' => count($this->children)]);
            foreach ($this->children as $pid => $_) { posix_kill($pid, SIGTERM); }
            $deadline = hrtime(true) + $this->options->graceSeconds * 1e9;
            while ($this->children !== [] && hrtime(true) < $deadline) {
                foreach (array_keys($this->children) as $pid) {
                    if (pcntl_waitpid($pid, $exit, WNOHANG) !== $pid) { continue; }
                    fclose($this->children[$pid]['channel']);
                    unset($this->children[$pid]);
                }
                usleep(10000);
            }
            foreach ($this->children as $pid => $_) { posix_kill($pid, SIGKILL); }
            foreach ($this->children as $pid => $child) { pcntl_waitpid($pid, $exit); fclose($child['channel']); }
            $this->children = [];
            // Only the master executes cleanup; children exit without returning through this finally.
            try {
                if ($managedStatus && is_file($status) && !is_link($status)) {
                    $current = StrictJson::object(file_get_contents($status));
                    if (($current['token'] ?? null) === $lease->token) { unlink($status); }
                }
            } finally {
                $lease->close();
                $this->log('stopped');
            }
        }
    }

    private function work($server, $watchdog, callable $policy): void
    {
        $this->stopping = false;
        pcntl_signal(SIGALRM, static function (): void { exit(124); }, false);
        for ($requests = 0; !$this->stopping && $requests < $this->options->maxRequests;) {
            $connection = @stream_socket_accept($server, 1);
            if ($connection === false) { continue; }
            stream_set_timeout($connection, $this->options->idleSeconds);
            try {
                for ($exchange = 0; !$this->stopping && $exchange < $this->options->maxExchanges
                    && $requests < $this->options->maxRequests; ++$exchange) {
                    $read = [$connection]; $write = $except = [];
                    if (@stream_select($read, $write, $except, $this->options->idleSeconds) !== 1) { break; }
                    if (@stream_socket_recvfrom($connection, 1, STREAM_PEEK) === '') { break; }
                    $started = hrtime(true);
                    ++$requests;
                    if (@stream_socket_sendto($watchdog, 'start') !== 5) { exit(125); }
                    pcntl_alarm($this->options->requestSeconds);
                    $complete = false;
                    try {
                        [$session, $commit] = Session::transaction(new Wire($connection), $this->options->source);
                        $policy($session);
                        $commit();
                        $complete = true;
                        $this->log('evaluation', ['id' => $session->metadata()['id'],
                            'duration_ms' => (hrtime(true) - $started) / 1e6]);
                    } finally {
                        pcntl_alarm(0);
                        $event = $complete ? 'done' : 'failed';
                        if (@stream_socket_sendto($watchdog, $event) !== strlen($event)) { exit(125); }
                    }
                }
            } catch (\Throwable $error) {
                if (!feof($connection)) { $this->log('evaluation_error', ['error' => get_class($error)]); }
            } finally {
                fclose($connection);
            }
        }
    }

    private function log(string $event, array $fields = []): void
    {
        fwrite(STDERR, json_encode(['event' => $event, 'pid' => getmypid()] + $fields, JSON_THROW_ON_ERROR) . "\n");
    }

    private function events(array &$child, int $now): void
    {
        while (($event = @stream_socket_recvfrom($child['channel'], 16)) !== false && $event !== '') {
            if ($event === 'start') {
                ++$this->counters['requests_started'];
                $child['deadline'] = $now + $this->options->requestSeconds * 1e9;
            } else {
                ++$this->counters[$event === 'done' ? 'results_written' : 'exchange_errors'];
                $child['deadline'] = null;
            }
        }
    }
}
