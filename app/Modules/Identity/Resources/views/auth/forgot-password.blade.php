<x-shared::layouts.guest title="Reset password">
    <div class="space-y-6"><div><h1 class="text-2xl font-semibold">Reset your password</h1><p class="mt-1 text-sm text-slate-600">Enter your email to receive reset instructions if the account is eligible.</p></div>
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.password.email') }}" class="space-y-4">@csrf
            <x-shared::components.form-input name="email" label="Email" type="email" autocomplete="email" required />
            <button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white">Send reset link</button>
        </form>
        <a class="text-sm text-indigo-700 underline" href="{{ route('identity.login') }}">Back to sign in</a>
    </div>
</x-shared::layouts.guest>
