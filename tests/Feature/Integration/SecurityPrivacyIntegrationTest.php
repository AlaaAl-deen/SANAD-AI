<?php

namespace Tests\Feature\Integration;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditRetentionService;
use App\Modules\Audit\Services\HmacAttemptedIdentityHasher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Automated part of the Section 10 security and privacy sweep.
 *
 * Manual evidence (routes, grants, Mailpit, queue worker, scheduler, build)
 * is recorded in the closure report; this test covers everything that can be
 * asserted deterministically.
 */
class SecurityPrivacyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_logs_has_no_email_token_or_secret_columns(): void
    {
        $columns = collect(Schema::getColumns('audit_logs'))->pluck('name')->map(
            static fn (string $name): string => strtolower($name),
        );

        foreach (['email', 'recipient', 'password', 'token', 'secret', 'raw_email', 'otp', 'verification_token'] as $forbidden) {
            $this->assertNotContains($forbidden, $columns->all(), "Unexpected column [{$forbidden}] on audit_logs.");
        }

        $this->assertContains('attempted_identity_hmac', $columns->all());
    }

    public function test_the_hmac_output_is_sixty_four_lowercase_hex_characters(): void
    {
        $hasher = app(AttemptedIdentityHasher::class);
        $key = (string) config('audit.identity_hmac_key');

        $hash = $hasher->hash('Person@Example.TEST');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertSame(hash_hmac('sha256', 'Person@Example.TEST', $key), $hash);
        $this->assertTrue($hasher->matches('Person@Example.TEST', $hash));
        $this->assertFalse($hasher->matches('person@example.test', $hash));
    }

    public function test_a_missing_or_short_hmac_key_fails_closed(): void
    {
        config(['audit.identity_hmac_key' => 'too-short']);

        $this->expectException(RuntimeException::class);

        (new HmacAttemptedIdentityHasher)->hash('person@example.test');
    }

    public function test_the_metadata_allowlist_and_denylist_protect_the_stored_row(): void
    {
        $this->recordAudit([
            'component' => 'identity',
            'reason_code' => 'expired',
            'request_method' => 'POST',
            'email' => 'person@example.test',
            'password' => 'super-secret-password',
            'token' => 'raw-token-value',
            'component_name' => 'not-allowlisted',
            'status_from' => ['nested' => 'array'],
            'request_path' => str_repeat('a', 501),
        ]);

        $row = DB::table('audit_logs')->firstOrFail();
        $stored = json_decode((string) $row->metadata, true);

        $this->assertSame(
            ['component' => 'identity', 'reason_code' => 'expired', 'request_method' => 'POST'],
            $stored,
        );

        $serialized = (string) json_encode($row);

        foreach (['person@example.test', 'super-secret-password', 'raw-token-value', 'not-allowlisted', 'status_from'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }
    }

    public function test_audit_rows_cannot_be_updated_or_deleted(): void
    {
        $this->recordAudit();

        $log = AuditLog::query()->firstOrFail();

        try {
            $log->update(['event_type' => 'identity.login_succeeded']);
            $this->fail('Audit rows must not be updatable.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $log->delete();
            $this->fail('Audit rows must not be deletable.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, DB::table('audit_logs')->count());
    }

    public function test_purge_skips_held_and_unexpired_rows_and_never_touches_other_categories(): void
    {
        $expired = $this->insertAuditRow('security', Carbon::now('UTC')->subDay());
        $held = $this->insertAuditRow('security', Carbon::now('UTC')->subDay());
        $unexpired = $this->insertAuditRow('security', Carbon::now('UTC')->addDay());
        $general = $this->insertAuditRow('general', null);

        DB::table('audit_retention_holds')->insert([
            'audit_log_id' => $held,
            'reason' => 'Litigation hold for case-2026-001',
            'placed_at' => Carbon::now('UTC'),
        ]);

        $result = app(AuditRetentionService::class)->purge();

        $this->assertSame(1, $result->logsDeleted);
        $this->assertSame(1, $result->heldSkipped);
        $this->assertSame([$held, $unexpired, $general], DB::table('audit_logs')->orderBy('id')->pluck('id')->all());
        $this->assertFalse(DB::table('audit_logs')->where('id', $expired)->exists());
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $expired = $this->insertAuditRow('security', Carbon::now('UTC')->subDay());

        $result = app(AuditRetentionService::class)->purge(dryRun: true);

        $this->assertSame(1, $result->logsDeleted);
        $this->assertTrue($result->dryRun);
        $this->assertTrue(DB::table('audit_logs')->where('id', $expired)->exists());
    }

    public function test_shared_ui_escapes_untrusted_values(): void
    {
        $this->blade(
            '<x-shared::components.alert type="error" :title="$title">{{ $payload }}</x-shared::components.alert>',
            [
                'title' => '<b>Title</b>',
                'payload' => '<script>alert(1)</script>',
            ],
        )
            ->assertDontSee('<b>Title</b>', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;b&gt;Title&lt;/b&gt;', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->blade(
            '<x-shared::layouts.guest :title="$title">{{ $payload }}</x-shared::layouts.guest>',
            [
                'title' => '<script>alert(1)</script>',
                'payload' => '<img src=x onerror=alert(1)>',
            ],
        )
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false);
    }

    public function test_shared_ui_has_no_module_or_database_dependency(): void
    {
        foreach ($this->phpFiles(app_path('Shared/UI')) as $path => $contents) {
            foreach (['App\Modules', 'Illuminate\Support\Facades\DB', 'Illuminate\Support\Facades\Auth', 'Notifiable'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $contents, "Unexpected [{$forbidden}] in {$path}");
            }
        }

        $this->addToAssertionCount(1);
    }

    public function test_no_tracked_file_contains_a_real_looking_secret(): void
    {
        $tracked = $this->trackedFiles();

        $this->assertNotContains('.env', $tracked, 'The local .env file must never be tracked.');
        $this->assertContains('.env.example', $tracked);

        $scannable = array_filter($tracked, function (string $path): bool {
            foreach (['docs/', 'tests/', 'vendor/', 'node_modules/', 'public/build/', 'storage/', '.git/'] as $excluded) {
                if (str_starts_with($path, $excluded)) {
                    return false;
                }
            }

            return is_file(base_path($path));
        });

        $patterns = [
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
            '/AKIA[0-9A-Z]{16}/',
            '/sk_live_[0-9a-zA-Z]{16,}/',
            '/MAIL_PASSWORD=(?!null\b)\S+/',
            '/AUDIT_IDENTITY_HMAC_KEY=(?!\s*$)\S+/',
        ];

        foreach ($scannable as $path) {
            $contents = (string) file_get_contents(base_path($path));

            foreach ($patterns as $pattern) {
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $contents,
                    "A probable secret was found in tracked file [{$path}].",
                );
            }
        }

        $this->addToAssertionCount(1);
    }

    public function test_failed_job_pruning_is_manual_and_documented(): void
    {
        $plan = (string) file_get_contents(base_path('docs/SP-01_IMPLEMENTATION_PLAN.md'));

        $this->assertStringContainsString('queue:prune-failed --hours=168', $plan);

        $scheduled = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => (string) $event->command)
            ->filter(fn (string $command): bool => str_contains($command, 'queue:prune-failed'));

        $this->assertCount(0, $scheduled, 'Automatic failed-job pruning requires U-37 approval.');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordAudit(array $metadata = []): void
    {
        app(AuditRecorder::class)->record(
            new AuditEvent(
                eventType: 'identity.verification_requested',
                category: AuditCategory::Security,
                actorType: AuditEvent::ACTOR_GUEST,
                actorId: null,
                subjectType: null,
                subjectId: null,
                occurredAt: new \DateTimeImmutable('2026-11-15 10:00:00'),
                metadata: $metadata,
            ),
        );
    }

    private function insertAuditRow(string $category, ?Carbon $retainUntil): int
    {
        return (int) DB::table('audit_logs')->insertGetId([
            'event_type' => 'identity.verification_requested',
            'category' => $category,
            'actor_type' => 'guest',
            'actor_id' => null,
            'subject_type' => null,
            'subject_id' => null,
            'attempted_identity_hmac' => null,
            'correlation_id' => (string) Str::uuid7(),
            'ip_address' => null,
            'user_agent' => null,
            'metadata' => null,
            'occurred_at' => Carbon::now('UTC')->subDays(2),
            'retain_until' => $retainUntil,
            'created_at' => Carbon::now('UTC'),
        ]);
    }

    /**
     * @return list<string>
     */
    private function trackedFiles(): array
    {
        $process = new Process(['git', 'ls-files'], base_path());
        $process->mustRun();

        return array_values(array_filter(array_map(
            static fn (string $line): string => trim($line),
            preg_split('/\R/', (string) $process->getOutput()) ?: [],
        )));
    }

    /**
     * @return array<string, string>
     */
    private function phpFiles(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }
}
