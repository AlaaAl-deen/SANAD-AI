<x-shared::layouts.guest title="Sign in">
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-semibold">Sign in</h1>
            <p class="mt-1 text-sm text-slate-600">Use your SANAD AI account.</p>
        </div>
        @if (session('status')) <x-shared::components.alert type="success">{{ session('status') }}</x-shared::components.alert> @endif
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.login.store') }}" class="space-y-4">
            @csrf
            <x-shared::components.form-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-shared::components.form-input name="password" label="Password" type="password" autocomplete="current-password" required />
            <button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white hover:bg-indigo-800">Sign in</button>
        </form>
        <div class="flex justify-between text-sm"><a class="text-indigo-700 underline" href="{{ route('identity.password.request') }}">Forgot password?</a><a class="text-indigo-700 underline" href="{{ route('identity.register') }}">Create account</a></div>
    </div>
</x-shared::layouts.guest>
