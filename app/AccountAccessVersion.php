<?php

namespace App;

/** Durable session/challenge revocation marker; not an authorization decision. */
final class AccountAccessVersion
{
    public const SESSION_KEY = 'shade.account_access_version';

    public static function valid(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= 2147483647;
    }
}
