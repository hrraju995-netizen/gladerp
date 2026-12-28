<?php

namespace Tests\Unit;

use App\Models\User;
use App\SessionAuthenticationWorkflow;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SessionAuthenticationWorkflowTest extends TestCase
{
    public function test_login_is_disabled_before_credential_or_session_work(): void
    {
        $guard = $this->createMock(SessionGuard::class);
        $guard->expects($this->never())->method('attemptWhen');
        $guard->expects($this->never())->method('getSession');
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('has')->with('complete-login')->willReturn(false);

        $this->expectExceptionMessage('Login is not enabled.');
        (new SessionAuthenticationWorkflow($guard, $gate))->login('person@example.invalid', str_repeat('x', 15));
    }

    public function test_current_state_and_completion_gate_are_both_required(): void
    {
        foreach ([['pending', true], ['disabled', true], [null, true], ['active', false], ['active', true]] as [$state, $approval]) {
            $expected = $state === 'active' && $approval;
            $user = new User;
            $user->setRawAttributes(['id' => 7, 'account_state' => $state]);
            $gate = $this->createMock(Gate::class);
            $gate->method('has')->willReturn(true);
            $gate->expects($state === 'active' ? $this->once() : $this->never())->method('forUser')->with($user)->willReturnSelf();
            $gate->method('allows')->with('complete-login')->willReturn($approval);
            $guard = $this->createMock(SessionGuard::class);
            $guard->expects($this->once())->method('attemptWhen')->willReturnCallback(
                function (array $credentials, Closure $callback, bool $remember) use ($user): bool {
                    $this->assertSame('active', $credentials['account_state']);
                    $this->assertSame('person@example.invalid', $credentials['email']);
                    $this->assertSame(str_repeat('x', 15), $credentials['password']);
                    $this->assertFalse($remember);

                    return $callback($user);
                }
            );
            $session = $this->createMock(Session::class);
            $guard->expects($expected ? $this->once() : $this->never())->method('getSession')->willReturn($session);
            $session->expects($expected ? $this->once() : $this->never())->method('regenerate')->with(true)->willReturn(true);

            $this->assertSame($expected, (new SessionAuthenticationWorkflow($guard, $gate))
                ->login('person@example.invalid', str_repeat('x', 15)));
        }
    }

    public function test_invalid_credentials_do_not_rotate_the_session(): void
    {
        $gate = $this->createMock(Gate::class);
        $gate->method('has')->willReturn(true);
        $gate->expects($this->never())->method('forUser');
        $guard = $this->createMock(SessionGuard::class);
        $guard->method('attemptWhen')->willReturn(false);
        $guard->expects($this->never())->method('getSession');

        $this->assertFalse((new SessionAuthenticationWorkflow($guard, $gate))
            ->login('person@example.invalid', str_repeat('x', 15)));
    }

    public function test_logout_invalidates_session_and_rotates_csrf_even_if_guard_logout_fails(): void
    {
        foreach ([false, true] as $guardFails) {
            $guard = $this->createMock(SessionGuard::class);
            $logout = $guard->expects($this->once())->method('logout');
            if ($guardFails) {
                $logout->willThrowException(new RuntimeException('Synthetic internal failure.'));
            }
            $session = $this->createMock(Session::class);
            $guard->method('getSession')->willReturn($session);
            $session->expects($this->once())->method('invalidate')->willReturn(true);
            $session->expects($this->once())->method('regenerateToken');
            $guard->expects($this->once())->method('forgetUser');

            try {
                (new SessionAuthenticationWorkflow($guard, $this->createMock(Gate::class)))->logout();
                $this->assertFalse($guardFails);
            } catch (RuntimeException $exception) {
                $this->assertTrue($guardFails);
                $this->assertSame('Sign-out could not be completed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    public function test_failed_session_rotation_triggers_cleanup_and_sanitized_failure(): void
    {
        $gate = $this->createMock(Gate::class);
        $gate->method('has')->willReturn(true);
        $guard = $this->createMock(SessionGuard::class);
        $guard->method('attemptWhen')->willReturn(true);
        $session = $this->createMock(Session::class);
        $guard->method('getSession')->willReturn($session);
        $session->expects($this->once())->method('regenerate')->with(true)->willReturn(false);
        $guard->expects($this->once())->method('logout');
        $session->expects($this->once())->method('invalidate')->willReturn(true);
        $session->expects($this->once())->method('regenerateToken');
        $guard->expects($this->once())->method('forgetUser');

        $this->expectExceptionMessage('Sign-in could not be completed.');
        (new SessionAuthenticationWorkflow($guard, $gate))->login('person@example.invalid', str_repeat('x', 15));
    }
}
