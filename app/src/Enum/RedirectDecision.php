<?php

namespace App\Enum;

use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum RedirectDecision: string implements TranslatableInterface
{
    case ALLOW = 'allow';
    case WARN = 'warn';
    case BLOCK = 'block';

    #[Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::ALLOW => $translator->trans('Entities.redirect_rule.decision.allow'),
            self::WARN => $translator->trans('Entities.redirect_rule.decision.warn'),
            self::BLOCK => $translator->trans('Entities.redirect_rule.decision.block'),
        };
    }
}
