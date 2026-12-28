<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use RuntimeException;

/** Must only be called after fresh credentials and enrollment-session validation. */
final class MfaSetupDetails
{
    /** @return array{qr_svg: string, recovery_codes: array<int, string>} */
    public function forUser(User $user): array
    {
        $attributes = $user->getAttributes();

        if (! AccountState::permitsAuthenticationForStoredValue($attributes['account_state'] ?? null)
            || ($attributes['two_factor_confirmed_at'] ?? null) !== null
            || ! is_string($attributes['two_factor_secret'] ?? null) || $attributes['two_factor_secret'] === ''
            || ! is_string($attributes['two_factor_recovery_codes'] ?? null) || $attributes['two_factor_recovery_codes'] === '') {
            throw new RuntimeException('Setup details unavailable.');
        }

        $codes = $user->recoveryCodes();
        if (! is_array($codes) || $codes === []) {
            throw new RuntimeException('Setup details unavailable.');
        }
        foreach ($codes as $code) {
            if (! is_string($code) || $code === '') {
                throw new RuntimeException('Setup details unavailable.');
            }
        }

        return ['qr_svg' => $user->twoFactorQrCodeSvg(), 'recovery_codes' => array_values($codes)];
    }
}
