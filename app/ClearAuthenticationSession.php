<?php

namespace App;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Throwable;

final class ClearAuthenticationSession
{
    public function __construct(private SessionGuard $guard) {}

    public function clear(Request $request): bool
    {
        $cleaned = $request->hasSession();

        foreach ([
            fn () => $this->guard->logout(),
            fn () => $request->hasSession() ? $request->session()->flush() : null,
            fn () => $request->hasSession() ? $request->session()->invalidate() : null,
            fn () => $request->hasSession() ? $request->session()->regenerateToken() : null,
            fn () => $this->guard->forgetUser(),
        ] as $cleanup) {
            try {
                if ($cleanup() === false) {
                    $cleaned = false;
                }
            } catch (Throwable) {
                $cleaned = false;
            }
        }

        $request->setUserResolver(fn (): null => null);

        return $cleaned;
    }
}
