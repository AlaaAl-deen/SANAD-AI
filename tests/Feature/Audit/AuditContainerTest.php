<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Audit\Services\DatabaseAuditReader;
use App\Modules\Audit\Services\DatabaseAuditRecorder;
use App\Modules\Audit\Services\FailOpenAuditRecorder;
use App\Modules\Audit\Services\HmacAttemptedIdentityHasher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use Tests\TestCase;

class AuditContainerTest extends TestCase
{
    public function test_the_recorder_contract_resolves_to_the_fail_open_decorator(): void
    {
        $recorder = app(AuditRecorder::class);

        $this->assertInstanceOf(FailOpenAuditRecorder::class, $recorder);

        $inner = (new ReflectionClass($recorder))->getProperty('inner')->getValue($recorder);

        $this->assertInstanceOf(DatabaseAuditRecorder::class, $inner);
    }

    public function test_the_other_public_contracts_resolve(): void
    {
        $this->assertInstanceOf(HmacAttemptedIdentityHasher::class, app(AttemptedIdentityHasher::class));
        $this->assertInstanceOf(DatabaseAuditReader::class, app(AuditReader::class));
    }

    public function test_the_provider_is_loaded(): void
    {
        $this->assertArrayHasKey(
            AuditServiceProvider::class,
            $this->app->getLoadedProviders(),
        );
    }

    public function test_the_audit_commands_are_registered(): void
    {
        $commands = Artisan::all();

        $this->assertArrayHasKey('audit:hold', $commands);
        $this->assertArrayHasKey('audit:release', $commands);
        $this->assertArrayHasKey('audit:purge', $commands);
    }

    public function test_only_the_administrative_audit_history_route_is_registered(): void
    {
        $auditRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_contains($route->uri(), 'audit'));

        $this->assertCount(1, $auditRoutes);
        $this->assertSame('admin/audit-history', $auditRoutes->first()->uri());
    }
}
