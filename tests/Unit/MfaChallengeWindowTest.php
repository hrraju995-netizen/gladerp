<?php

namespace Tests\Unit;

use App\Http\ExpiringTwoFactorLoginRequest;
use App\Http\RequireFreshMfaChallenge;
use App\MfaChallengeWindow;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MfaChallengeWindowTest extends TestCase
{
    public function test_fortify_request_authorization_checks_window_before_validation_or_controller(): void
    {
        [$request, $window] = $this->start();
        $container = new Container;
        $container->instance(MfaChallengeWindow::class, $window);
        $form = ExpiringTwoFactorLoginRequest::createFrom($request);
        $form->setContainer($container);
        $this->assertTrue($form->authorize());
        $form->session()->forget(MfaChallengeWindow::KEY);

        $this->expectException(HttpException::class);
        $form->authorize();
    }

    public function test_start_rotates_session_and_does_not_grant_mfa_access(): void
    {
        [$request, $window] = $this->start();
        $proof = $request->session()->get(MfaChallengeWindow::KEY);
        $this->assertNotSame(str_repeat('a', 40), $request->session()->getId());
        $this->assertSame(300, $proof['expires_at'] - $proof['issued_at']);
        $this->assertSame('7', $proof['user_id']);
        $this->assertFalse($request->session()->get('login.remember'));
        $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        $called = 0;
        (new RequireFreshMfaChallenge($window))->handle($request, function () use (&$called): Response {
            $called++;

            return new Response;
        });
        $this->assertSame(1, $called);
    }

    public function test_expired_future_malformed_or_differently_bound_challenge_denies_handler(): void
    {
        foreach (['expired', 'future', 'duration', 'missing', 'user', 'session', 'input'] as $case) {
            [$request, $window] = $this->start();
            $proof = $request->session()->get(MfaChallengeWindow::KEY);
            if ($case === 'expired') {
                $proof['issued_at'] = time() - 301;
                $proof['expires_at'] = $proof['issued_at'] + 300;
            } elseif ($case === 'future') {
                $proof['issued_at'] = time() + 300;
                $proof['expires_at'] = $proof['issued_at'] + 300;
            } elseif ($case === 'duration') {
                $proof['expires_at']++;
            } elseif ($case === 'user') {
                $proof['user_id'] = '8';
            } elseif ($case === 'session') {
                $proof['session_id'] = str_repeat('b', 40);
            } else {
                $request->merge(['login' => ['challenge_window' => $proof]]);
                $proof = $case === 'missing' ? null : 'malformed';
            }
            $request->session()->put(MfaChallengeWindow::KEY, $proof);
            $called = 0;

            try {
                (new RequireFreshMfaChallenge($window))->handle($request, function () use (&$called): Response {
                    $called++;

                    return new Response;
                });
                $this->fail('Invalid challenge reached handler.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }

            $this->assertSame(0, $called);
            $this->assertNull($request->session()->get('login'));
        }
    }

    /** @return array{Request, MfaChallengeWindow} */
    private function start(): array
    {
        $request = Request::create('/synthetic-challenge');
        $session = new Store('synthetic', new ArraySessionHandler(60), str_repeat('a', 40));
        $request->setLaravelSession($session);
        $session->put(['login.id' => 7, 'login.remember' => true, VerifiedMfaSession::KEY => ['old' => true]]);
        $user = new User;
        $user->setRawAttributes(['id' => 7, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_confirmed_at' => '2026-11-15']);
        $window = new MfaChallengeWindow;
        $window->start($request, $user);

        return [$request, $window];
    }
}
