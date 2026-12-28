<?php

namespace Tests\Unit;

use App\Models\AccountState;
use PHPUnit\Framework\TestCase;

class AccountStateTest extends TestCase
{
    public function test_new_accounts_start_pending_and_cannot_attempt_authentication(): void
    {
        $state = AccountState::initial();

        $this->assertSame(AccountState::Pending, $state);
        $this->assertFalse($state->permitsAuthenticationAttempt());
    }

    public function test_only_active_accounts_meet_the_account_state_requirement(): void
    {
        $this->assertTrue(AccountState::Active->permitsAuthenticationAttempt());
        $this->assertFalse(AccountState::Pending->permitsAuthenticationAttempt());
        $this->assertFalse(AccountState::Disabled->permitsAuthenticationAttempt());
    }

    public function test_unknown_state_values_are_not_silently_treated_as_active(): void
    {
        foreach (['', 'inactive', 'ACTIVE', ' active ', 'administrator'] as $value) {
            $this->assertNull(AccountState::tryFrom($value));
        }
    }

    public function test_stored_state_eligibility_accepts_only_the_exact_active_value(): void
    {
        $this->assertTrue(AccountState::permitsAuthenticationForStoredValue('active'));

        foreach (['pending', 'disabled', '', 'inactive', 'ACTIVE', ' active ', "active\n", "active\0", 'administrator'] as $value) {
            $this->assertFalse(AccountState::permitsAuthenticationForStoredValue($value));
        }
    }

    public function test_missing_and_non_string_stored_states_are_denied_without_coercion(): void
    {
        foreach ([null, false, true, 0, 1, 1.0, [], ['active'], AccountState::Active] as $value) {
            $this->assertFalse(AccountState::permitsAuthenticationForStoredValue($value));
        }
    }

    public function test_objects_cannot_supply_an_active_state_through_string_conversion(): void
    {
        $value = new class
        {
            public int $conversions = 0;

            public function __toString(): string
            {
                $this->conversions++;

                return 'active';
            }
        };

        $this->assertFalse(AccountState::permitsAuthenticationForStoredValue($value));
        $this->assertSame(0, $value->conversions);
    }
}
