<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use RuntimeException;
use Throwable;

/**
 * Not connected to routes. The complete-login Gate remains undefined until
 * trusted MFA completion, throttling and runtime integration are reviewed.
 */
final class SessionAuthenticationWorkflow
{
    public function __construct(private SessionGuard $guard, private Gate $gate) {}

    public function login(string $email, #[\SensitiveParameter] string $password): bool
    {
        if (! $this->gate->has('complete-login')) {
            throw new RuntimeException('Login is not enabled.');
        }

        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")
            || mb_strlen($password, 'UTF-8') < 15 || mb_strlen($password, 'UTF-8') > 128) {
            return false;
        }

        try {
            $accepted = $this->guard->attemptWhen([
                'email' => $email,
                'password' => $password,
                'account_state' => AccountState::Active->value,
            ], function (mixed $user): bool {
                return $user instanceof User
                    && AccountState::permitsAuthenticationForStoredValue($user->getAttributes()['account_state'] ?? null)
                    && $this->gate->forUser($user)->allows('complete-login');
            }, false);

            if (! $accepted) {
                return false;
            }

            if (! $this->guard->getSession()->regenerate(true)) {
                throw new RuntimeException('Session rotation failed.');
            }

            return true;
        } catch (Throwable) {
            try {
                $this->logout();
            } catch (Throwable) {
                // Cleanup failure must not expose credentials or internal exceptions.
            }

            throw new RuntimeException('Sign-in could not be completed.');
        }
    }

    /**
     * Future HTTP wiring must use a CSRF-protected state-changing request.
     * This is not an implementation of logout on every device.
     */
    public function logout(): void
    {
        $failed = false;

        try {
            $this->guard->logout();
        } catch (Throwable) {
            $failed = true;
        }

        try {
            if (! $this->guard->getSession()->invalidate()) {
                $failed = true;
            }
        } catch (Throwable) {
            $failed = true;
        }

        try {
            $this->guard->getSession()->regenerateToken();
        } catch (Throwable) {
            $failed = true;
        }

        $this->guard->forgetUser();

        if ($failed) {
            throw new RuntimeException('Sign-out could not be completed.');
        }
    }
}
