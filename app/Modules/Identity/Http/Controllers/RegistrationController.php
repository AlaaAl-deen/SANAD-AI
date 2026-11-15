<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Identity\Rules\PasswordByteLength;
use App\Modules\Identity\Services\IdentityAudit;
use App\Modules\Identity\Services\RegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class RegistrationController extends Controller
{
    public function create(): View
    {
        return view('identity::auth.register');
    }

    public function store(Request $request, RegistrationService $registrations, IdentityAudit $audit): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $registrations->start($validated['email']);
        $audit->record('registration.requested');

        return redirect()->route('identity.verification.notice')->with('status', 'If the address can be registered, instructions will be sent shortly.');
    }

    public function notice(): View
    {
        return view('identity::auth.verification-notice');
    }

    public function show(string $token, RegistrationService $registrations): View|Response|RedirectResponse
    {
        if ($registrations->findValidToken($token) === null) {
            return redirect()->route('identity.register')->withErrors(['email' => 'This verification link is invalid or expired. Start again to receive a new link.']);
        }

        return response()->view('identity::auth.confirm-verification', ['token' => $token])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function confirm(Request $request, string $token, RegistrationService $registrations, IdentityAudit $audit): RedirectResponse
    {
        $pending = $registrations->confirm($token);

        if ($pending === null) {
            return redirect()->route('identity.register')->withErrors(['email' => 'This verification link is invalid or expired. Start again to receive a new link.']);
        }

        $request->session()->put('identity.pending_registration_id', $pending->getKey());
        $audit->record('registration.email_confirmed');

        return redirect()->route('identity.registration.password.create');
    }

    public function passwordCreate(Request $request): View|RedirectResponse
    {
        if (! $this->pendingIdIsValid($request)) {
            return redirect()->route('identity.register')->withErrors(['email' => 'This registration session has expired. Start again to receive a new link.']);
        }

        return view('identity::auth.set-password');
    }

    public function passwordStore(Request $request, RegistrationService $registrations, IdentityAudit $audit): RedirectResponse
    {
        if (! $this->pendingIdIsValid($request)) {
            return redirect()->route('identity.register')->withErrors(['email' => 'This registration session has expired. Start again to receive a new link.']);
        }

        $validated = $request->validate([
            'password' => ['required', 'confirmed', 'string', 'min:8', new PasswordByteLength],
            'password_confirmation' => ['required', 'string', new PasswordByteLength],
        ]);

        $user = $registrations->createUserFromPending((int) $request->session()->get('identity.pending_registration_id'), $validated['password']);
        $request->session()->forget('identity.pending_registration_id');

        if ($user === null) {
            return redirect()->route('identity.register')->withErrors(['email' => 'This registration session has expired. Start again to receive a new link.']);
        }

        Auth::login($user, false);
        $request->session()->regenerate();
        $audit->record('registration.completed', (int) $user->getKey());

        return redirect()->route('identity.home');
    }

    private function pendingIdIsValid(Request $request): bool
    {
        $id = $request->session()->get('identity.pending_registration_id');

        return is_numeric($id) && PendingRegistration::query()
            ->whereKey((int) $id)
            ->whereNotNull('verified_at')
            ->where('registration_expires_at', '>', now('UTC'))
            ->exists();
    }
}
