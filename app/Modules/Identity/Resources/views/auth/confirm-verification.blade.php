<x-shared::layouts.guest title="Confirm email">
    <div class="space-y-5"><h1 class="text-2xl font-semibold">Confirm your email</h1><p class="text-sm text-slate-700">Continue to confirm that you opened this link and set your password.</p><form method="POST" action="{{ route('identity.verification.confirm', ['token' => $token]) }}">@csrf<button class="w-full rounded-md bg-indigo-700 px-4 py-2 font-medium text-white">Confirm email</button></form></div>
</x-shared::layouts.guest>
