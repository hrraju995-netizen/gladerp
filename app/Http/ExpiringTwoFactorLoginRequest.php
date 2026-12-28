<?php

namespace App\Http;

use App\AccountAccessVersion;
use App\MfaChallengeWindow;
use App\Models\AccountState;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Database\Connection;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ExpiringTwoFactorLoginRequest extends TwoFactorLoginRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'code' => ['required_without:recovery_code', 'prohibits:recovery_code', 'nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
            'recovery_code' => ['required_without:code', 'prohibits:code', 'nullable', 'string', 'max:256'],
        ];
    }

    public function authorize(): bool
    {
        $this->container->make(MfaChallengeWindow::class)->requireFresh($this);

        return true;
    }

    public function hasChallengedUser(): bool
    {
        try {
            $this->challengedUser();

            return true;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return false;
        }
    }

    public function challengedUser(): User
    {
        $cached = $this->challengedUser;
        $identity = $cached instanceof User ? $cached->getKey() : ($this->hasSession() ? $this->session()->get('login.id') : null);

        if ((! is_int($identity) && ! is_string($identity)) || preg_match('/\A[1-9][0-9]*\z/', (string) $identity) !== 1) {
            $this->denyChallenge();
        }

        try {
            $connection = $this->container->make(Connection::class);
            $name = $connection->getName();
            $row = $connection->table('users')->useWritePdo()->where('id', $identity)->first();
        } catch (Throwable) {
            $this->denyChallenge(503);
        }

        if (! is_string($name) || $name === '' || $row === null
            || (string) ($row->id ?? '') !== (string) $identity
            || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)) {
            $this->denyChallenge();
        }
        if (! AccountAccessVersion::valid($row->account_access_version ?? null)
            || ($cached instanceof User && ($cached->getAttributes()['account_access_version'] ?? null) !== $row->account_access_version)) {
            $this->denyChallenge();
        }

        foreach (['password', 'two_factor_secret', 'two_factor_confirmed_at'] as $field) {
            if (! is_string($row->{$field} ?? null) || $row->{$field} === ''
                || ($cached instanceof User && ($cached->getAttributes()[$field] ?? null) !== $row->{$field})) {
                $this->denyChallenge();
            }
        }

        $user = new User;
        $user->setConnection($name);
        $user->setRawAttributes((array) $row, true);
        $user->exists = true;

        if (! $this->container->make(MfaChallengeWindow::class)->matchesUser($this, $user)) {
            $this->denyChallenge();
        }

        if ($cached instanceof User) {
            return $cached;
        }

        return $this->challengedUser = $user;
    }

    public function remember(): bool
    {
        $this->session()->forget('login.remember');

        return false;
    }

    private function denyChallenge(int $status = 403): never
    {
        $this->challengedUser = null;
        if ($this->hasSession()) {
            $this->session()->forget(['login', VerifiedMfaSession::KEY]);
        }

        throw new HttpException($status, 'Sign-in challenge could not be completed.');
    }
}
