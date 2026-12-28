<?php

namespace App\Models;

/**
 * Account-state eligibility only; credentials, MFA and authorization remain separate.
 * Used by source workflows and request guards; runtime verification remains separate.
 */
enum AccountState: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Disabled = 'disabled';

    public static function initial(): self
    {
        return self::Pending;
    }

    public function permitsAuthenticationAttempt(): bool
    {
        return $this === self::Active;
    }

    /**
     * Accept only a raw stored string; never coerce or default malformed state.
     * The caller must obtain current trusted state, not request/session input.
     */
    public static function permitsAuthenticationForStoredValue(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return self::tryFrom($value)?->permitsAuthenticationAttempt() ?? false;
    }
}
