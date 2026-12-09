<?php
declare(strict_types=1);

use MilterKit\MimeRewriter;
use MilterKit\Session;

return static function (Session $session): void {
    $input = $session->source();
    try {
        $edits = MimeRewriter::plan($input, $session->metadata()['source']['size'],
            static fn(string $html, array $part): string =>
                str_replace('https://original.example.test/path', 'https://redirect.example.test/link', $html));
    } finally {
        fclose($input);
    }
    $session->finish('continue', [['type' => 'add-header', 'header' => ['name' => 'X-Reference', 'value' => base64_encode(' yes')]]], $edits);
};
