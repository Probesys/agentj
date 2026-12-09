<?php
declare(strict_types=1);

namespace MilterKit;

/** A single evaluation. Never reuse after failure. Source streams are caller-owned. */
final class Session
{
    private array $request;
    private bool $requested = false;
    private bool $finished = false;
    private bool $complete = false;
    private bool $deferred = false;
    private ?array $pending = null;

    public function __construct(private Wire $wire, private string $root, private int $sourceLimit = 26214400,
        private int $payloadLimit = 1048576)
    {
        if ($sourceLimit < 2 || $payloadLimit < 0) {
            throw new \InvalidArgumentException('Invalid source/payload limits');
        }
        $this->request = $wire->receive(static function (\stdClass $r): void {
            if (!(($r->context ?? null) instanceof \stdClass) || !(($r->source ?? null) instanceof \stdClass)
                || !(($r->message ?? null) instanceof \stdClass)
                || !is_array($r->message->headers ?? null) || !is_array($r->message->recipients ?? null)) {
                throw new \RuntimeException('Invalid object/list shape');
            }
            foreach ($r->message->headers as $header) {
                if (!$header instanceof \stdClass) {
                    throw new \RuntimeException('Expected header object');
                }
            }
        });
        $r = $this->request;
        Wire::keys($r, ['version', 'id', 'type', 'context', 'message', 'source']);
        if ($r['version'] !== Compatibility::WIRE_VERSION || $r['type'] !== 'evaluate' || !is_string($r['id'])
            || !preg_match('/^[0-9a-f]{32}$/D', $r['id']) || !is_array($r['context'])
            || !is_array($r['source']) || !is_array($r['message'])) {
            throw new \RuntimeException('Invalid evaluation envelope');
        }
        Wire::keys($r['source'], ['size', 'body_offset']);
        Wire::keys($r['message'], ['sender', 'recipients', 'headers', 'leading_space']);
        $s = $r['source'];
        $m = $r['message'];
        if (!is_int($s['size']) || !is_int($s['body_offset']) || $s['size'] > $sourceLimit
            || $s['body_offset'] < 2 || $s['body_offset'] > $s['size'] || !is_string($m['sender'])
            || !is_bool($m['leading_space']) || !is_array($m['recipients']) || !array_is_list($m['recipients'])
            || !is_array($m['headers']) || !array_is_list($m['headers'])) {
            throw new \RuntimeException('Invalid message metadata');
        }
        foreach ($m['recipients'] as $recipient) {
            if (!is_string($recipient)) {
                throw new \RuntimeException('Invalid recipient');
            }
        }
        foreach ($m['headers'] as $header) {
            if (!is_array($header)) {
                throw new \RuntimeException('Invalid header');
            }
            Wire::keys($header, ['name', 'value']);
            if (!is_string($header['name']) || !is_string($header['value'])
                || base64_encode((string) base64_decode($header['value'], true)) !== $header['value']) {
                throw new \RuntimeException('Invalid header encoding');
            }
        }
    }

    public function metadata(): array { return $this->request; }

    /** True only after the complete result/payload was written successfully. */
    public function isComplete(): bool { return $this->complete; }

    /** @internal Supervisor commits only after a callback returns without error. */
    public static function transaction(Wire $wire, string $root): array
    {
        $session = new self($wire, $root);
        $session->deferred = true;
        return [$session, static function () use ($session): void {
            if ($session->pending === null) { throw new \LogicException('Policy did not finish session'); }
            [$frame, $payload] = $session->pending;
            $session->pending = null;
            $session->transmit($frame, $payload);
        }];
    }

    /** Returns an immutable full RFC source; offsets refer to this file, not BODY. */
    public function source()
    {
        if ($this->requested || $this->finished) {
            throw new \LogicException('Source may be requested once before result');
        }
        $this->requested = true;
        try {
            return $this->openSource();
        } catch (\Throwable $error) {
            $this->finished = true;
            throw $error;
        }
    }

    private function openSource()
    {
        $this->wire->send($this->base() + ['type' => 'need_body']);
        $offer = $this->wire->receive(static function (\stdClass $offer): void {
            if (!(($offer->file ?? null) instanceof \stdClass)) {
                throw new \RuntimeException('Expected file object');
            }
        });
        Wire::keys($offer, ['version', 'id', 'type', 'file']);
        if ($offer['version'] !== Compatibility::WIRE_VERSION || $offer['id'] !== $this->request['id'] || $offer['type'] !== 'body'
            || !is_array($offer['file'])) {
            throw new \RuntimeException('Invalid source offer');
        }
        Wire::keys($offer['file'], ['name']);
        $name = $offer['file']['name'];
        if (!is_string($name) || !preg_match('/^message-[0-9a-f]{32}\.eml$/D', $name)) {
            throw new \RuntimeException('Invalid source basename');
        }
        $path = $this->root . '/' . $name;
        $before = @lstat($path);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('Source is not a regular file');
        }
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Cannot open source');
        }
        $stat = fstat($input);
        if ($stat['dev'] !== $before['dev'] || $stat['ino'] !== $before['ino']
            || $stat['size'] !== $this->request['source']['size']) {
            fclose($input);
            throw new \RuntimeException('Source changed or has wrong size');
        }
        return $input;
    }

    /** Edits are [absolute start, absolute end, replacement bytes], BODY only. */
    public function finish(string $decision = 'continue', array $mutations = [], array $edits = []): void
    {
        if ($this->finished || !in_array($decision, ['continue', 'accept', 'reject', 'tempfail', 'discard'], true)
            || !array_is_list($edits) || !array_is_list($mutations)
            || count($edits) > 1000 || count($mutations) > 11500 || ($edits !== [] && !$this->requested)
            || (!in_array($decision, ['continue', 'accept'], true) && ($edits !== [] || $mutations !== []))) {
            throw new \LogicException('Invalid result or session state');
        }
        $patches = [];
        $payload = '';
        $end = $this->request['source']['body_offset'];
        $previousStart = -1;
        $size = $this->request['source']['size'];
        foreach ($edits as $edit) {
            if (!is_array($edit) || !array_is_list($edit) || count($edit) !== 3) {
                throw new \InvalidArgumentException('Invalid edit');
            }
            [$start, $stop, $bytes] = $edit;
            if (!is_int($start) || !is_int($stop) || !is_string($bytes) || $start < $end || $start <= $previousStart
                || $stop < $start || $stop > $this->request['source']['size']
                || ($start === $stop && $bytes === '') || strlen($bytes) > $this->payloadLimit - strlen($payload)) {
                throw new \InvalidArgumentException('Unordered or out-of-bounds edit');
            }
            $patches[] = ['start' => $start, 'end' => $stop, 'length' => strlen($bytes)];
            $payload .= $bytes;
            $end = $stop;
            $previousStart = $start;
            $size += strlen($bytes) - ($stop - $start);
        }
        if ($size > $this->sourceLimit) { throw new \InvalidArgumentException('Final source exceeds limit'); }
        $this->finished = true; // A failed write must never be retried.
        $frame = $this->base() + ['type' => 'result', 'decision' => $decision,
            'mutations' => $mutations, 'patches' => $patches, 'payload_bytes' => strlen($payload)];
        if ($this->deferred) { $this->pending = [$frame, $payload]; return; }
        $this->transmit($frame, $payload);
    }

    private function transmit(array $frame, string $payload): void
    {
        $this->wire->send($frame);
        $this->wire->write($payload);
        $this->complete = true;
    }

    private function base(): array { return ['version' => Compatibility::WIRE_VERSION, 'id' => $this->request['id']]; }
}
