<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function __construct(private AuditService $audit)
    {
    }

    public function show(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string'],
        ]);

        $login = Str::lower(trim($credentials['login']));
        $throttleKey = 'login:' . $login . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'login' => "Trop de tentatives. Réessayez dans {$seconds} secondes.",
            ]);
        }

        $user = User::where('login', $login)->first();

        if ($user && $user->isLocked()) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'login' => 'Compte temporairement verrouillé. Réessayez plus tard.',
            ]);
        }

        if ($user) {
            $passwordOk = Hash::check($credentials['password'], $user->password);
        } else {
            Hash::make($credentials['password']); // temps de réponse identique
            $passwordOk = false;
        }

        if (! $passwordOk || ! $user->isActive()) {
            RateLimiter::hit($throttleKey, 60);
            $this->registerFailure($user, $login);

            throw ValidationException::withMessages([
                'login' => 'Identifiant ou mot de passe incorrect, ou compte indisponible.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        $user->forceFill([
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
        ])->save();

        Auth::login($user);
        $request->session()->regenerate();

        $this->audit->log('auth.login', $user, [], $user);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function registerFailure(?User $user, string $login): void
    {
        $this->audit->log('auth.login_failed', $user, ['login' => $login]);

        if (! $user) {
            return;
        }

        $attempts = $user->failed_login_attempts + 1;
        $max = (int) Setting::get('login_max_attempts', 5);

        if ($attempts >= $max) {
            $minutes = (int) Setting::get('login_lockout_minutes', 15);

            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => now()->addMinutes($minutes),
            ])->save();

            $this->audit->log('auth.locked', $user, ['minutes' => $minutes]);

            return;
        }

        $user->forceFill(['failed_login_attempts' => $attempts])->save();
    }
}