<?php
declare(strict_types=1);

namespace MilterKit;

/** json_decode validates syntax; a bounded second walk detects duplicate keys. */
final class StrictJson
{
    public static function object(string $json, ?callable $checkShape = null): array
    {
        $decoded = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof \stdClass) {
            throw new \RuntimeException('Expected JSON object');
        }
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]|[^\s{}\[\]:,]+/s', $json, $matches);
        $tokens = $matches[0];
        $index = 0;
        self::walk($tokens, $index);
        if ($checkShape !== null) {
            $checkShape($decoded);
        }
        return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    }

    private static function walk(array &$tokens, int &$index): void
    {
        $token = $tokens[$index++];
        if ($token === '{') {
            $seen = [];
            while ($tokens[$index] !== '}') {
                $key = json_decode($tokens[$index++], true, 32, JSON_THROW_ON_ERROR);
                // Prefix prevents PHP numeric-key coercion from affecting identity.
                $key = ':' . $key;
                if (isset($seen[$key])) {
                    throw new \RuntimeException('Duplicate JSON key');
                }
                $seen[$key] = true;
                ++$index; // colon (syntax already validated)
                self::walk($tokens, $index);
                if ($tokens[$index] === ',') {
                    ++$index;
                }
            }
            ++$index;
        } elseif ($token === '[') {
            while ($tokens[$index] !== ']') {
                self::walk($tokens, $index);
                if ($tokens[$index] === ',') {
                    ++$index;
                }
            }
            ++$index;
        }
    }
}
