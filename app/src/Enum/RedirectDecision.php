<?php

namespace App\Enum;

use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum RedirectDecision: string implements TranslatableInterface
{
    case BLOCK = 'block';
    case WARN = 'warn';
    case ALLOW = 'allow';

    #[Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::ALLOW => $translator->trans('Entities.RedirectRule.decision.allow'),
            self::WARN => $translator->trans('Entities.RedirectRule.decision.warn'),
            self::BLOCK => $translator->trans('Entities.RedirectRule.decision.block'),
        };
    }
}
