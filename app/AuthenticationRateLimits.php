<?php

namespace App;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

final class AuthenticationRateLimits
{
    /** @return array<int, Limit> */
    public function login(Request $request): array
    {
        $email = $request->input('email');
        $identity = is_string($email) ? strtolower(trim($email)) : '';

        return [
            Limit::perMinute(20)->by('login-ip:'.$this->digest($request->ip() ?? 'unknown')),
            Limit::perMinute(5)->by('login-identity:'.$this->digest($identity)),
        ];
    }

    /** @return array<int, Limit> */
    public function challenge(Request $request): array
    {
        $identity = $request->hasSession() ? $request->session()->get('login.id') : null;
        $identity = is_int($identity) || is_string($identity) ? (string) $identity : 'missing';

        return [
            Limit::perMinute(20)->by('mfa-ip:'.$this->digest($request->ip() ?? 'unknown')),
            Limit::perMinute(5)->by('mfa-identity:'.$this->digest($identity)),
        ];
    }

    private function digest(string $value): string
    {
        return hash('sha256', $value);
    }

    /** @return array<int, Limit> */
    public function passwordLink(Request $request): array
    {
        $email = $request->input('email');
        $identity = is_string($email) ? strtolower(trim($email)) : '';

        return [
            Limit::perMinute(10)->by('password-link-ip:'.$this->digest($request->ip() ?? 'unknown')),
            Limit::perMinute(3)->by('password-link-identity:'.$this->digest($identity)),
        ];
    }

    public function passwordReset(Request $request): Limit
    {
        return Limit::perMinute(10)->by('password-reset-ip:'.$this->digest($request->ip() ?? 'unknown'));
    }
}
