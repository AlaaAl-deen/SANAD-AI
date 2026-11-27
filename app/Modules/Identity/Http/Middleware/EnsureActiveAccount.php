<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Contracts\ActiveAccountContract;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function __construct(private readonly ActiveAccountContract $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $this->accounts->isActive($user)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('identity.login')->withErrors([
            'email' => 'Your account is not currently available for sign in.',
        ]);
    }
}
