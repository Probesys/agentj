<?php
declare(strict_types=1);

namespace MilterKit;

/** Optional MIME module: loading the transport never loads mailparse. */
final class MimeRewriter
{
    public static function plan($input, int $size, callable $rewrite, int $limit = 26214400): array
    {
        require_once __DIR__ . '/Mime.php';
        return \mimeRewritePlan($input, $size, $rewrite, $limit);
    }
}
