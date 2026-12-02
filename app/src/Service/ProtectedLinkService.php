<?php

namespace App\Service;

use App\Entity\ProtectedLink;
use App\Repository\ProtectedLinkRepository;
use App\Util\Email;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Generate the protected links of the URLs rewritten in an email.
 */
class ProtectedLinkService
{
    public const MAX_URL_LENGTH = 8192;

    public const ERROR_INVALID_SCHEME = 'invalid_scheme';
    public const ERROR_INVALID_URL = 'invalid_url';
    public const ERROR_TOO_LONG = 'too_long';
    public const ERROR_ALREADY_PROTECTED = 'already_protected';

    private const ALLOWED_SCHEMES = ['http', 'https'];

    public function __construct(
        private ProtectedLinkRepository $protectedLinkRepository,
        #[Autowire(env: 'APP_URL')]
        private string $baseRewriteUrl,
    ) {
    }

    /**
     * Return the protected links of the URLs, in the same order.
     *
     * Each result contains either the protected link, or the reason why the
     * URL cannot be protected (the caller must then leave it unchanged).
     * Identical URLs within the same call get the same link. Separate calls
     * (i.e. separate emails) always get new links.
     *
     * @param string[] $urls
     *
     * @return list<array{link: string}|array{error: string}>
     *
     * @throws \InvalidArgumentException if the recipient is not a valid email address
     */
    public function protect(string $recipient, array $urls): array
    {
        if (!Email::validate($recipient)) {
            throw new \InvalidArgumentException('The recipient must be a valid email address.');
        }

        $results = [];
        $linksByUrl = [];
        $newProtectedLinks = [];

        foreach ($urls as $url) {
            $error = $this->validateUrl($url);
            if ($error !== null) {
                $results[] = ['error' => $error];
                continue;
            }

            if (!isset($linksByUrl[$url])) {
                $protectedLink = new ProtectedLink($url, $recipient);
                $newProtectedLinks[] = $protectedLink;
                $linksByUrl[$url] = $this->buildLink($protectedLink->getToken());
            }

            $results[] = ['link' => $linksByUrl[$url]];
        }

        if ($newProtectedLinks) {
            $this->protectedLinkRepository->save($newProtectedLinks);
        }

        return $results;
    }

    /**
     * Return the error code of the URL, or null if it can be protected.
     */
    private function validateUrl(string $url): ?string
    {
        if (strlen($url) > self::MAX_URL_LENGTH) {
            return self::ERROR_TOO_LONG;
        }

        // Spaces and control characters are never valid in a URL.
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return self::ERROR_INVALID_URL;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return self::ERROR_INVALID_URL;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            return self::ERROR_INVALID_SCHEME;
        }

        if (($parts['host'] ?? '') === '') {
            return self::ERROR_INVALID_URL;
        }

        if ($this->isProtectedLink($parts)) {
            return self::ERROR_ALREADY_PROTECTED;
        }

        return null;
    }

    /**
     * Return whether the parsed URL is a protected link of AgentJ.
     *
     * @param array{host?: string, path?: string} $parts
     */
    private function isProtectedLink(array $parts): bool
    {
        $baseRewriteHost = parse_url($this->baseRewriteUrl, PHP_URL_HOST);
        if (!is_string($baseRewriteHost) || strcasecmp($parts['host'] ?? '', $baseRewriteHost) !== 0) {
            return false;
        }

        // The same prefix as the one of buildLink().
        $prefix = rtrim((string) parse_url($this->baseRewriteUrl, PHP_URL_PATH), '/') . ProtectedLink::PATH_PREFIX;

        $path = $parts['path'] ?? '';
        if (!str_starts_with($path, $prefix)) {
            return false;
        }

        return ProtectedLink::isValidToken(substr($path, strlen($prefix)));
    }

    private function buildLink(string $token): string
    {
        return rtrim($this->baseRewriteUrl, '/') . ProtectedLink::PATH_PREFIX . $token;
    }
}
