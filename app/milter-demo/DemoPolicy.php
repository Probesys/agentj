<?php

namespace App\Milter;

use MilterKit\MimeRewriter;
use MilterKit\Session;

final class DemoPolicy
{
    public function __invoke(Session $session): void
    {
        $metadata = $session->metadata();
        $markers = [];
        foreach ($metadata['message']['headers'] as $header) {
            if (strtolower($header['name']) === 'x-agentj-demo') {
                $markers[] = trim(base64_decode($header['value'], true));
            }
        }

        if ($markers !== ['rewrite-word']) {
            $session->finish();
            return;
        }

        $source = $session->source();
        try {
            $patches = MimeRewriter::plan($source, $metadata['source']['size'], self::rewriteWord(...));
        } finally {
            fclose($source);
        }
        $session->finish('continue', [], $patches);
    }

    private static function rewriteWord(string $html): string
    {
        $edit = self::findWordReplacement($html);
        if ($edit === null) {
            return $html;
        }

        return substr_replace($html, $edit['replacement'], $edit['offset'], $edit['length']);
    }

    /** @return array{offset: int, length: int, replacement: string}|null */
    private static function findWordReplacement(string $text): ?array
    {
        if (preg_match('/\borange\b/', $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        [$word, $offset] = $matches[0];

        return ['offset' => $offset, 'length' => strlen($word), 'replacement' => 'mandarine'];
    }
}
