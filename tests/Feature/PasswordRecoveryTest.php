<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\AccountAccessVersion;
use App\Models\User;
use App\Providers\ErpRuntimeServiceProvider;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class PasswordRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'app.url' => 'https://erp.example.test',
        ]);
        ErpRuntimeServiceProvider::activateRuntime($this->app);
    }

    public function test_guest_forms_generic_response_and_secret_safe_validation(): void
    {
        config(['mail.default' => 'smtp']);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))->method('transaction')
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $users = $this->createMock(Builder::class);
        $users->method('where')->willReturnSelf();
        $users->method('lockForUpdate')->willReturnSelf();
        $users->expects($this->exactly(2))->method('first')->willReturn(null);
        $connection->method('table')->with('users')->willReturn($users);
        $this->app->instance(Connection::class, $connection);

        $this->get('/login')->assertOk()->assertSee('/forgot-password');
        $this->get('/forgot-password')->assertOk()->assertSee('name="_token"', false);
        $this->get('/reset-password')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('name="password_confirmation"', false);

        foreach (['active@example.test', 'unknown@example.test'] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertRedirect('/forgot-password')
                ->assertSessionHas('recovery_status', __('erp.reset_link_requested'));
        }

        $this->post('/reset-password', [
            'token' => 'opaque-token-is-invalid',
            'password' => 'secret not for session',
            'password_confirmation' => 'different password',
        ])->assertUnprocessable()->assertDontSee('opaque-token-is-invalid')
            ->assertSessionMissing('_old_input');
    }

    public function test_issued_link_resets_once_and_stale_or_disabled_accounts_cannot_reuse_it(): void
    {
        config(['mail.default' => 'smtp']);
        $email = 'active@example.test';
        $password = 'A new strong phrase 123';
        $row = (object) ['id' => 7, 'email' => $email, 'account_state' => 'active', 'account_access_version' => 2];
        $connection = $this->createMock(Connection::class);
        $connection->method('transaction')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $users = $this->createMock(Builder::class);
        $users->method('where')->willReturnSelf();
        $users->method('lockForUpdate')->willReturnSelf();
        $users->method('first')->willReturn($row);
        $users->expects($this->once())->method('update')->willReturnCallback(function (array $values) use ($row, $password): int {
            $this->assertTrue(app(HashManager::class)->driver('argon2id')->check($password, $values['password']));
            $this->assertSame(3, $values['account_access_version']);
            $this->assertNull($values['remember_token']);
            $this->assertArrayNotHasKey('account_state', $values);
            $this->assertArrayNotHasKey('two_factor_secret', $values);
            $row->account_access_version = 3;

            return 1;
        });
        $connection->method('table')->with('users')->willReturn($users);
        $this->app->instance(Connection::class, $connection);

        $tokens = $this->createMock(DatabaseTokenRepository::class);
        $tokens->method('getConnection')->willReturn($connection);
        $tokens->method('recentlyCreatedToken')->willReturn(false);
        $tokens->expects($this->once())->method('create')->willReturn('synthetic-secret');
        $tokens->expects($this->exactly(2))->method('exists')->with(
            $this->callback(static fn (User $user): bool => $user->email === $email),
            'synthetic-secret',
        )->willReturn(false, true);
        $tokens->expects($this->once())->method('delete');
        $broker = $this->createMock(PasswordBroker::class);
        $broker->method('getRepository')->willReturn($tokens);
        Password::shouldReceive('broker')->with('users')->andReturn($broker);

        $linkToken = null;
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->once())->method('raw')->willReturnCallback(function (string $text) use (&$linkToken): void {
            $this->assertMatchesRegularExpression('~https://erp\.example\.test/reset-password#token=\S+~', $text);
            preg_match('/#token=(\S+)/', $text, $match);
            $linkToken = rawurldecode($match[1]);
        });
        Mail::shouldReceive('mailer')->once()->with('smtp')->andReturn($mailer);

        $this->post('/forgot-password', ['email' => $email], ['Host' => 'untrusted.example.test'])
            ->assertRedirect();
        $this->assertIsString($linkToken);

        $data = ['token' => $linkToken, 'password' => $password, 'password_confirmation' => $password];
        $row->account_state = 'disabled';
        $this->post('/reset-password', $data)->assertUnprocessable()->assertDontSee($linkToken);
        $row->account_state = 'active';
        $this->post('/reset-password', $data)->assertUnprocessable()->assertDontSee($linkToken);
        $this->post('/reset-password', $data)->assertRedirect('/login')
            ->assertSessionHas('recovery_status', __('erp.reset_password_success'));
        $this->assertGuest('web');
        $this->post('/reset-password', $data)->assertUnprocessable()->assertDontSee($linkToken);
    }

    public function test_old_password_only_session_loses_access_after_reset(): void
    {
        config(['business.mfa_required' => false]);
        $connection = $this->createMock(Connection::class);
        $users = $this->createMock(Builder::class);
        $users->method('useWritePdo')->willReturnSelf();
        $users->method('where')->willReturnSelf();
        $users->method('first')->willReturn((object) ['id' => 7, 'account_state' => 'active', 'account_access_version' => 3]);
        $connection->method('table')->with('users')->willReturn($users);
        $this->app->instance(Connection::class, $connection);
        Route::get('/__test/protected-account', static fn (): string => 'current session')
            ->middleware(['web', 'auth:web', 'account.active']);
        $user = new User;
        $user->setRawAttributes(['id' => 7, 'account_state' => 'active', 'account_access_version' => 3]);

        $this->actingAs($user, 'web')->withSession([AccountAccessVersion::SESSION_KEY => 3])
            ->get('/__test/protected-account')->assertOk();
        $this->withSession([AccountAccessVersion::SESSION_KEY => 2])
            ->get('/__test/protected-account')->assertRedirect('/login');
        $this->assertGuest('web');
    }
}
