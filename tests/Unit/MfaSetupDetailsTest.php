<?php

namespace Tests\Unit;

use App\MfaSetupDetails;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MfaSetupDetailsTest extends TestCase
{
    public function test_eligible_snapshot_returns_only_explicit_setup_fields(): void
    {
        $user = $this->user();
        $user->expects($this->once())->method('recoveryCodes')->willReturn(['synthetic-one', 'synthetic-two']);
        $user->expects($this->once())->method('twoFactorQrCodeSvg')->willReturn('<svg>synthetic</svg>');

        $this->assertSame(['qr_svg' => '<svg>synthetic</svg>', 'recovery_codes' => ['synthetic-one', 'synthetic-two']],
            (new MfaSetupDetails)->forUser($user));
    }

    public function test_ineligible_snapshots_never_decrypt_codes_or_render_qr(): void
    {
        foreach ([['account_state' => 'disabled'], ['account_state' => 'pending'],
            ['two_factor_confirmed_at' => '2026-11-15'], ['two_factor_secret' => null],
            ['two_factor_recovery_codes' => '']] as $changes) {
            $user = $this->user($changes);
            $user->expects($this->never())->method('recoveryCodes');
            $user->expects($this->never())->method('twoFactorQrCodeSvg');
            try {
                (new MfaSetupDetails)->forUser($user);
                $this->fail('Ineligible setup details were disclosed.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Setup details unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_invalid_recovery_data_does_not_render_qr(): void
    {
        $user = $this->user();
        $user->method('recoveryCodes')->willReturn(['']);
        $user->expects($this->never())->method('twoFactorQrCodeSvg');
        $this->expectException(RuntimeException::class);
        (new MfaSetupDetails)->forUser($user);
    }

    /** @param array<string, mixed> $changes */
    private function user(array $changes = []): User
    {
        $user = $this->getMockBuilder(User::class)->onlyMethods(['recoveryCodes', 'twoFactorQrCodeSvg', 'getConnection'])->getMock();
        $user->expects($this->never())->method('getConnection');
        $user->setRawAttributes(array_replace([
            'id' => 7, 'account_state' => 'active', 'two_factor_confirmed_at' => null,
            'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_recovery_codes' => 'synthetic-ciphertext',
        ], $changes));

        return $user;
    }
}
