<?php

namespace App\Entity;

use App\Repository\ProtectedLinkRepository;
use App\Util\Email;
use App\Util\Random;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Index(name: 'protected_link_idx_recipient', columns: ['recipient'])]
#[ORM\Index(name: 'protected_link_idx_created_at', columns: ['created_at'])]
#[ORM\Entity(repositoryClass: ProtectedLinkRepository::class)]
class ProtectedLink
{
    public const TOKEN_LENGTH = 22;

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
     * @var Collection<int, ProtectedLinkVisit>
     */
    #[ORM\OneToMany(targetEntity: ProtectedLinkVisit::class, mappedBy: 'protectedLink')]
    private Collection $visits;

    /**
     * Create a protected link with a new random token.
     */
    public function __construct()
    {
        $this->token = Random::generate(self::TOKEN_LENGTH);
        $this->createdAt = new \DateTimeImmutable();
        $this->visits = new ArrayCollection();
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

    /**
     * The destination must have been validated by the caller.
     */
    public function setDestination(string $destination): self
    {
        $this->destination = $destination;

        return $this;
    }

    public function getRecipient(): string
    {
        return $this->recipient;
    }

    public function setRecipient(string $recipient): self
    {
        $this->recipient = Email::normalize($recipient);

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, ProtectedLinkVisit>
     */
    public function getVisits(): Collection
    {
        return $this->visits;
    }
}
