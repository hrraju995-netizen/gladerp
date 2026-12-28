<?php

declare(strict_types=1);

namespace App\Http;

use App\PasswordRecovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

use function Illuminate\Support\defer;

final class PasswordRecoveryController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function forgot(): Response
    {
        return response()->view('portal.password-recovery', ['reset' => false], 200, self::HEADERS);
    }

    public function send(Request $request): RedirectResponse
    {
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];

        defer(static function () use ($email): void {
            try {
                app(PasswordRecovery::class)->sendLink($email);
            } catch (Throwable) {
                Log::warning('Password recovery email could not be processed.');
            }
        });

        return redirect()->route('password.request')->with('recovery_status', __('erp.reset_link_requested'))
            ->withHeaders(self::HEADERS);
    }

    public function show(): Response
    {
        return $this->resetForm();
    }

    public function update(Request $request, PasswordRecovery $recovery): Response|RedirectResponse
    {
        $validator = Validator::make($request->only('token', 'password', 'password_confirmation'), [
            'token' => ['required', 'string', 'max:2048', 'regex:/\A[A-Za-z0-9+\/=]+\z/'],
            'password' => ['required', 'string', 'min:15', 'max:128', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ]);
        if ($validator->fails()) {
            if ($validator->errors()->has('token')) {
                return $this->resetForm(error: __('erp.reset_link_invalid'), status: 422);
            }

            return $this->resetForm($request->string('token')->toString(), __('erp.reset_password_invalid'), 422);
        }

        $data = $validator->validated();
        try {
            $updated = $recovery->reset($data['token'], $data['password']);
        } catch (Throwable) {
            Log::warning('Password reset could not be completed.');

            return $this->resetForm($data['token'], __('erp.reset_temporarily_unavailable'), 503);
        }

        if (! $updated) {
            return $this->resetForm(error: __('erp.reset_link_invalid'), status: 422);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('erp.login')->with('recovery_status', __('erp.reset_password_success'))
            ->withHeaders(self::HEADERS);
    }

    private function resetForm(?string $token = null, ?string $error = null, int $status = 200): Response
    {
        return response()->view('portal.password-recovery', [
            'reset' => true,
            'token' => $token,
            'resetError' => $error,
        ], $status, self::HEADERS);
    }
}
