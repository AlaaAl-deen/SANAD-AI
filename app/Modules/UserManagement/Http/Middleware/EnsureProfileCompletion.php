<?php

namespace App\Modules\UserManagement\Http\Middleware;

use App\Modules\UserManagement\Models\PersonalProfile;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureProfileCompletion
{
    private const ALLOWED_ROUTE_PATTERNS = [
        'identity.logout',
        'usermanagement.profile.show',
        'usermanagement.profile.update',
        'usermanagement.profile.completion.show',
        'usermanagement.profile.phones.*',
        'api.v1.usermanagement.profile.show',
        'api.v1.usermanagement.profile.update',
        'api.v1.usermanagement.profile.phones.store',
        'api.v1.usermanagement.profile.phones.update',
        'api.v1.usermanagement.profile.phones.destroy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();

        if ($routeName !== null && $this->isAllowedRoute($routeName)) {
            return $next($request);
        }

        $userId = $request->user()?->getAuthIdentifier();
        $isComplete = $userId !== null && PersonalProfile::query()
            ->where('user_id', $userId)
            ->where('profile_completion_status', 'complete')
            ->exists();

        if ($isComplete) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'error' => 'PROFILE_INCOMPLETE',
                'message' => 'Complete your personal profile to access this feature.',
            ], 403);
        }

        return redirect()->route('usermanagement.profile.completion.show');
    }

    private function isAllowedRoute(string $routeName): bool
    {
        foreach (self::ALLOWED_ROUTE_PATTERNS as $pattern) {
            if (Str::is($pattern, $routeName)) {
                return true;
            }
        }

        return false;
    }
}
