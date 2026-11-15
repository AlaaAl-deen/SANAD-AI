<?php

namespace Tests\Feature\SharedUi;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class FormInputComponentTest extends TestCase
{
    public function test_it_renders_a_basic_text_input_with_a_derived_id(): void
    {
        $this->blade('<x-shared::components.form-input name="email" label="Email address" />')
            ->assertSee('id="field-email"', false)
            ->assertSee('name="email"', false)
            ->assertSee('type="text"', false)
            ->assertSee('<label for="field-email"', false)
            ->assertSee('Email address')
            ->assertSee('value=""', false);
    }

    public function test_it_accepts_an_explicit_id(): void
    {
        $this->blade('<x-shared::components.form-input name="email" id="login-email" label="Email" />')
            ->assertSee('id="login-email"', false)
            ->assertSee('<label for="login-email"', false);
    }

    public function test_it_supports_the_allowlisted_input_types(): void
    {
        foreach (['email', 'password', 'search', 'tel', 'url', 'number', 'date', 'time'] as $type) {
            $this->blade("<x-shared::components.form-input name=\"field\" type=\"{$type}\" />")
                ->assertSee("type=\"{$type}\"", false);
        }
    }

    public function test_it_falls_back_to_text_for_unknown_or_forbidden_types(): void
    {
        $this->blade('<x-shared::components.form-input name="token" type="hidden" />')
            ->assertSee('type="text"', false)
            ->assertDontSee('type="hidden"', false);

        $this->blade('<x-shared::components.form-input name="token" type="not-a-real-type" />')
            ->assertSee('type="text"', false)
            ->assertDontSee('not-a-real-type', false);
    }

    public function test_it_repopulates_a_value_from_old_input(): void
    {
        $this->renderThroughSession('<x-shared::components.form-input name="email" />');

        $this->withSession(['_old_input' => ['email' => 'old@example.test']])
            ->get('/_test/form-input')
            ->assertOk()
            ->assertSee('value="old@example.test"', false);
    }

    public function test_it_falls_back_to_the_supplied_value(): void
    {
        $this->blade('<x-shared::components.form-input name="email" :value="\'default@example.test\'" />')
            ->assertSee('value="default@example.test"', false);
    }

    public function test_it_never_repopulates_a_password_value(): void
    {
        $this->renderThroughSession('<x-shared::components.form-input name="password" type="password" :value="\'super-secret\'" />');

        $this->withSession(['_old_input' => ['password' => 'super-secret']])
            ->get('/_test/form-input')
            ->assertOk()
            ->assertDontSee('super-secret', false);
    }

    public function test_it_renders_hint_and_error_with_described_by(): void
    {
        $this->blade('<x-shared::components.form-input name="email" hint="We never share this." error="Email is required." />')
            ->assertSee('id="field-email-hint"', false)
            ->assertSee('We never share this.')
            ->assertSee('id="field-email-error"', false)
            ->assertSee('Email is required.')
            ->assertSee('aria-describedby="field-email-hint field-email-error"', false)
            ->assertSee('aria-invalid="true"', false);
    }

    public function test_it_falls_back_to_the_shared_error_bag(): void
    {
        $bag = new ViewErrorBag;
        $bag->put('default', new MessageBag(['email' => 'The email field is required.']));

        View::share('errors', $bag);

        $this->blade('<x-shared::components.form-input name="email" />')
            ->assertSee('The email field is required.')
            ->assertSee('aria-invalid="true"', false);
    }

    public function test_it_omits_aria_invalid_without_an_error(): void
    {
        $this->blade('<x-shared::components.form-input name="email" hint="Optional" />')
            ->assertDontSee('aria-invalid', false)
            ->assertSee('aria-describedby="field-email-hint"', false);
    }

    public function test_it_renders_required_disabled_and_readonly_state(): void
    {
        $this->blade('<x-shared::components.form-input name="email" label="Email" required disabled readonly autocomplete="email" />')
            ->assertSee(' required', false)
            ->assertSee(' disabled', false)
            ->assertSee(' readonly', false)
            ->assertSee('autocomplete="email"', false)
            ->assertSee('aria-hidden="true"', false);
    }

    public function test_it_escapes_labels_hints_errors_and_values(): void
    {
        $this->blade(
            '<x-shared::components.form-input name="email" :label="\'<b>Label</b>\'" :hint="\'<i>Hint</i>\'" :error="\'<u>Error</u>\'" :value="\'<script>bad</script>\'" />'
        )
            ->assertDontSee('<b>Label</b>', false)
            ->assertDontSee('<i>Hint</i>', false)
            ->assertDontSee('<u>Error</u>', false)
            ->assertDontSee('<script>bad</script>', false)
            ->assertSee('&lt;b&gt;Label&lt;/b&gt;', false)
            ->assertSee('&lt;i&gt;Hint&lt;/i&gt;', false)
            ->assertSee('&lt;u&gt;Error&lt;/u&gt;', false)
            ->assertSee('&lt;script&gt;bad&lt;/script&gt;', false);
    }

    /**
     * Render a component through a real web request so that the session,
     * and therefore old input, is available to the component.
     */
    private function renderThroughSession(string $template): void
    {
        Route::middleware('web')->get('/_test/form-input', fn () => Blade::render($template));
    }
}
