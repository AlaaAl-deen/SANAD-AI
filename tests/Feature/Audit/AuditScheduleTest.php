<?php

namespace Tests\Feature\Audit;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Tests\TestCase;

class AuditScheduleTest extends TestCase
{
    public function test_audit_purge_is_scheduled_daily_at_two_thirty_utc(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $event = $this->purgeEvent();

        $this->assertSame('30 2 * * *', $event->expression);
    }

    public function test_audit_purge_has_overlap_protection(): void
    {
        $event = $this->purgeEvent();

        $this->assertTrue($event->withoutOverlapping);
        $this->assertNotNull($event->expiresAt);
    }

    public function test_audit_purge_is_the_only_audit_schedule_entry(): void
    {
        $auditEvents = $this->scheduleEvents()->filter(
            fn (Event $event): bool => str_contains((string) $event->command, 'audit:')
        );

        $this->assertCount(1, $auditEvents);
        $this->assertStringContainsString('audit:purge', (string) $auditEvents->first()->command);
    }

    public function test_the_schedule_time_is_derived_from_audit_configuration(): void
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) config('audit.purge.schedule_time')));

        $this->assertSame(
            "{$minute} {$hour} * * *",
            $this->purgeEvent()->expression,
        );
    }

    /**
     * @return Collection<int, Event>
     */
    private function scheduleEvents()
    {
        $schedule = $this->app->make(Schedule::class);

        return collect($schedule->events());
    }

    private function purgeEvent(): Event
    {
        $event = $this->scheduleEvents()->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'audit:purge')
        );

        $this->assertInstanceOf(Event::class, $event, 'The audit:purge schedule entry is missing.');

        return $event;
    }
}
