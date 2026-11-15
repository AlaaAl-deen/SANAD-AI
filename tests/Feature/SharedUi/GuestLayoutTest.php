<?php

namespace Tests\Feature\SharedUi;

use Tests\TestCase;

class GuestLayoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_it_renders_a_title_and_slot(): void
    {
        $this->blade('<x-shared::layouts.guest title="Sign in">Page body</x-shared::layouts.guest>')
            ->assertSee('Sign in', false)
            ->assertSee('Page body')
            ->assertSee(config('app.name'), false);
    }

    public function test_it_renders_without_a_title(): void
    {
        $this->blade('<x-shared::layouts.guest>Page body</x-shared::layouts.guest>')
            ->assertSee('Page body')
            ->assertSee(config('app.name'), false);
    }

    public function test_it_contains_the_required_landmarks_and_skip_link(): void
    {
        $rendered = $this->blade('<x-shared::layouts.guest title="Sign in">Page body</x-shared::layouts.guest>');

        $rendered->assertSee('href="#main-content"', false);
        $rendered->assertSee('Skip to main content', false);
        $rendered->assertSee('<header', false);
        $rendered->assertSee('<main id="main-content"', false);
        $rendered->assertSee('</main>', false);
        $rendered->assertSee('<footer', false);
    }

    public function test_it_uses_the_application_locale_for_the_lang_attribute(): void
    {
        app()->setLocale('ar');

        $this->blade('<x-shared::layouts.guest title="Sign in">Page body</x-shared::layouts.guest>')
            ->assertSee('<html lang="ar"', false);
    }

    public function test_it_escapes_the_title(): void
    {
        $this->blade('<x-shared::layouts.guest :title="\'<script>alert(1)</script>\'">Page body</x-shared::layouts.guest>')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_it_escapes_slot_content(): void
    {
        $this->blade('<x-shared::layouts.guest title="Sign in">{{ $payload }}</x-shared::layouts.guest>', [
            'payload' => '<script>alert(1)</script>',
        ])
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_it_does_not_reference_authentication_modules_or_database_access(): void
    {
        $contents = $this->sharedSourceContents();

        foreach (['Auth::', 'auth()', 'App\\Modules', 'DB::', 'Model::', '::where('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $contents, "Shared UI must not contain [{$forbidden}].");
        }
    }

    public function test_it_does_not_render_inline_scripts_or_remote_assets(): void
    {
        $rendered = $this->blade('<x-shared::layouts.guest title="Sign in">Page body</x-shared::layouts.guest>');

        $rendered->assertDontSee('<script', false);
        $rendered->assertDontSee('http://', false);
        $rendered->assertDontSee('https://', false);
    }

    private function sharedSourceContents(): string
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(app_path('Shared'), \FilesystemIterator::SKIP_DOTS)
        );

        $contents = '';

        foreach ($files as $file) {
            if ($file->isFile()) {
                $contents .= file_get_contents($file->getPathname())."\n";
            }
        }

        return $contents;
    }
}
