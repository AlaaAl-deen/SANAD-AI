<x-shared::layouts.guest title="Set password">
    <div class="space-y-6"><div><h1 class="text-2xl font-semibold">Set your password</h1><p class="mt-1 text-sm text-slate-600">Use at least 8 characters. Passwords may contain spaces, symbols and Unicode.</p></div>
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.registration.password.store') }}" class="space-y-4">@csrf
            <x-shared::components.form-input name="password" label="Password" type="password" autocomplete="new-password" required />
            <x-shared::components.form-input name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" required />
            <button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white">Create account</button>
        </form>
    </div>
</x-shared::layouts.guest>
