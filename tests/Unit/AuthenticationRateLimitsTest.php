<?php

namespace Tests\Unit;

use App\AuthenticationRateLimits;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

class AuthenticationRateLimitsTest extends TestCase
{
    public function test_identity_limit_survives_ip_changes_and_email_case_variations(): void
    {
        $limits = new AuthenticationRateLimits;
        $first = $limits->login($this->request('User@example.invalid', '192.0.2.1'));
        $second = $limits->login($this->request(' user@EXAMPLE.invalid ', '192.0.2.2'));

        $this->assertSame($first[1]->key, $second[1]->key);
        $this->assertNotSame($first[0]->key, $second[0]->key);
        $this->assertSame(5, $first[1]->maxAttempts);
        $this->assertSame(60, $first[1]->decaySeconds);
        $this->assertStringNotContainsString('example.invalid', $first[1]->key);
    }

    public function test_ip_limit_survives_rotating_login_identities(): void
    {
        $limits = new AuthenticationRateLimits;
        $first = $limits->login($this->request('one@example.invalid', '192.0.2.1'));
        $second = $limits->login($this->request('two@example.invalid', '192.0.2.1'));

        $this->assertSame($first[0]->key, $second[0]->key);
        $this->assertNotSame($first[1]->key, $second[1]->key);
        $this->assertSame(20, $first[0]->maxAttempts);
        $this->assertSame(60, $first[0]->decaySeconds);
    }

    public function test_challenge_identity_comes_from_session_not_request_input(): void
    {
        $limits = new AuthenticationRateLimits;
        $first = $this->request('one@example.invalid', '192.0.2.1');
        $second = $this->request('two@example.invalid', '192.0.2.2');

        foreach ([$first, $second] as $request) {
            $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60)));
            $request->session()->put('login.id', 7);
        }

        $first->merge(['login' => ['id' => 99], 'code' => '111111', 'recovery_code' => 'synthetic-one']);
        $second->merge(['login' => ['id' => 100], 'code' => '222222', 'recovery_code' => 'synthetic-two']);

        $this->assertSame($limits->challenge($first)[1]->key, $limits->challenge($second)[1]->key);
        $this->assertNotSame($limits->challenge($first)[0]->key, $limits->challenge($second)[0]->key);
        $this->assertSame(5, $limits->challenge($first)[1]->maxAttempts);
        $this->assertSame(20, $limits->challenge($first)[0]->maxAttempts);
    }

    public function test_malformed_identity_and_missing_session_have_bounded_fallback_keys(): void
    {
        $limits = new AuthenticationRateLimits;
        $first = $this->request('', '192.0.2.1');
        $second = $this->request('', '192.0.2.1');
        $first->merge(['email' => ['unexpected']]);
        $second->merge(['email' => null]);

        $this->assertSame($limits->login($first)[1]->key, $limits->login($second)[1]->key);
        $this->assertSame($limits->challenge($first)[1]->key, $limits->challenge($second)[1]->key);
        $this->assertNotSame($limits->login($first)[1]->key, $limits->challenge($first)[1]->key);
    }

    private function request(string $email, string $ip): Request
    {
        return Request::create('/synthetic-login', 'POST', ['email' => $email], server: ['REMOTE_ADDR' => $ip]);
    }
}
