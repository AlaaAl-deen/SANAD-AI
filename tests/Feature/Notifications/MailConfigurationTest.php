<?php

namespace Tests\Feature\Notifications;

use Tests\TestCase;

class MailConfigurationTest extends TestCase
{
    public function test_the_local_example_uses_mailpit_smtp_instead_of_the_log_mailer(): void
    {
        $example = $this->envExample();

        $this->assertStringContainsString('MAIL_MAILER=smtp', $example);
        $this->assertStringNotContainsString('MAIL_MAILER=log', $example);
    }

    public function test_the_local_example_points_at_the_mailpit_listeners(): void
    {
        $example = $this->envExample();

        $this->assertStringContainsString('MAIL_HOST=127.0.0.1', $example);
        $this->assertStringContainsString('MAIL_PORT=1025', $example);
    }

    public function test_the_local_example_uses_the_approved_from_address(): void
    {
        $example = $this->envExample();

        $this->assertStringContainsString('MAIL_FROM_ADDRESS="no-reply@sanad.local"', $example);
    }

    public function test_the_local_example_ships_no_mail_credentials(): void
    {
        $example = $this->envExample();

        $this->assertStringContainsString('MAIL_USERNAME=null', $example);
        $this->assertStringContainsString('MAIL_PASSWORD=null', $example);

        $this->assertDoesNotMatchRegularExpression('/^MAIL_(?:USERNAME|PASSWORD)=[^n\r\n]/m', $example);
        $this->assertDoesNotMatchRegularExpression('/^MAILGUN_/m', $example);
        $this->assertDoesNotMatchRegularExpression('/^(?:AWS_ACCESS_KEY_ID|POSTMARK_TOKEN|RESEND_API_KEY)=[^\s]/m', $example);
    }

    public function test_the_mail_configuration_is_environment_driven(): void
    {
        $source = $this->file('config/mail.php');

        foreach ([
            "env('MAIL_MAILER'",
            "env('MAIL_SCHEME')",
            "env('MAIL_URL')",
            "env('MAIL_HOST'",
            "env('MAIL_PORT'",
            "env('MAIL_USERNAME')",
            "env('MAIL_PASSWORD')",
            "env('MAIL_FROM_ADDRESS'",
            "env('MAIL_FROM_NAME'",
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }
    }

    public function test_no_mail_host_or_credential_is_hardcoded(): void
    {
        $source = $this->file('config/mail.php');

        $this->assertDoesNotMatchRegularExpression('/[\'"]password[\'"]\s*=>\s*[\'"][^\'"]+[\'"]/', $source);
        $this->assertDoesNotMatchRegularExpression('/[\'"]host[\'"]\s*=>\s*[\'"](?!127\.0\.0\.1[\'"]|localhost[\'"])[^\'"]+[\'"]/', $source);
    }

    public function test_the_from_address_is_a_valid_configurable_address(): void
    {
        $address = (string) config('mail.from.address');

        $this->assertNotSame('', $address);
        $this->assertNotFalse(filter_var($address, FILTER_VALIDATE_EMAIL));
        $this->assertSame($address, config('mail.from.address'));

        config(['mail.from.address' => 'auth@sanad.test']);

        $this->assertSame('auth@sanad.test', config('mail.from.address'));
    }

    public function test_the_documented_local_procedure_is_native_windows_first(): void
    {
        $section = $this->mailpitSection();

        $this->assertStringContainsString('Native Windows (primary)', $section);
        $this->assertStringContainsString('mailpit.exe --smtp 127.0.0.1:1025', $section);
        $this->assertStringContainsString('http://127.0.0.1:8025', $section);
        $this->assertStringContainsString('Docker (optional)', $section);
    }

    public function test_the_documented_procedure_keeps_mailpit_data_outside_the_repository(): void
    {
        $section = $this->mailpitSection();

        $this->assertStringContainsString('outside the repository', $section);
        $this->assertStringContainsString('loopback', $section);
    }

    public function test_the_documented_procedure_is_available_without_docker(): void
    {
        $section = $this->mailpitSection();
        $native = substr($section, 0, (int) strpos($section, '### 14.5.2'));

        $this->assertStringNotContainsString('docker run', strtolower($native));
        $this->assertStringNotContainsString('docker compose', strtolower($native));
    }

    public function test_the_development_queue_worker_matches_the_retry_policy(): void
    {
        $composer = json_decode($this->file('composer.json'), true);

        $dev = implode(' ', (array) ($composer['scripts']['dev'] ?? []));

        $this->assertStringContainsString('queue:listen --tries=4', $dev);
        $this->assertStringNotContainsString('queue:listen --tries=1', $dev);
    }

    private function envExample(): string
    {
        return $this->file('.env.example');
    }

    private function mailpitSection(): string
    {
        $plan = $this->file('docs/SP-01_IMPLEMENTATION_PLAN.md');

        $start = strpos($plan, '## 14.5 Mailpit for Local Development');
        $end = strpos($plan, '## 14.6');

        $this->assertNotFalse($start, 'Section 14.5 is missing from the plan.');
        $this->assertNotFalse($end, 'Section 14.6 is missing from the plan.');

        return substr($plan, (int) $start, (int) $end - (int) $start);
    }

    private function file(string $relativePath): string
    {
        $path = base_path($relativePath);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
