<?php

namespace App\Entity;

use App\Repository\ProtectedLinkRepository;
use App\Util\Email;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Index(name: 'protected_link_idx_recipient', columns: ['recipient'])]
#[ORM\Index(name: 'protected_link_idx_created_at', columns: ['created_at'])]
#[ORM\Entity(repositoryClass: ProtectedLinkRepository::class)]
class ProtectedLink
{
    /** Number of random bytes of a token (128 bits). */
    public const TOKEN_BYTES = 16;

    /** Length of a base64url-encoded token, without padding. */
    public const TOKEN_LENGTH = 22;

    /** Path of the protected links, before their token (after the base URL). */
    public const PATH_PREFIX = '/i/';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * The token is case-sensitive: a binary column compares it byte by byte.
     */
    #[ORM\Column(type: Types::BINARY, length: self::TOKEN_LENGTH, unique: true)]
    private string $token;

    #[ORM\Column(type: Types::TEXT)]
    private string $destination;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $recipient;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * Create a protected link with a new random token.
     *
     * The destination must have been validated by the caller.
     */
    public function __construct(string $destination, string $recipient)
    {
        $this->token = self::generateToken();
        $this->destination = $destination;
        $this->recipient = Email::normalize($recipient);
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    /**
     * Return whether the string has the format of a token.
     */
    public static function isValidToken(string $token): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{' . self::TOKEN_LENGTH . '}\z/', $token) === 1;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getDestination(): string
    {
        return $this->destination;
    }

    public function getRecipient(): string
    {
        return $this->recipient;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
