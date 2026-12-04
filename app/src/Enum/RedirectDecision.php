<?php

namespace App\Enum;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum RedirectDecision: string implements TranslatableInterface
{
    case BLOCK = 'block';
    case WARN = 'warn';
    case ALLOW = 'allow';

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans("Entities.RedirectRule.decision.{$this->value}", locale: $locale);
    }
}
