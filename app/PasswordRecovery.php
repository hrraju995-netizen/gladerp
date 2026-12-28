<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use RuntimeException;

final class PasswordRecovery
{
    public function __construct(
        private Connection $connection,
        private Encrypter $encrypter,
        private HashManager $hashing,
    ) {}

    public function sendLink(string $email): void
    {
        $mailer = (string) config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");
        $baseUrl = rtrim((string) config('app.url'), '/');
        $url = parse_url($baseUrl);
        if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)
            || ! isset($url['host'], $url['scheme'])
            || ! in_array($url['scheme'], app()->isLocal() ? ['http', 'https'] : ['https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)) !== []) {
            throw new RuntimeException('Password recovery mail is unavailable.');
        }

        $payload = $this->connection->transaction(function () use ($email): ?string {
            $user = $this->lockActiveUser($email);
            if ($user === null) {
                return null;
            }

            $tokens = $this->tokens();
            if ($tokens->recentlyCreatedToken($user)) {
                return null;
            }

            return $this->encrypter->encrypt(json_encode([
                'email' => $user->email,
                'version' => $user->account_access_version,
                'secret' => $tokens->create($user),
            ], JSON_THROW_ON_ERROR), false);
        });

        if ($payload === null) {
            return;
        }

        $link = $baseUrl.route('password.reset', [], false).'#token='.rawurlencode($payload);
        $minutes = (int) config('auth.passwords.users.expire', 60);
        Mail::mailer($mailer)->raw(
            __('erp.reset_email_body', ['link' => $link, 'minutes' => $minutes]),
            fn (Message $message): Message => $message->to($email)->subject(__('erp.reset_password_title')),
        );
    }

    public function reset(#[\SensitiveParameter] string $payload, #[\SensitiveParameter] string $password): bool
    {
        if (! mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")
            || mb_strlen($password, 'UTF-8') < 15 || mb_strlen($password, 'UTF-8') > 128) {
            return false;
        }

        try {
            $token = json_decode($this->encrypter->decrypt($payload, false), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return false;
        }

        if (! is_array($token) || ! is_string($token['email'] ?? null)
            || ! AccountAccessVersion::valid($token['version'] ?? null)
            || ! is_string($token['secret'] ?? null)) {
            return false;
        }

        return $this->connection->transaction(function () use ($token, $password): bool {
            $user = $this->lockActiveUser($token['email']);
            if ($user === null || $user->account_access_version !== $token['version']) {
                return false;
            }

            $tokens = $this->tokens();
            if (! $tokens->exists($user, $token['secret'])) {
                return false;
            }

            $hash = $this->hashing->driver('argon2id')->make($password);
            if ($this->connection->table('users')->where('id', $user->getKey())->update([
                'password' => $hash,
                'account_access_version' => $user->account_access_version + 1,
                'remember_token' => null,
                'updated_at' => now(),
            ]) !== 1) {
                throw new RuntimeException('Password reset could not be confirmed.');
            }

            $tokens->delete($user);

            return true;
        });
    }

    private function lockActiveUser(string $email): ?User
    {
        $row = $this->connection->table('users')->where('email', $email)->lockForUpdate()
            ->first(['id', 'email', 'account_state', 'account_access_version']);
        if ($row === null || ! AccountState::permitsAuthenticationForStoredValue($row->account_state)
            || ! AccountAccessVersion::valid($row->account_access_version)
            || $row->account_access_version === 2147483647) {
            return null;
        }

        $user = new User;
        $user->setRawAttributes((array) $row);

        return $user;
    }

    private function tokens(): DatabaseTokenRepository
    {
        $broker = Password::broker('users');
        $tokens = $broker instanceof PasswordBroker ? $broker->getRepository() : null;
        if (! $tokens instanceof DatabaseTokenRepository || $tokens->getConnection() !== $this->connection) {
            throw new RuntimeException('Password recovery token storage is unavailable.');
        }

        return $tokens;
    }
}
