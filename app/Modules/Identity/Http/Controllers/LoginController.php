<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Services\IdentityAudit;
use App\Modules\Identity\Services\LoginPasswordVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('identity::auth.login');
    }

    public function store(Request $request, IdentityAudit $audit, LoginPasswordVerifier $passwords): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string'],
        ]);

        $email = $validated['email'];
        $canonicalIdentity = User::query()->where('email', $email)->value('email') ?? $email;
        $key = $this->limiterKey($canonicalIdentity, (string) $request->ip());

        if (RateLimiter::tooManyAttempts($key, 3)) {
            return back()->withErrors(['email' => 'The sign in details are invalid or temporarily unavailable.'])->onlyInput('email');
        }

        if (strlen($validated['password']) > 72) {
            RateLimiter::hit($key, 15 * 60);
            $audit->record('login.failed', attemptedIdentity: $email);

            return back()->withErrors(['email' => 'The sign in details are invalid or temporarily unavailable.'])->onlyInput('email');
        }

        $user = User::query()->where('email', $email)->first();
        $validPassword = $passwords->verify($user, $validated['password']);

        if (! $validPassword || $user->status !== 'active') {
            RateLimiter::hit($key, 15 * 60);
            $audit->record('login.failed', attemptedIdentity: $email);

            return back()->withErrors(['email' => 'The sign in details are invalid or temporarily unavailable.'])->onlyInput('email');
        }

        RateLimiter::clear($key);
        Auth::login($user, false);
        $request->session()->regenerate();
        $audit->record('login.succeeded', (int) $user->getKey());

        return redirect()->intended(route('identity.home'));
    }

    public function destroy(Request $request, IdentityAudit $audit): RedirectResponse
    {
        $userId = $request->user()?->getAuthIdentifier();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($userId !== null) {
            $audit->record('logout.succeeded', (int) $userId);
        }

        return redirect()->route('identity.login');
    }

    private function limiterKey(string $identity, string $ip): string
    {
        return 'identity.login.'.hash_hmac('sha256', $identity."\0".$ip, (string) config('app.key'));
    }
}
