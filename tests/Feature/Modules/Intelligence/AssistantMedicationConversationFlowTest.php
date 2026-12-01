<?php

namespace Tests\Feature\Modules\Intelligence;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Models\MedicationSchedule;
use App\Modules\MedicationManagement\Models\PatientMedication;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class AssistantMedicationConversationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AuditRecorder::class, Mockery::mock(AuditRecorder::class));
        config(['services.intelligence.base_url' => 'http://python.test:8001', 'services.intelligence.api_key' => 'synthetic-service-key']);
        Http::preventStrayRequests();
    }

    public function test_medication_schedule_uses_active_reader_name_match_and_sends_no_internal_ids(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        $this->medication($actor, $patient->id, 'Losartan 50 mg');
        $this->medication($actor, $patient->id, 'Metformin 500 mg');
        $sent = [];
        $this->fakeAssistant('medication_schedule', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'ما جدول Losartan 50 mg؟']);

        $response->assertOk()
            ->assertJsonPath('facts.0.fact_type', 'medication_schedule')
            ->assertJsonPath('facts.0.value.medication_name', 'Losartan 50 mg')
            ->assertJsonPath('facts.0.value.scheduled_times.0', '08:00')
            ->assertJsonPath('facts.0.value.timezone', 'Asia/Aden')
            ->assertJsonPath('result_metadata.total_count', 1)
            ->assertJsonPath('result_metadata.returned_count', 1)
            ->assertJsonPath('result_metadata.truncated', false);
        $this->assertCount(2, $sent);
        $this->assertNoInternalIdentifiers($sent, $patient->id);
        $this->assertSame('medication_schedule', $sent[1]['data']['scope']);
    }

    public function test_occurrence_history_uses_adherence_permission_and_adds_truncation_metadata_and_disclosure(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, false, [PermissionGroup::MedicationAdherenceManage]);
        [$medication, $schedule] = $this->medication($actor, $patient->id, 'Synthetic medicine');
        $base = CarbonImmutable::now('UTC')->subDays(2)->startOfSecond();
        for ($second = 0; $second < 11; $second++) {
            $this->occurrence($patient->id, $medication, $schedule, $base->addSeconds($second), $second === 0 ? 'TAKEN' : 'SCHEDULED');
        }
        $before = DoseOccurrence::query()->count();
        $sent = [];
        $this->fakeAssistant('dose_occurrence_history', $sent, 'سجل الجرعات المتاح.');

        $response = $this->postJson($this->url($patient->id), ['message' => 'اعرض سجل جرعات Synthetic medicine']);

        $response->assertOk()
            ->assertJsonPath('facts.0.fact_type', 'dose_occurrence')
            ->assertJsonPath('result_metadata.total_count', 11)
            ->assertJsonPath('result_metadata.returned_count', 10)
            ->assertJsonPath('result_metadata.truncated', true);
        $this->assertStringContainsString('شمل هذا الرد 10 سجلاً فقط من أصل 11 سجل مطابق', $response->json('explanation'));
        $this->assertCount(10, $sent[1]['data']['facts']);
        $this->assertSame($before, DoseOccurrence::query()->count());
        $this->assertNoInternalIdentifiers($sent, $patient->id);
        $this->assertSame('dose_adherence', $sent[1]['data']['scope']);
    }

    public function test_upcoming_occurrences_uses_fixed_aden_window_and_does_not_generate_or_dispatch(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        [$medication, $schedule] = $this->medication($actor, $patient->id, 'Synthetic medicine');
        $future = CarbonImmutable::now('Asia/Aden')->addDay()->startOfSecond()->setTimezone('UTC');
        $occurrence = $this->occurrence($patient->id, $medication, $schedule, $future, 'SCHEDULED');
        $occurrenceCount = DoseOccurrence::query()->count();
        $dispatcher = Mockery::mock(InAppNotificationDispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        $this->app->instance(InAppNotificationDispatcher::class, $dispatcher);
        $sent = [];
        $this->fakeAssistant('upcoming_occurrences', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'ما الجرعات القادمة لدواء Synthetic medicine؟']);

        $response->assertOk()
            ->assertJsonPath('facts.0.fact_type', 'dose_occurrence')
            ->assertJsonPath('facts.0.value.status', 'SCHEDULED')
            ->assertJsonPath('result_metadata.total_count', 1)
            ->assertJsonPath('result_metadata.returned_count', 1)
            ->assertJsonPath('result_metadata.truncated', false);
        $this->assertSame($occurrenceCount, DoseOccurrence::query()->count());
        $this->assertSame('SCHEDULED', $occurrence->fresh()->status, 'Upcoming reads must not process dose status.');
        $this->assertSame('dose_adherence', $sent[1]['data']['scope']);
    }

    public function test_reminder_status_filters_scheduled_for_and_keeps_dose_status_separate(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, false, [PermissionGroup::MedicationAdherenceManage]);
        [$medication, $schedule] = $this->medication($actor, $patient->id, 'Synthetic medicine');
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $includedDose = $this->occurrence($patient->id, $medication, $schedule, $now->subHour(), 'DUE');
        $excludedDose = $this->occurrence($patient->id, $medication, $schedule, $now->subHours(2), 'SCHEDULED');
        DoseReminder::query()->forceCreate([
            'dose_occurrence_id' => $includedDose->id,
            'reminder_type' => 'DOSE_DUE',
            'scheduled_for' => $now->subDays(2),
            'status' => 'SENT',
            'sent_at' => $now->subDays(20),
        ]);
        DoseReminder::query()->forceCreate([
            'dose_occurrence_id' => $excludedDose->id,
            'reminder_type' => 'DOSE_DUE',
            'scheduled_for' => $now->subDays(20),
            'status' => 'SENT',
            'sent_at' => $now->subHour(),
        ]);
        $sent = [];
        $this->fakeAssistant('medication_reminder_status', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'ما حالة تذكير جرعات Synthetic medicine؟']);

        $response->assertOk()
            ->assertJsonPath('facts.0.fact_type', 'medication_reminder')
            ->assertJsonPath('facts.0.value.reminder_status', 'SENT')
            ->assertJsonPath('facts.0.value.related_occurrence_status', 'DUE')
            ->assertJsonPath('result_metadata.total_count', 1)
            ->assertJsonPath('result_metadata.returned_count', 1)
            ->assertJsonPath('result_metadata.truncated', false);
        $this->assertSame('medication_reminders', $sent[1]['data']['scope']);
    }

    public function test_empty_occurrence_results_send_a_finding_and_metadata_without_truncation(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        $sent = [];
        $this->fakeAssistant('dose_occurrence_history', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'هل توجد جرعات مسجلة؟']);

        $response->assertOk()
            ->assertJsonPath('facts.0.fact_type', 'finding')
            ->assertJsonPath('facts.0.value.code', 'no_occurrences_in_period')
            ->assertJsonPath('result_metadata.total_count', 0)
            ->assertJsonPath('result_metadata.returned_count', 1)
            ->assertJsonPath('result_metadata.truncated', false);
        $this->assertCount(1, $sent[1]['data']['facts']);
    }

    public function test_multiple_schedule_name_matches_return_clarification_without_explaining(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        $this->medication($actor, $patient->id, 'Losartan 50 mg');
        $this->medication($actor, $patient->id, 'Losartan 100 mg');
        $sent = [];
        $this->fakeAssistant('medication_schedule', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'ما جدول Losartan؟']);

        $response->assertOk()->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonPath('message', 'وجدت أكثر من دواء يطابق السؤال. اذكر اسم الدواء المطلوب بوضوح.');
        $this->assertCount(1, $sent);
    }

    public function test_schedule_name_no_match_returns_not_found_without_explaining(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        $this->medication($actor, $patient->id, 'Losartan 50 mg');
        $sent = [];
        $this->fakeAssistant('medication_schedule', $sent);

        $response = $this->postJson($this->url($patient->id), ['message' => 'ما جدول دواء غير موجود؟']);

        $response->assertOk()->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonPath('message', 'لم أجد جدولاً نشطاً وفعالاً يطابق اسم الدواء المذكور.');
        $this->assertCount(1, $sent);
    }

    public function test_caregiver_health_permission_does_not_authorize_medication_schedule_read(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, false, [PermissionGroup::HealthDataView]);
        $this->medication($actor, $patient->id, 'Synthetic medicine');
        $sent = [];
        $this->fakeAssistant('medication_schedule', $sent);
        $medicationQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$medicationQueries): void {
            if (str_contains($query->sql, 'patient_medications') || str_contains($query->sql, 'medication_schedules')) {
                $medicationQueries[] = $query->sql;
            }
        });

        $this->postJson($this->url($patient->id), ['message' => 'ما جدول Synthetic medicine؟'])->assertForbidden();

        $this->assertCount(1, $sent, 'Only planning is allowed before exact authorization.');
        $this->assertSame([], $medicationQueries);
    }

    public function test_caregiver_with_medication_permission_cannot_read_adherence_data(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, false, [PermissionGroup::MedicationsManage]);
        [$medication, $schedule] = $this->medication($actor, $patient->id, 'Synthetic medicine');
        $this->occurrence($patient->id, $medication, $schedule, CarbonImmutable::now('UTC')->subDay(), 'DUE');
        $sent = [];
        $this->fakeAssistant('dose_occurrence_history', $sent);
        $adherenceQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$adherenceQueries): void {
            if (str_contains($query->sql, 'dose_occurrences') || str_contains($query->sql, 'dose_reminders')) {
                $adherenceQueries[] = $query->sql;
            }
        });

        $this->postJson($this->url($patient->id), ['message' => 'اعرض سجل جرعات Synthetic medicine'])->assertForbidden();

        $this->assertCount(1, $sent);
        $this->assertSame([], $adherenceQueries);
    }

    public function test_authorization_revoked_after_schedule_retrieval_prevents_explanation_request(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, false, [], [PermissionGroup::MedicationsManage->value => [true, true, true, false]]);
        $this->medication($actor, $patient->id, 'Synthetic medicine');
        $sent = [];
        $this->fakeAssistant('medication_schedule', $sent);

        $this->postJson($this->url($patient->id), ['message' => 'ما جدول Synthetic medicine؟'])->assertForbidden();

        $this->assertCount(1, $sent, 'Facts must not be sent to Python after authorization is revoked.');
    }

    public function test_blocked_medication_list_plan_returns_safely_without_domain_reads_or_explanation(): void
    {
        [$actor, $patient] = $this->patient();
        $this->access($actor, $patient->id, true);
        $sent = [];
        $this->fakeAssistant('medication_list', $sent);
        $medicationQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$medicationQueries): void {
            if (str_contains($query->sql, 'patient_medications') || str_contains($query->sql, 'medication_schedules')
                || str_contains($query->sql, 'dose_occurrences') || str_contains($query->sql, 'dose_reminders')) {
                $medicationQueries[] = $query->sql;
            }
        });

        $response = $this->postJson($this->url($patient->id), ['message' => 'اعرض قائمة الأدوية']);

        $response->assertOk()->assertJsonPath('error_category', 'unsupported_input')
            ->assertJsonMissingPath('result_metadata');
        $this->assertCount(1, $sent);
        $this->assertSame([], $medicationQueries);
    }

    /** @return array{User, PatientProfile} */
    private function patient(): array
    {
        $actor = User::factory()->create();
        $personal = PersonalProfile::query()->create([
            'user_id' => $actor->id,
            'full_name' => 'Synthetic patient',
            'date_of_birth' => '1980-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
        ]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $personal->id,
            'patient_number' => 'SYN'.str_pad((string) $actor->id, 8, '0', STR_PAD_LEFT),
            'created_by_user_id' => $actor->id,
        ]);
        $actor->setRelation('personalProfile', $personal);
        $this->actingAs($actor);
        return [$actor, $patient];
    }

    private function access(
        User $actor,
        int $patientId,
        bool $selfAccess,
        array $permissions = [],
        array $permissionSequences = [],
    ): void {
        $access = Mockery::mock(PatientDataAccessContract::class);
        $access->shouldReceive('allowsPatientSelfAccess')->with($actor, $patientId)->andReturn($selfAccess);
        $calls = [];
        $access->shouldReceive('allowsCaregiverPermission')
            ->with($actor, $patientId, Mockery::type(PermissionGroup::class))
            ->andReturnUsing(function (User $principal, int $requestedPatientId, PermissionGroup $permission) use (&$calls, $permissions, $permissionSequences, $patientId): bool {
                if ($requestedPatientId !== $patientId) return false;
                $key = $permission->value;
                $index = $calls[$key] ?? 0;
                $calls[$key] = $index + 1;
                if (isset($permissionSequences[$key])) {
                    return $permissionSequences[$key][$index] ?? false;
                }
                return in_array($permission, $permissions, true);
            });
        $this->app->instance(PatientDataAccessContract::class, $access);
    }

    private function medication(User $actor, int $patientId, string $name): array
    {
        $today = CarbonImmutable::now('Asia/Aden')->toDateString();
        $medication = PatientMedication::query()->forceCreate([
            'patient_id' => $patientId,
            'medication_name' => $name,
            'strength' => '50 mg',
            'dosage_value' => '1.0000',
            'dosage_unit' => 'tablet',
            'route' => 'oral',
            'start_date' => $today,
            'end_date' => null,
            'prescription_source' => 'physician',
            'prescription_source_details' => null,
            'instructions' => 'synthetic private instructions',
            'status' => 'ACTIVE',
            'created_by' => $actor->id,
        ]);
        $schedule = MedicationSchedule::query()->forceCreate([
            'patient_medication_id' => $medication->id,
            'frequency_type' => 'daily',
            'frequency_interval' => null,
            'scheduled_times' => ['08:00'],
            'scheduled_days' => [],
            'timezone' => 'Asia/Aden',
            'effective_start_date' => $today,
            'effective_end_date' => null,
        ]);
        return [$medication, $schedule];
    }

    private function occurrence(int $patientId, PatientMedication $medication, MedicationSchedule $schedule, CarbonImmutable $scheduledAt, string $status): DoseOccurrence
    {
        return DoseOccurrence::query()->forceCreate([
            'patient_profile_id' => $patientId,
            'medication_id' => $medication->id,
            'medication_schedule_id' => $schedule->id,
            'scheduled_at' => $scheduledAt->setTimezone('UTC')->format('Y-m-d H:i:s'),
            'timezone' => 'Asia/Aden',
            'grace_period_minutes' => 120,
            'medication_name_snapshot' => $medication->medication_name,
            'medication_strength_snapshot' => $medication->strength,
            'dosage_value_snapshot' => $medication->dosage_value,
            'dosage_unit_snapshot' => $medication->dosage_unit,
            'route_snapshot' => $medication->route,
            'status' => $status,
        ]);
    }

    private function fakeAssistant(string $queryType, array &$sent, ?string $explanation = null): void
    {
        Http::fake(function (Request $request) use ($queryType, &$sent, $explanation) {
            $data = $request->data();
            $sent[] = ['url' => $request->url(), 'data' => $data];
            if (str_ends_with($request->url(), '/api/v2/assistant/plan')) {
                return Http::response([
                    'status' => 'planned',
                    'plan_type' => 'legacy',
                    'query_type' => $queryType,
                    'metric' => null,
                    'start_date' => null,
                    'end_date' => null,
                    'periods' => [],
                    'operations' => [],
                ], 200);
            }
            return Http::response([
                'request_id' => $data['request_id'],
                'status' => 'completed',
                'language' => 'ar',
                'facts' => $data['facts'],
                'explanation' => $explanation ?? 'هذه هي المعلومات المتاحة في السجلات.',
                'referenced_fact_ids' => array_column($data['facts'], 'fact_id'),
                'error_category' => null,
            ], 200);
        });
    }

    private function assertNoInternalIdentifiers(array $sent, int $patientId): void
    {
        foreach ($sent as $call) {
            $data = $call['data'];
            $this->assertArrayNotHasKey('patient_id', $data);
            $this->assertArrayNotHasKey('patient_profile_id', $data);
            $this->assertArrayNotHasKey('account_id', $data);
            foreach ($data['facts'] ?? [] as $fact) {
                foreach (['patient_id', 'patient_profile_id', 'account_id', 'recipient_id', 'medication_id', 'medication_schedule_id', 'dose_occurrence_id'] as $key) {
                    $this->assertArrayNotHasKey($key, $fact['value']);
                }
            }
            $this->assertArrayNotHasKey('patient_id', $data['context'] ?? []);
            $this->assertGreaterThan(0, $patientId);
        }
    }

    private function url(int $patientId): string
    {
        return '/api/v1/patient-profiles/'.$patientId.'/assistant';
    }
}
