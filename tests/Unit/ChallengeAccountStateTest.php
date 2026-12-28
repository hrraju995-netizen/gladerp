<?php

namespace Tests\Unit;

use App\Http\ExpiringTwoFactorLoginRequest;
use App\MfaChallengeWindow;
use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ChallengeAccountStateTest extends TestCase
{
    public function test_password_reset_or_mfa_change_between_requests_invalidates_issued_challenge(): void
    {
        foreach ([['account_access_version' => 2], ['account_access_version' => null], ['password' => 'reset-hash'], ['two_factor_secret' => 'replacement-ciphertext'],
            ['two_factor_confirmed_at' => '2026-11-16']] as $changes) {
            $request = $this->request([$this->row($changes)]);
            $this->assertFalse($request->hasChallengedUser());
            $this->assertNull($request->session()->get('login'));
        }
    }

    public function test_primary_lookup_requires_current_active_confirmed_account(): void
    {
        $request = $this->request([$this->row()]);
        $this->assertSame(7, $request->challengedUser()->getKey());
        $this->assertFalse($request->remember());
        $this->assertNull($request->session()->get('login.remember'));
    }

    public function test_disabled_deleted_or_unconfirmed_account_cannot_proceed(): void
    {
        foreach ([null, $this->row(['account_state' => 'disabled']), $this->row(['two_factor_confirmed_at' => null]),
            $this->row(['two_factor_secret' => ''])] as $row) {
            $request = $this->request([$row]);
            $this->assertFalse($request->hasChallengedUser());
            $this->assertNull($request->session()->get('login'));
        }
    }

    public function test_cached_snapshot_is_rechecked_and_not_replaced_after_security_change(): void
    {
        foreach ([['account_state' => 'disabled'], ['account_access_version' => 2], ['password' => 'new-hash'],
            ['two_factor_secret' => 'new-ciphertext'], ['two_factor_confirmed_at' => '2026-11-16']] as $changes) {
            $request = $this->request([$this->row(), $this->row($changes)]);
            $request->challengedUser();
            $request->session()->forget('login.id');
            try {
                $request->challengedUser();
                $this->fail('Changed account passed cached challenge lookup.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertNull($request->session()->get('login'));
        }
    }

    public function test_database_failure_is_sanitized_and_clears_pending_login(): void
    {
        $request = $this->request([$this->row()], true);
        try {
            $request->challengedUser();
            $this->fail('Failed lookup passed.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertNull($request->session()->get('login'));
    }

    /** @param array<int, object|null> $rows */
    private function request(array $rows, bool $fails = false): ExpiringTwoFactorLoginRequest
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $query = $this->createMock(Builder::class);
        $connection->expects($this->exactly(count($rows)))->method('table')->with('users')->willReturn($query);
        $query->expects($this->exactly(count($rows)))->method('useWritePdo')->willReturnSelf();
        $query->expects($this->exactly(count($rows)))->method('where')->with('id', 7)->willReturnSelf();
        if ($fails) {
            $query->method('first')->willThrowException(new RuntimeException('Synthetic private error.'));
        } else {
            $query->method('first')->willReturnOnConsecutiveCalls(...$rows);
        }
        $container = new Container;
        $container->instance(Connection::class, $connection);
        $request = new ExpiringTwoFactorLoginRequest;
        $request->setContainer($container);
        $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60)));
        $request->session()->put(['login.id' => 7, 'login.remember' => true]);
        $user = new User;
        $user->setRawAttributes((array) $this->row());
        (new MfaChallengeWindow)->start($request, $user);

        return $request;
    }

    /** @param array<string, mixed> $changes */
    private function row(array $changes = []): object
    {
        return (object) array_replace([
            'id' => 7, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_confirmed_at' => '2026-11-15',
        ], $changes);
    }
}
