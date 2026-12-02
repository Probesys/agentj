<?php

namespace App\Util;

class Url
{
    /**
     * Return the reverse form of a domain name.
     *
     * For instance, foo.example.com would be returned as com.example.foo.
     * And com.example.foo would be returned as foo.example.com.
     */
    public static function reverseDomainName(string $domainName): string
    {
        $domainParts = explode('.', $domainName);
        return implode('.', array_reverse($domainParts));
    }

    /**
     * Return whether the string is a URL with a scheme and a host.
     *
     * If schemes are given, the scheme of the URL must be one of them,
     * case-insensitively.
     *
     * @param string[] $schemes
     */
    public static function validate(string $url, array $schemes = []): bool
    {
        // Spaces and control characters are never valid in a URL.
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }

        // Browsers read a backslash as a slash while parse_url() does not, so
        // they would not agree on the host (e.g. "https://evil.com\@example.com").
        if (str_contains($url, '\\')) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        $schemes = array_map('strtolower', $schemes);
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === '' || ($schemes && !in_array($scheme, $schemes, true))) {
            return false;
        }

        return ($parts['host'] ?? '') !== '';
    }
}
