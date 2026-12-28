<?php

namespace Tests\Unit;

use App\ActiveAccountCredentials;
use App\Http\BeginSignInController;
use App\MfaChallengeWindow;
use App\MfaEnrollmentSession;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Http\Requests\LoginRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BeginSignInTest extends TestCase
{
    public function test_password_check_only_stages_enrollment_or_challenge_and_never_authenticates(): void
    {
        foreach ([false, true] as $confirmed) {
            $request = $this->request();
            $response = ($this->controller($confirmed))($request);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(['next' => $confirmed ? 'mfa-challenge' : 'mfa-enrollment'], $response->getData(true));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $this->assertNull($request->user());
            $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
            $this->assertSame($confirmed, $request->session()->has(MfaChallengeWindow::KEY));
            $this->assertSame(! $confirmed, $request->session()->has(MfaEnrollmentSession::KEY));
            $this->assertSame($confirmed ? 7 : null, $request->session()->get('login.id'));
        }
    }

    public function test_invalid_password_clears_prior_partial_login_state(): void
    {
        $request = $this->request();
        $request->session()->put([MfaEnrollmentSession::KEY => ['old' => true], 'login.id' => 8]);
        $response = ($this->controller(false, false))($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull($request->session()->get('login'));
        $this->assertNull($request->session()->get(MfaEnrollmentSession::KEY));
        $this->assertNull($request->user());
    }

    public function test_enrollment_proof_rejects_other_users_password_changes_and_expiry(): void
    {
        foreach (['user', 'password', 'access-version', 'expired', 'confirmed'] as $change) {
            $request = $this->request();
            $user = new User;
            $user->setRawAttributes(['id' => 7, 'email' => 'person@example.invalid', 'password' => 'synthetic-hash', 'account_state' => 'active', 'account_access_version' => 1]);
            $session = new MfaEnrollmentSession;
            $session->start($request, $user);
            $session->requireUser($request, $user);
            if ($change === 'expired') {
                $proof = $request->session()->get(MfaEnrollmentSession::KEY);
                $proof['issued_at'] = time() - 601;
                $proof['expires_at'] = $proof['issued_at'] + 600;
                $request->session()->put(MfaEnrollmentSession::KEY, $proof);
            } else {
                $changes = match ($change) {
                    'user' => ['id' => 8],
                    'password' => ['password' => 'changed-hash'],
                    'access-version' => ['account_access_version' => 2],
                    'confirmed' => ['two_factor_confirmed_at' => '2026-11-15'],
                };
                $user->setRawAttributes(array_replace($user->getAttributes(), $changes));
            }

            try {
                $session->requireUser($request, $user);
                $this->fail('Invalid enrollment session was accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }

            $this->assertNull($request->session()->get(MfaEnrollmentSession::KEY));
            $this->assertNull($request->session()->get(VerifiedMfaSession::KEY));
        }
    }

    private function controller(bool $confirmed, bool $matches = true): BeginSignInController
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $query = $this->createMock(Builder::class);
        $connection->expects($this->exactly($matches ? 2 : 1))->method('table')->with('users')->willReturn($query);
        $query->method('useWritePdo')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('first')->willReturn((object) [
            'id' => 7, 'email' => 'person@example.invalid', 'password' => 'synthetic-hash',
            'account_state' => 'active', 'account_access_version' => 1, 'two_factor_secret' => $confirmed ? 'synthetic-ciphertext' : null,
            'two_factor_confirmed_at' => $confirmed ? '2026-11-15' : null,
        ]);
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');
        $hasher = $this->createMock(Hasher::class);
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);
        $hasher->expects($this->once())->method('check')->with(str_repeat('x', 15), 'synthetic-hash')->willReturn($matches);
        $hashing->method('driver')->willReturn($hasher);
        $timebox = $this->createMock(Timebox::class);
        $timebox->method('call')->willReturnCallback(fn (callable $callback): mixed => $callback());

        return new BeginSignInController(new ActiveAccountCredentials($connection, $hashing, $timebox), new MfaEnrollmentSession, new MfaChallengeWindow);
    }

    private function request(): LoginRequest
    {
        $request = LoginRequest::create('/synthetic-login', 'POST', ['email' => 'person@example.invalid', 'password' => str_repeat('x', 15)]);
        $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60)));
        $request->setUserResolver(fn (): null => null);

        return $request;
    }
}
