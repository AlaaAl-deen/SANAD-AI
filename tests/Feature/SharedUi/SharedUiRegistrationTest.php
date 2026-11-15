<?php

namespace Tests\Feature\SharedUi;

use Tests\TestCase;

class SharedUiRegistrationTest extends TestCase
{
    public function test_shared_view_namespace_resolves_layouts_and_components(): void
    {
        $this->assertTrue(view()->exists('shared::layouts.guest'));
        $this->assertTrue(view()->exists('shared::components.form-input'));
        $this->assertTrue(view()->exists('shared::components.alert'));
    }

    public function test_exactly_one_anonymous_component_path_uses_the_shared_prefix(): void
    {
        $paths = collect(app('blade.compiler')->getAnonymousComponentPaths())
            ->where('prefix', 'shared');

        $this->assertCount(1, $paths);
        $this->assertSame(
            realpath(app_path('Shared/UI/Resources/views')),
            realpath($paths->first()['path'])
        );
    }

    public function test_shared_prefix_resolves_layouts_and_components_end_to_end(): void
    {
        $this->withoutVite();

        $this->blade('<x-shared::layouts.guest title="Sign in">Layout body</x-shared::layouts.guest>')
            ->assertSee('Layout body');

        $this->blade('<x-shared::components.alert>Alert body</x-shared::components.alert>')
            ->assertSee('Alert body');

        $this->blade('<x-shared::components.form-input name="email" label="Email" />')
            ->assertSee('Email');
    }

    public function test_tailwind_source_entries_keep_existing_and_add_shared_ui_and_module_views(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $expected = [
            "@source '../../vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php';",
            "@source '../../storage/framework/views/*.php';",
            "@source '../**/*.blade.php';",
            "@source '../**/*.js';",
            "@source '../../app/Shared/**/*.blade.php';",
            "@source '../../app/Modules/**/*.blade.php';",
        ];

        foreach ($expected as $line) {
            $this->assertStringContainsString($line, $css);
        }
    }

    public function test_vite_configuration_keeps_only_the_existing_entry_points(): void
    {
        $vite = file_get_contents(base_path('vite.config.js'));

        $this->assertMatchesRegularExpression(
            "/input:\s*\[\s*'resources\/css\/app\.css'\s*,\s*'resources\/js\/app\.js'\s*\]/",
            $vite
        );

        $this->assertSame(2, substr_count($vite, 'resources/'));
    }
}
