<?php

namespace App\Milter;

use App\Service\HtmlLinkRewriter;
use App\Service\ProtectedLinkService;
use Doctrine\ORM\EntityManagerInterface;
use MilterKit\MimeRewriter;
use MilterKit\Session;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Replace the links of the HTML parts of an email by protected links (#673).
 *
 * The links are only rewritten if the link protection feature is enabled.
 * Postfix splits the emails upstream, so each email has exactly one recipient.
 * If the links cannot be protected, the email is delivered unchanged (the
 * error is logged): the delivery of the emails comes first.
 */
final class ProtectedLinksPolicy
{
    public function __construct(
        private readonly HtmlLinkRewriter $htmlLinkRewriter,
        private readonly ProtectedLinkService $protectedLinkService,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'bool:FEATURE_FLAG_LINK_PROTECTION')]
        private readonly bool $linkProtectionEnabled,
    ) {
    }

    public function __invoke(Session $session): void
    {
        if (!$this->linkProtectionEnabled) {
            $session->finish('continue');
            return;
        }

        $metadata = $session->metadata();
        $recipients = $metadata['message']['recipients'];
        if (count($recipients) !== 1) {
            $this->logger->error('Protected links: the email must have exactly one recipient', [
                'id' => $metadata['id'],
                'recipients' => count($recipients),
            ]);
            $session->finish('continue');
            return;
        }

        try {
            $patches = $this->planPatches($session, $recipients[0]);
        } catch (\Throwable $error) {
            $this->logger->error('Protected links: cannot rewrite the links of the email', [
                'id' => $metadata['id'],
                'exception' => $error,
            ]);
            $session->finish('continue');
            return;
        } finally {
            $this->entityManager->clear();
            $this->entityManager->getConnection()->close();
        }

        $session->finish('continue', [], $patches);
    }

    /**
     * @return list<array{int, int, string}>
     */
    private function planPatches(Session $session, string $recipient): array
    {
        $size = $session->metadata()['source']['size'];
        $source = $session->source();
        try {
            $urls = $this->findUrls($source, $size);
            $protectedLinks = $this->protect($recipient, $urls);

            return $this->rewriteLinks($source, $size, $protectedLinks);
        } finally {
            fclose($source);
        }
    }

    /**
     * Return the URLs of the links of all the HTML parts, without duplicates.
     *
     * @param resource $source
     *
     * @return list<string>
     */
    private function findUrls($source, int $size): array
    {
        $urls = [];
        MimeRewriter::plan(
            $source,
            $size,
            function (string $html, array $part) use (&$urls): string {
                $charset = $part['charset'] ?? 'us-ascii';
                $urls = array_merge($urls, $this->htmlLinkRewriter->findUrls($html, $charset));

                return $html; // unchanged: this pass produces no patch
            }
        );

        return array_values(array_unique($urls));
    }

    /**
     * Return the patches which replace the links of the HTML parts by their protected links.
     *
     * @param resource $source
     * @param array<string, string> $protectedLinks
     *
     * @return list<array{int, int, string}>
     */
    private function rewriteLinks($source, int $size, array $protectedLinks): array
    {
        return MimeRewriter::plan(
            $source,
            $size,
            function (string $html, array $part) use ($protectedLinks): string {
                $charset = $part['charset'] ?? 'us-ascii';

                return $this->htmlLinkRewriter->rewrite($html, $charset, $protectedLinks);
            }
        );
    }

    /**
     * Return the protected links of the URLs which can be protected, indexed by URL.
     *
     * @param list<string> $urls
     *
     * @return array<string, string>
     */
    private function protect(string $recipient, array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $protectedLinks = [];
        foreach ($this->protectedLinkService->protect($recipient, $urls) as $url => $result) {
            if (isset($result['link'])) {
                $protectedLinks[$url] = $result['link'];
            }
        }

        return $protectedLinks;
    }
}
