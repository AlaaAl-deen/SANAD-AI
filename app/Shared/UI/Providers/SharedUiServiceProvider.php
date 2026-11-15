<?php

namespace App\Shared\UI\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the Shared UI view namespace and anonymous components.
 *
 * Shared UI owns presentation only. It defines no routes, middleware,
 * policies, commands, or business services, and it does not import any
 * module namespace.
 */
class SharedUiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $views = __DIR__.'/../Resources/views';

        $this->loadViewsFrom($views, 'shared');

        // Exactly one anonymous component path may be registered for the
        // "shared" prefix. Blade derives its internal view-finder namespace
        // from a hash of the prefix alone, so a second registration with the
        // same prefix would overwrite this one and silently break either the
        // layouts or the components. Components are therefore addressed as
        // <x-shared::components.*> and layouts as <x-shared::layouts.*>.
        Blade::anonymousComponentPath($views, 'shared');
    }
}
