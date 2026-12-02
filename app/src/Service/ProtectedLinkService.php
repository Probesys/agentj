<?php

namespace App\Service;

use App\Entity\ProtectedLink;
use App\Repository\ProtectedLinkRepository;
use App\Util\Email;
use App\Util\Url;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Generate the protected links of the URLs rewritten in an email.
 */
class ProtectedLinkService
{
    public const ERROR_INVALID_URL = 'invalid_url';

    private const ALLOWED_SCHEMES = ['http', 'https'];

    public function __construct(
        private ProtectedLinkRepository $protectedLinkRepository,
        private RouterInterface $router,
    ) {
    }

    /**
     * Return the protected links of the URLs, indexed by URL.
     *
     * Each result contains either the protected link, or the reason why the
     * URL cannot be protected. Protected links of AgentJ are returned unchanged.
     * Identical URLs within the same call get a single result. Separate calls
     * always get new links.
     *
     * @param string[] $urls
     *
     * @return array<string, array{link: string}|array{error: string}>
     *
     * @throws \InvalidArgumentException if the recipient is not a valid email address
     */
    public function protect(string $recipient, array $urls): array
    {
        if (!Email::validate($recipient)) {
            throw new \InvalidArgumentException('The recipient must be a valid email address.');
        }

        $results = [];
        $newProtectedLinks = [];

        foreach ($urls as $url) {
            if (isset($results[$url])) {
                continue;
            }

            if (!Url::validate($url, self::ALLOWED_SCHEMES)) {
                $results[$url] = ['error' => self::ERROR_INVALID_URL];
                continue;
            }

            if ($this->isProtectedLink($url)) {
                $results[$url] = ['link' => $url];
                continue;
            }

            $protectedLink = new ProtectedLink();
            $protectedLink->setDestination($url);
            $protectedLink->setRecipient($recipient);
            $newProtectedLinks[] = $protectedLink;
            $results[$url] = ['link' => $this->buildLink($protectedLink->getToken())];
        }

        if ($newProtectedLinks) {
            $this->protectedLinkRepository->save($newProtectedLinks);
        }

        return $results;
    }

    /**
     * Return whether the URL is a protected link of AgentJ.
     *
     * The token is not checked: the URL only needs to match the route of the
     * protected links.
     */
    private function isProtectedLink(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        // A protected link never contains user information.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $context = $this->router->getContext();
        $host = $parts['host'] ?? '';
        if (strcasecmp($host, $context->getHost()) !== 0) {
            return false;
        }

        // The scheme of the context is always in lower case.
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== $context->getScheme()) {
            return false;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $expectedPort = $scheme === 'https' ? $context->getHttpsPort() : $context->getHttpPort();
        if ($port !== $expectedPort) {
            return false;
        }

        $path = $parts['path'] ?? '';
        $baseUrl = $context->getBaseUrl();
        if (!str_starts_with($path, $baseUrl . '/')) {
            return false;
        }

        try {
            $parameters = $this->router->match(substr($path, strlen($baseUrl)));
        } catch (RoutingException) {
            return false;
        }

        return $parameters['_route'] === 'protected_link_redirect';
    }

    private function buildLink(string $token): string
    {
        return $this->router->generate(
            'protected_link_redirect',
            ['token' => $token],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }
}
