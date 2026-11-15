<x-shared::layouts.guest title="Create account">
    <div class="space-y-6">
        <div><h1 class="text-2xl font-semibold">Create an account</h1><p class="mt-1 text-sm text-slate-600">Start with your email. We will send a verification link.</p></div>
        @if ($errors->any()) <x-shared::components.alert type="error">{{ $errors->first() }}</x-shared::components.alert> @endif
        <form method="POST" action="{{ route('identity.register.store') }}" class="space-y-4">
            @csrf
            <x-shared::components.form-input name="email" label="Email" type="email" autocomplete="email" required />
            <button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white hover:bg-indigo-800">Send verification link</button>
        </form>
        <p class="text-sm"><a class="text-indigo-700 underline" href="{{ route('identity.login') }}">Already have an account? Sign in</a></p>
    </div>
</x-shared::layouts.guest>
