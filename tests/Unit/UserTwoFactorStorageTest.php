<?php

namespace Tests\Unit;

use App\Models\User;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;
use PHPUnit\Framework\TestCase;

class UserTwoFactorStorageTest extends TestCase
{
    public function test_mfa_secrets_are_excluded_from_array_and_json_serialization(): void
    {
        $user = $this->snapshot();
        $user->setRawAttributes([
            'id' => 7,
            'name' => 'Synthetic user',
            'password' => 'synthetic-password-hash',
            'remember_token' => 'synthetic-remember-token',
            'two_factor_secret' => 'synthetic-encrypted-secret',
            'two_factor_recovery_codes' => 'synthetic-encrypted-recovery-codes',
        ]);

        $expected = ['id' => 7, 'name' => 'Synthetic user'];

        $this->assertSame($expected, $user->toArray());
        $this->assertSame($expected, json_decode($user->toJson(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame('synthetic-encrypted-secret', $user->getAttributes()['two_factor_secret']);
        $this->assertSame(0, $user->connectionAttempts);
    }

    public function test_mfa_and_account_state_fields_are_not_mass_assignable(): void
    {
        $user = $this->snapshot();

        $this->assertSame(['name', 'email', 'password'], $user->getFillable());

        foreach (['account_state', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $field) {
            $this->assertFalse($user->isFillable($field));
        }

        $this->assertSame(0, $user->connectionAttempts);
    }

    public function test_fortify_owns_encryption_without_an_additional_eloquent_encrypted_cast(): void
    {
        $user = $this->snapshot();

        $this->assertContains(TwoFactorAuthenticatable::class, class_uses_recursive($user));
        $this->assertArrayNotHasKey('two_factor_secret', $user->getCasts());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->getCasts());
        $this->assertSame('immutable_datetime', $user->getCasts()['two_factor_confirmed_at']);
        $this->assertSame([], $user->getAttributes());
        $this->assertSame(0, $user->connectionAttempts);
    }

    private function snapshot(): User
    {
        return new class extends User
        {
            public int $connectionAttempts = 0;

            public function getConnection(): never
            {
                $this->connectionAttempts++;

                throw new LogicException('Synthetic model must not resolve a database connection.');
            }
        };
    }
}
