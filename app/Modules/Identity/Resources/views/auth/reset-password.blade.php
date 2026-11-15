<x-shared::layouts.guest title="Choose new password">
    <div class="space-y-6"><h1 class="text-2xl font-semibold">Choose a new password</h1>
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.password.update', ['token' => $token]) }}" class="space-y-4">@csrf
            <x-shared::components.form-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-shared::components.form-input name="password" label="New password" type="password" autocomplete="new-password" required />
            <x-shared::components.form-input name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" required />
            <button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white">Reset password</button>
        </form>
    </div>
</x-shared::layouts.guest>
