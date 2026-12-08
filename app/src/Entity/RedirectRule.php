<?php

namespace App\Entity;

use App\Entity\Traits\EntityTimestampableTrait;
use App\Enum\RedirectDecision;
use App\Repository\RedirectRuleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: RedirectRuleRepository::class)]
class RedirectRule
{
    use EntityTimestampableTrait;

    public const MATCHING_PATTERN_MAX_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::MATCHING_PATTERN_MAX_LENGTH, nullable: false)]
    #[Assert\NotBlank]
    #[Assert\Length(
        max: self::MATCHING_PATTERN_MAX_LENGTH,
    )]
    private string $matchingPattern = '';

    #[ORM\Column(type: Types::ENUM, nullable: false)]
    #[Assert\NotBlank]
    #[Assert\Choice(
        callback: [RedirectDecision::class, 'cases'],
    )]
    private RedirectDecision $decision = RedirectDecision::BLOCK;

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
