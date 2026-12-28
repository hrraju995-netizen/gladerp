<?php

namespace Tests\Unit;

use App\ClearAuthenticationSession;
use App\Http\ClearFailedMfaChallenge;
use App\Http\EndSignInController;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthenticationCleanupTest extends TestCase
{
    public function test_logout_removes_all_session_state_and_rotates_session_and_csrf(): void
    {
        $request = $this->request();
        $oldId = $request->session()->getId();
        $oldToken = $request->session()->token();
        $response = (new EndSignInController($this->cleanup()))($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertNull($request->session()->get('login'));
        $this->assertNull($request->session()->get('auth'));
        $this->assertNull($request->user());
        $this->assertNotSame($oldId, $request->session()->getId());
        $this->assertNotSame($oldToken, $request->session()->token());
    }

    public function test_failure_responses_including_redirects_clear_state_and_hide_response_details(): void
    {
        foreach ([302, 422, 500] as $status) {
            $request = $this->request();
            $response = (new ClearFailedMfaChallenge($this->cleanup()))->handle(
                $request, fn (): Response => new Response('synthetic private detail', $status),
            );
            $this->assertSame($status === 422 ? 422 : 503, $response->getStatusCode());
            $this->assertStringNotContainsString('synthetic private detail', $response->getContent());
            $this->assertNull($request->session()->get('login'));
            $this->assertNull($request->user());
        }
    }

    public function test_controller_exception_and_guard_failure_do_not_skip_session_cleanup(): void
    {
        $request = $this->request();
        try {
            (new ClearFailedMfaChallenge($this->cleanup(true)))->handle($request, function (): never {
                throw new RuntimeException('synthetic private detail');
            });
            $this->fail('Failed challenge returned success.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertNull($exception->getPrevious());
            $this->assertSame('Sign-in could not be completed.', $exception->getMessage());
        }
        $this->assertNull($request->session()->get('login'));
        $this->assertNull($request->user());
    }

    public function test_success_response_is_preserved_without_logout(): void
    {
        $guard = $this->createMock(SessionGuard::class);
        $guard->expects($this->never())->method('logout');
        $guard->expects($this->never())->method('forgetUser');
        $request = $this->request();
        $response = new Response('', 204);
        $this->assertSame($response, (new ClearFailedMfaChallenge(new ClearAuthenticationSession($guard)))
            ->handle($request, fn (): Response => $response));
        $this->assertSame(7, $request->session()->get('login.id'));
    }

    private function cleanup(bool $fails = false): ClearAuthenticationSession
    {
        $guard = $this->createMock(SessionGuard::class);
        $logout = $guard->expects($this->once())->method('logout');
        if ($fails) {
            $logout->willThrowException(new RuntimeException('synthetic guard failure'));
        }
        $guard->expects($this->once())->method('forgetUser');

        return new ClearAuthenticationSession($guard);
    }

    private function request(): Request
    {
        $request = Request::create('/synthetic', 'POST');
        $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60)));
        $request->session()->regenerateToken();
        $request->session()->put(['login.id' => 7, 'auth.verified_mfa' => ['synthetic' => true]]);
        $request->setUserResolver(fn (): object => (object) ['id' => 7]);

        return $request;
    }
}
