<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Rules\PasswordByteLength;
use App\Modules\Identity\Services\IdentityAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function forgotCreate(): View
    {
        return view('identity::auth.forgot-password');
    }

    public function forgotStore(Request $request, IdentityAudit $audit): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $audit->record('password_reset.requested', attemptedIdentity: $validated['email']);

        try {
            Password::sendResetLink(['email' => $validated['email']]);
        } catch (\Throwable $exception) {
            Log::channel(config('audit.operations_channel', 'operations'))->error(
                'identity.password_reset_email_queue_failed',
                ['error_class' => $exception::class],
            );
        }

        return back()->with('status', 'If the address is eligible, password reset instructions will be sent shortly.');
    }

    public function resetCreate(string $token): View|Response
    {
        return response()->view('identity::auth.reset-password', [
            'token' => $token,
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function resetStore(Request $request, string $token, IdentityAudit $audit): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'confirmed', 'string', 'min:8', new PasswordByteLength],
            'password_confirmation' => ['required', 'string', new PasswordByteLength],
        ]);

        $resetCompleted = false;
        $status = Password::reset(
            ['email' => $validated['email'], 'password' => $validated['password'], 'password_confirmation' => $validated['password_confirmation'], 'token' => $token],
            function (User $user, string $password) use (&$resetCompleted): void {
                DB::transaction(function () use ($user, $password, &$resetCompleted): void {
                    if ($user->status !== 'active') {
                        return;
                    }

                    $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                    DB::table('sessions')->where('user_id', $user->getKey())->delete();
                    $user->tokens()->delete();
                    $resetCompleted = true;
                });
            },
        );

        if ($status === Password::PASSWORD_RESET && $resetCompleted) {
            $audit->record('password.reset', attemptedIdentity: $validated['email']);

            return redirect()->route('identity.login')->with('status', 'Your password has been reset. Sign in to continue.');
        }

        return back()->withErrors(['email' => 'The reset request is invalid or expired.']);
    }

    public function change(Request $request, IdentityAudit $audit): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', 'string', 'min:8', new PasswordByteLength],
            'password_confirmation' => ['required', 'string', new PasswordByteLength],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'The current password is incorrect.']);
        }

        DB::transaction(function () use ($user, $validated, $request): void {
            $user->forceFill(['password' => $validated['password'], 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')
                ->where('user_id', $user->getKey())
                ->where('id', '<>', $request->session()->getId())
                ->delete();
            $user->tokens()->delete();
        });

        $audit->record('password.changed', (int) $user->getKey());

        return back()->with('status', 'Your password has been changed.');
    }

    public function logoutAll(Request $request, IdentityAudit $audit): RedirectResponse
    {
        $validated = $request->validate(['current_password' => ['required', 'string']]);
        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'The current password is incorrect.']);
        }

        DB::transaction(function () use ($user): void {
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            $user->tokens()->delete();
        });

        $audit->record('logout_all.succeeded', (int) $user->getKey());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('identity.login')->with('status', 'You have been signed out on all devices.');
    }
}
