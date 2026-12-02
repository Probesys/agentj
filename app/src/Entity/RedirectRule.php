<?php

namespace App\Entity;

use App\Entity\Traits\EntityTimestampableTrait;
use App\Enum\RedirectDecision;
use App\Repository\RedirectRuleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RedirectRuleRepository::class)]
class RedirectRule
{
    use EntityTimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'matching_pattern', type: 'string', nullable: false)]
    private string $matchingPattern = '*';

    #[ORM\Column(name: 'decision', type: Types::ENUM, nullable: false)]
    private RedirectDecision $decision = RedirectDecision::ALLOW;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMatchingPattern(): string
    {
        return $this->matchingPattern;
    }

    public function setMatchingPattern(string $pattern): self
    {
        $this->matchingPattern = $pattern;

        return $this;
    }

    public function getDecision(): RedirectDecision
    {
        return $this->decision;
    }

    public function setDecision(RedirectDecision $decision): self
    {
        $this->decision = $decision;

        return $this;
    }
}
