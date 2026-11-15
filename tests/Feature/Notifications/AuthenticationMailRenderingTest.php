<?php

namespace Tests\Feature\Notifications;

use App\Modules\Notifications\Mail\VerificationEmail;
use DateTimeImmutable;
use DateTimeZone;
use Tests\TestCase;

class AuthenticationMailRenderingTest extends TestCase
{
    public function test_the_verification_html_renders_the_action_link_and_expiry(): void
    {
        $html = $this->render('notifications::mail.verification');

        $this->assertStringContainsString('Verify your email address', $html);
        $this->assertStringContainsString('href="https://app.example.test/verify-email?token=abc123"', $html);
        $this->assertStringContainsString('https://app.example.test/verify-email?token=abc123', $html);
        $this->assertStringContainsString('Verify email address', $html);
        $this->assertStringContainsString('This link expires on 2026-11-15 12:00 UTC.', $html);
    }

    public function test_the_password_reset_html_renders_the_action_link_and_expiry(): void
    {
        $html = $this->render('notifications::mail.password-reset', 'https://app.example.test/reset-password?token=abc123');

        $this->assertStringContainsString('Reset your password', $html);
        $this->assertStringContainsString('href="https://app.example.test/reset-password?token=abc123"', $html);
        $this->assertStringContainsString('This link expires on 2026-11-15 12:00 UTC.', $html);
    }

    public function test_the_text_versions_render_the_url_and_expiry(): void
    {
        $text = $this->render('notifications::mail.text.verification');

        $this->assertStringContainsString('https://app.example.test/verify-email?token=abc123', $text);
        $this->assertStringContainsString('This link expires on 2026-11-15 12:00 UTC.', $text);

        $text = $this->render('notifications::mail.text.password-reset', 'https://app.example.test/reset-password?token=abc123');

        $this->assertStringContainsString('https://app.example.test/reset-password?token=abc123', $text);
        $this->assertStringContainsString('This link expires on 2026-11-15 12:00 UTC.', $text);
    }

    public function test_the_html_escapes_the_action_url(): void
    {
        $html = $this->render(
            'notifications::mail.verification',
            'https://app.example.test/verify?x="><script>alert(1)</script>',
        );

        $this->assertStringNotContainsString('"><script>alert(1)</script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_templates_contain_no_external_assets_or_tracking(): void
    {
        foreach (['notifications::mail.verification', 'notifications::mail.password-reset'] as $view) {
            $html = $this->render($view);

            foreach (['<img', '<link', '@import', 'src=', '<iframe', '<tracking', '<script'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "Unexpected [{$forbidden}] in [{$view}].");
            }
        }
    }

    public function test_the_templates_contain_no_account_existence_or_clinical_copy(): void
    {
        foreach (['notifications::mail.verification', 'notifications::mail.password-reset'] as $view) {
            $html = $this->render($view);
            $text = $this->render(str_replace('mail.', 'mail.text.', $view));

            foreach ([$html, $text] as $contents) {
                $this->assertStringNotContainsString('your account exists', $contents);
                $this->assertStringNotContainsString('patient', $contents);
                $this->assertStringNotContainsString('diagnosis', $contents);
            }
        }
    }

    public function test_a_full_mailable_renders_through_the_view_namespace(): void
    {
        $mail = new VerificationEmail(
            'https://app.example.test/verify-email?token=abc123',
            new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC')),
        );

        $html = $mail->render();

        $this->assertStringContainsString('Verify your email address', $html);
        $this->assertStringContainsString('https://app.example.test/verify-email?token=abc123', $html);
    }

    private function render(string $view, string $url = 'https://app.example.test/verify-email?token=abc123'): string
    {
        return view($view, [
            'actionUrl' => $url,
            'expiresAt' => '2026-11-15 12:00 UTC',
            'expiryStatement' => 'This link expires on 2026-11-15 12:00 UTC.',
        ])->render();
    }
}
