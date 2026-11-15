<?php

namespace Tests\Feature\SharedUi;

use Tests\TestCase;

class AlertComponentTest extends TestCase
{
    public function test_it_defaults_to_info_and_a_polite_live_region(): void
    {
        $this->blade('<x-shared::components.alert>Message body</x-shared::components.alert>')
            ->assertSee('role="status"', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('Message body')
            ->assertSee('bg-sky-50', false);
    }

    public function test_it_renders_info_and_success_as_polite_status_regions(): void
    {
        foreach (['info', 'success'] as $type) {
            $this->blade("<x-shared::components.alert type=\"{$type}\">Body</x-shared::components.alert>")
                ->assertSee('role="status"', false)
                ->assertSee('aria-live="polite"', false);
        }
    }

    public function test_it_renders_error_and_warning_as_alerts(): void
    {
        foreach (['error', 'warning'] as $type) {
            $this->blade("<x-shared::components.alert type=\"{$type}\">Body</x-shared::components.alert>")
                ->assertSee('role="alert"', false)
                ->assertDontSee('aria-live', false);
        }
    }

    public function test_it_falls_back_to_info_for_unknown_types(): void
    {
        $this->blade('<x-shared::components.alert type="critical">Body</x-shared::components.alert>')
            ->assertSee('role="status"', false)
            ->assertSee('bg-sky-50', false)
            ->assertDontSee('critical', false);
    }

    public function test_it_renders_an_optional_title(): void
    {
        $this->blade('<x-shared::components.alert type="error" title="Check the form">Message</x-shared::components.alert>')
            ->assertSee('Check the form')
            ->assertSee('font-semibold', false);
    }

    public function test_it_escapes_titles_and_slot_content(): void
    {
        $this->blade('<x-shared::components.alert type="error" :title="\'<b>Title</b>\'">{{ $payload }}</x-shared::components.alert>', [
            'payload' => '<script>alert(1)</script>',
        ])
            ->assertDontSee('<b>Title</b>', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;b&gt;Title&lt;/b&gt;', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_it_contains_no_dismiss_button(): void
    {
        $this->blade('<x-shared::components.alert type="error">Message</x-shared::components.alert>')
            ->assertDontSee('<button', false);
    }
}
