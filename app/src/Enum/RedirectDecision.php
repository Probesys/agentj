<?php

namespace App\Enum;

enum RedirectDecision: string
{
    case ALLOW = 'allow';
    case WARN = 'warn';
    case BLOCK = 'block';
}
