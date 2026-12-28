<?php

namespace Tests\Unit;

use App\Http\RequireVerifiedMfa;
use App\Http\VerifiedTwoFactorLoginResponse;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class VerifiedMfaSessionTest extends TestCase
{
    public function test_rejected_completion_clears_authentication_and_all_session_state(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $guard = $this->createMock(SessionGuard::class);
        $guard->expects($this->once())->method('logout');
        $guard->expects($this->once())->method('forgetUser');
        $request = $this->request($this->user());
        $request->session()->put(['login.id' => 7, VerifiedMfaSession::KEY => ['synthetic' => true]]);
        $oldId = $request->session()->getId();

        try {
            (new VerifiedTwoFactorLoginResponse(new VerifiedMfaSession($connection), $guard))->toResponse($request);
            $this->fail('Rejected completion returned a successful response.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertNull($request->user());
        $this->assertNull($request->session()->get('login.id'));
        $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        $this->assertNotSame($oldId, $request->session()->getId());
        $this->assertNotEmpty($request->session()->token());
    }

    public function test_cleanup_continues_after_each_failure_and_returns_sanitized_error(): void
    {
        foreach (['logout', 'flush', 'invalidate', 'regenerateToken', 'forgetUser'] as $failure) {
            $connection = $this->createMock(Connection::class);
            $connection->expects($this->never())->method('table');
            $guard = $this->createMock(SessionGuard::class);
            $session = $this->createMock(Store::class);

            foreach (['logout', 'forgetUser'] as $method) {
                $expectation = $guard->expects($this->once())->method($method);
                if ($failure === $method) {
                    $expectation->willThrowException(new RuntimeException('Synthetic private error.'));
                }
            }

            foreach (['flush', 'invalidate', 'regenerateToken'] as $method) {
                $expectation = $session->expects($this->once())->method($method);
                if ($failure === $method) {
                    $expectation->willThrowException(new RuntimeException('Synthetic private error.'));
                } elseif ($method === 'invalidate') {
                    $expectation->willReturn(true);
                }
            }

            $request = $this->request($this->user());
            $request->setLaravelSession($session);

            try {
                (new VerifiedTwoFactorLoginResponse(new VerifiedMfaSession($connection), $guard))->toResponse($request);
                $this->fail('Cleanup failure returned success.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
                $this->assertSame('Sign-in could not be completed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }

            $this->assertNull($request->user());
        }
    }

    public function test_guest_and_missing_session_are_denied_without_database_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $mfa = new VerifiedMfaSession($connection);
        $guest = $this->request($this->user());
        $guest->setUserResolver(fn (): null => null);
        $this->assertDenied($mfa, $guest);
        $withoutSession = Request::create('/synthetic-protected');
        $withoutSession->setUserResolver(fn (): User => $this->user());
        $this->assertDenied($mfa, $withoutSession);
    }

    public function test_ordinary_request_cannot_use_the_challenge_response_to_record_proof(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $request = $this->request($this->user());

        try {
            (new VerifiedTwoFactorLoginResponse(new VerifiedMfaSession($connection), $this->createMock(SessionGuard::class)))->toResponse($request);
            $this->fail('Ordinary request recorded proof.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
    }

    public function test_request_input_and_confirmed_enrollment_do_not_grant_mfa_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $request = $this->request($this->user());
        $request->merge(['auth' => ['verified_mfa' => true], 'mfa_verified' => true]);

        $this->assertDenied(new VerifiedMfaSession($connection), $request);
    }

    public function test_verified_challenge_response_records_proof_and_protected_handler_can_run(): void
    {
        $user = $this->user();
        $mfa = $this->service((object) $user->getAttributes(), 2);
        $request = new class($user) extends TwoFactorLoginRequest
        {
            public function __construct(private User $syntheticUser)
            {
                parent::__construct();
            }

            public function challengedUser(): User
            {
                return $this->syntheticUser;
            }
        };
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60)));

        $guard = $this->createMock(SessionGuard::class);
        $guard->expects($this->never())->method('logout');
        $response = (new VerifiedTwoFactorLoginResponse($mfa, $guard))->toResponse($request);
        $this->assertSame(204, $response->getStatusCode());
        $proof = $request->session()->get(VerifiedMfaSession::KEY);
        $this->assertSame(['user_id', 'session_id', 'fingerprint'], array_keys($proof));
        $this->assertSame('7', $proof['user_id']);
        $this->assertSame($request->session()->getId(), $proof['session_id']);
        $this->assertSame(64, strlen($proof['fingerprint']));
        $called = 0;
        (new RequireVerifiedMfa($mfa))->handle($request, function () use (&$called): Response {
            $called++;

            return new Response;
        });
        $this->assertSame(1, $called);
    }

    public function test_changed_account_password_or_enrollment_revokes_existing_proof(): void
    {
        foreach ([['account_state' => 'disabled'], ['account_state' => 'pending'],
            ['account_access_version' => 2], ['account_access_version' => null], ['account_access_version' => '1'],
            ['password' => 'different-synthetic-hash'], ['two_factor_secret' => null],
            ['two_factor_secret' => 'different-synthetic-ciphertext'], ['two_factor_confirmed_at' => null],
            ['two_factor_confirmed_at' => '2026-11-16 00:00:00+00']] as $changes) {
            $user = $this->user();
            $request = $this->request($user);
            $this->service((object) $user->getAttributes())->record($request, $user);
            $changed = (object) array_replace($user->getAttributes(), $changes);

            $this->assertDenied($this->service($changed), $request);
            $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        }
    }

    public function test_proof_is_bound_to_the_user_and_exact_session(): void
    {
        foreach (['user', 'session'] as $change) {
            $user = $this->user();
            $request = $this->request($user);
            $this->service((object) $user->getAttributes())->record($request, $user);

            if ($change === 'user') {
                $user->setRawAttributes(array_replace($user->getAttributes(), ['id' => 8]));
            } else {
                $request->session()->setId(str_repeat('b', 40));
            }

            $connection = $this->createMock(Connection::class);
            $connection->expects($this->never())->method('table');
            $this->assertDenied(new VerifiedMfaSession($connection), $request);
            $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        }
    }

    public function test_stale_challenge_cannot_record_proof_after_password_change(): void
    {
        $user = $this->user();
        $request = $this->request($user);
        $mfa = $this->service((object) array_replace($user->getAttributes(), ['password' => 'new-hash']));

        try {
            $mfa->record($request, $user);
            $this->fail('Stale challenge recorded proof.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
    }

    public function test_deleted_account_or_database_failure_denies_and_clears_proof(): void
    {
        foreach ([false, true] as $fails) {
            $user = $this->user();
            $request = $this->request($user);
            $this->service((object) $user->getAttributes())->record($request, $user);
            $this->assertDenied($this->service(null, fails: $fails), $request, $fails ? 503 : 403);
            $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        }
    }

    private function assertDenied(VerifiedMfaSession $mfa, Request $request, int $status = 403): void
    {
        $called = 0;

        try {
            (new RequireVerifiedMfa($mfa))->handle($request, function () use (&$called): Response {
                $called++;

                return new Response;
            });
            $this->fail('Denied request reached handler.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame(0, $called);
    }

    private function service(?object $row, int $calls = 1, bool $fails = false): VerifiedMfaSession
    {
        $connection = $this->createMock(Connection::class);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->exactly($calls))->method('table')->with('users')->willReturn($query);
        $query->expects($this->exactly($calls))->method('useWritePdo')->willReturnSelf();
        $query->expects($this->exactly($calls))->method('where')->with('id', 7)->willReturnSelf();
        $first = $query->expects($this->exactly($calls))->method('first')
            ->with(['id', 'account_state', 'account_access_version', 'password', 'two_factor_secret', 'two_factor_confirmed_at']);

        if ($fails) {
            $first->willThrowException(new RuntimeException('Synthetic internal error.'));
        } else {
            $first->willReturn($row);
        }

        return new VerifiedMfaSession($connection);
    }

    private function request(User $user): Request
    {
        $request = Request::create('/synthetic-protected');
        $request->setUserResolver(fn (): User => $user);
        $session = new Store('synthetic', new ArraySessionHandler(60));
        $session->setId(str_repeat('a', 40));
        $request->setLaravelSession($session);

        return $request;
    }

    private function user(): User
    {
        $user = new class extends User
        {
            public function getConnection(): never
            {
                throw new RuntimeException('Synthetic user must not resolve a connection.');
            }
        };
        $user->setRawAttributes([
            'id' => 7,
            'account_state' => 'active',
            'account_access_version' => 1,
            'password' => 'synthetic-password-hash',
            'two_factor_secret' => 'synthetic-encrypted-secret',
            'two_factor_confirmed_at' => '2026-11-15 00:00:00+00',
        ]);

        return $user;
    }
}
