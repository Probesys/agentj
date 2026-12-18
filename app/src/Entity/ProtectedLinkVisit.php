<?php

namespace App\Entity;

use App\Enum\RedirectDecision;
use App\Repository\ProtectedLinkVisitRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProtectedLinkVisitRepository::class)]
class ProtectedLinkVisit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ProtectedLink::class, inversedBy: 'visits')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ProtectedLink $protectedLink;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::ENUM, nullable: false)]
    private RedirectDecision $decision = RedirectDecision::BLOCK;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProtectedLink(): ProtectedLink
    {
        return $this->protectedLink;
    }

    public function setProtectedLink(ProtectedLink $protectedLink): static
    {
        $this->protectedLink = $protectedLink;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getDecision(): RedirectDecision
    {
        return $this->decision;
    }

    public function setDecision(RedirectDecision $decision): static
    {
        $this->decision = $decision;

        return $this;
    }
}
