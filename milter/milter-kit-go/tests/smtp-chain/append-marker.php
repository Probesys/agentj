<?php
declare(strict_types=1);

use MilterKit\Session;

// Architecture fixture: only the explicitly marked 7-bit text message is edited.
return static function (Session $session): void {
    $metadata = $session->metadata();
    $headers = [];
    foreach ($metadata['message']['headers'] as $header) {
        $headers[strtolower($header['name'])][] = trim(base64_decode($header['value'], true));
    }
    if (($headers['x-agentj-demo'] ?? []) !== ['append-marker']
        || ($headers['content-type'] ?? []) !== ['text/plain; charset=us-ascii']
        || ($headers['content-transfer-encoding'] ?? []) !== ['7bit']
        || isset($headers['content-disposition'])) {
        $session->finish();
        return;
    }

    $source = $session->source();
    fclose($source);
    $end = $metadata['source']['size'];
    $session->finish('continue', [], [[$end, $end, "\r\nagentj-ok\r\n"]]);
};
