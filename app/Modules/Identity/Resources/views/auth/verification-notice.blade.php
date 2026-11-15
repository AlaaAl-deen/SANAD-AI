<x-shared::layouts.guest title="Check your email">
    <div class="space-y-4"><h1 class="text-2xl font-semibold">Check your email</h1><x-shared::components.alert type="info">{{ session('status', 'If the address can be registered, instructions will be sent shortly.') }}</x-shared::components.alert><a class="text-indigo-700 underline" href="{{ route('identity.register') }}">Return to registration</a></div>
</x-shared::layouts.guest>
