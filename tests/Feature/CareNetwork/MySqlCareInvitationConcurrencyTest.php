<?php

namespace Tests\Feature\CareNetwork;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\PendingConnectionConflictReason;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Models\CareConnectionPair;
use App\Modules\CareNetwork\Models\CareInvitation;
use App\Modules\CareNetwork\Models\CareInvitationPermission;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlCareInvitationConcurrencyTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    /** @var list<array{patient_profile_id: int, caregiver_user_id: int}> */
    private array $caregiverRequestFixtures = [];

    /** @var list<int> */
    private array $relationshipTerminationFixtures = [];

    protected function tearDown(): void
    {
        try {
            foreach ($this->relationshipTerminationFixtures as $relationshipId) {
                $relationship = CareRelationship::query()->find($relationshipId);
                if ($relationship !== null) {
                    DB::table('care_relationship_permissions')->where('care_relationship_id', $relationshipId)->delete();
                    $patientProfileId = (int) $relationship->patient_profile_id;
                    $caregiverUserId = (int) $relationship->caregiver_user_id;
                    $sourceInvitationId = $relationship->source_invitation_id;
                    $relationship->delete();
                    if ($sourceInvitationId !== null) {
                        CareInvitation::query()->whereKey($sourceInvitationId)->delete();
                    }
                    CareConnectionPair::query()->where('patient_profile_id', $patientProfileId)
                        ->where('caregiver_user_id', $caregiverUserId)->delete();
                }
            }
            foreach ($this->caregiverRequestFixtures as $pair) {
                $requestIds = CareInvitation::query()
                    ->where('patient_profile_id', $pair['patient_profile_id'])
                    ->where('inviter_user_id', $pair['caregiver_user_id'])
                    ->where('request_direction', RequestDirection::CaregiverRequest->value)
                    ->pluck('id');
                if ($requestIds->isNotEmpty()) {
                    DB::table('care_invitation_permissions')->whereIn('care_invitation_id', $requestIds)->delete();
                    CareInvitation::query()->whereIn('id', $requestIds)->delete();
                }
                CareConnectionPair::query()->where('patient_profile_id', $pair['patient_profile_id'])
                    ->where('caregiver_user_id', $pair['caregiver_user_id'])->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_representative_invites_create_one_pending_invitation(): void
    {
        $this->assertIsolatedMySqlDatabase();
        [$representative, $patientProfile] = $this->createRepresentedPatient();
        [$caregiver] = $this->createEligibleCaregiver();
        $permissionGroups = ['health_data.view', 'medications.manage'];
        $prefix = $this->newMarkerPrefix('care-invitation-create-race');
        $workers = [];

        try {
            foreach (['worker-a', 'worker-b'] as $workerId) {
                $workers[] = $this->startWorker(
                    'tests/Fixtures/care_invitation_creation_worker.php',
                    [
                        (string) $representative->id,
                        (string) $patientProfile->id,
                        $caregiver->email,
                        json_encode($permissionGroups, JSON_THROW_ON_ERROR),
                        $prefix,
                        $workerId,
                    ],
                    $workerId,
                );
            }

            foreach (['worker-a', 'worker-b'] as $workerId) {
                $this->awaitMarker($prefix, 'ready.'.$workerId, 30);
            }
            $this->signal($prefix, 'start');

            $this->assertTrue($this->reapWorkers($workers, 45), 'Invitation workers did not exit before the deadline.');
            $results = array_map(fn (array $worker): array => $this->workerResult($worker), $workers);

            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code'], $this->workerDiagnostic($worker));
                $this->assertSame('', trim($worker['stderr']), $this->workerDiagnostic($worker));
            }
            foreach ($results as $result) {
                $this->assertTrue($result['transaction_closed'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
            }

            $created = array_values(array_filter($results, static fn (array $result): bool => ($result['status'] ?? null) === 'created'));
            $conflicts = array_values(array_filter($results, static fn (array $result): bool => ($result['status'] ?? null) === 'pending_request_conflict'));
            $unexpected = array_values(array_filter($results, static fn (array $result): bool => ! in_array($result['status'] ?? null, ['created', 'pending_request_conflict'], true)));

            $this->assertCount(1, $created, json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertCount(1, $conflicts, json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertSame(PendingConnectionConflictReason::PendingRequest->value, $conflicts[0]['reason'] ?? null);
            $this->assertSame([], $unexpected, json_encode($results, JSON_THROW_ON_ERROR));
            fwrite(STDOUT, 'WP-02 full-application worker outcomes: '.json_encode($results, JSON_THROW_ON_ERROR).PHP_EOL);

            $winningInvitationId = (int) $created[0]['invitation_id'];
            $invitations = CareInvitation::query()
                ->where('patient_profile_id', $patientProfile->id)
                ->where('invitee_user_id', $caregiver->id)
                ->get();
            $this->assertCount(1, $invitations);
            $this->assertSame($winningInvitationId, (int) $invitations->first()->id);
            $this->assertSame(InvitationStatus::Pending->value, $invitations->first()->status);

            $permissionRows = CareInvitationPermission::query()
                ->where('care_invitation_id', $winningInvitationId)
                ->orderBy('permission_group')
                ->pluck('permission_group')
                ->all();
            $this->assertEqualsCanonicalizing($permissionGroups, $permissionRows);
            $this->assertSame(2, CareInvitationPermission::query()->count());

            $pair = CareConnectionPair::query()
                ->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)
                ->firstOrFail();
            $this->assertSame(RequestDirection::Invitation->value, $pair->pending_request_direction);
            $this->assertSame($winningInvitationId, (int) $pair->pending_request_id);
            $this->assertSame(0, CareRelationship::query()
                ->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)
                ->count());
        } finally {
            $this->cleanupWorkers($workers, $prefix);
        }
    }

    public function test_pair_coordinator_lock_wait_is_on_the_exact_pair_operation(): void
    {
        $this->assertIsolatedMySqlDatabase();
        [, $patientProfile] = $this->createRepresentedPatient();
        [$caregiver] = $this->createEligibleCaregiver();
        $coordinator = app(PendingPairRequestCoordinatorContract::class);
        $pair = DB::transaction(function () use ($coordinator, $patientProfile, $caregiver): CareConnectionPair {
            $pair = $coordinator->lockPair((int) $patientProfile->id, (int) $caregiver->id);
            $this->assertFalse($coordinator->hasPendingRequest($pair));

            return $pair;
        });
        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull($pair->fresh()->pending_request_id);

        $prefix = $this->newMarkerPrefix('care-pair-lock-race');
        $requestId = random_int(1_000_000, 2_000_000_000);
        $workers = [];

        try {
            $workers[] = $this->startWorker(
                'tests/Fixtures/pending_pair_coordinator_lock_worker.php',
                ['holder', (string) $patientProfile->id, (string) $caregiver->id, (string) $requestId, $prefix],
                'holder',
            );
            $this->awaitMarker($prefix, 'ready.holder', 30);
            $this->signal($prefix, 'start.holder');
            $this->awaitMarker($prefix, 'locked.holder', 30);

            $workers[] = $this->startWorker(
                'tests/Fixtures/pending_pair_coordinator_lock_worker.php',
                ['contender', (string) $patientProfile->id, (string) $caregiver->id, (string) $requestId, $prefix],
                'contender',
            );
            $this->awaitMarker($prefix, 'ready.contender', 30);
            $this->signal($prefix, 'start.contender');
            $evidence = $this->awaitMarker($prefix, 'pair-timeout.contender', 20);

            $this->assertSame(1205, (int) ($evidence['mysql_error_number'] ?? 0));
            $this->assertTrue($evidence['targets_pair_operation'] ?? false, json_encode($evidence, JSON_THROW_ON_ERROR));
            $this->assertTrue($evidence['bindings_match_pair'] ?? false, json_encode($evidence, JSON_THROW_ON_ERROR));
            $this->assertTrue($evidence['transaction_closed'] ?? false, json_encode($evidence, JSON_THROW_ON_ERROR));
            fwrite(STDOUT, 'WP-02 pair-lock contention evidence: '.json_encode($evidence, JSON_THROW_ON_ERROR).PHP_EOL);

            $this->signal($prefix, 'release.holder');
            $holderResult = $this->awaitMarker($prefix, 'done.holder', 20);
            $this->assertSame('reservation_committed', $holderResult['status'] ?? null);
            $this->assertSame($requestId, (int) ($holderResult['request_id'] ?? 0));
            $this->assertTrue($holderResult['transaction_closed'] ?? false);
            $this->signal($prefix, 'retry.contender');

            $this->assertTrue($this->reapWorkers($workers, 25), 'Pair lock workers did not exit before the deadline.');
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code'], $this->workerDiagnostic($worker));
                $this->assertSame('', trim($worker['stderr']), $this->workerDiagnostic($worker));
            }

            $contenderResult = $this->workerResult($workers[1]);
            $this->assertSame('reservation_observed', $contenderResult['status'] ?? null);
            $this->assertTrue($contenderResult['pending'] ?? false);
            $this->assertSame(RequestDirection::Invitation->value, $contenderResult['direction'] ?? null);
            $this->assertSame($requestId, (int) ($contenderResult['request_id'] ?? 0));
            $this->assertTrue($contenderResult['first_transaction_closed'] ?? false);
            $this->assertTrue($contenderResult['retry_transaction_closed'] ?? false);

            $persistedPair = CareConnectionPair::query()
                ->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)
                ->firstOrFail();
            $this->assertSame(RequestDirection::Invitation->value, $persistedPair->pending_request_direction);
            $this->assertSame($requestId, (int) $persistedPair->pending_request_id);
            $this->assertSame(1, CareConnectionPair::query()
                ->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)
                ->count());
        } finally {
            $this->cleanupWorkers($workers, $prefix);
        }
    }

    public function test_concurrent_termination_contends_on_pair_lock_and_revokes_relationship(): void
    {
        $this->assertIsolatedMySqlDatabase();
        [$patient, $patientProfile] = $this->createRegisteredPatient();
        [$caregiver] = $this->createEligibleCaregiver();
        $invitation = CareInvitation::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'inviter_user_id' => $patient->id,
            'invitee_user_id' => $caregiver->id,
            'request_direction' => RequestDirection::Invitation->value,
            'status' => InvitationStatus::Accepted->value,
            'expires_at' => now()->addDay(),
            'responded_at' => now(),
            'responded_by_user_id' => $caregiver->id,
        ]);
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patientProfile->id,
            'caregiver_user_id' => $caregiver->id,
            'source_invitation_id' => $invitation->id,
            'status' => 'ACTIVE',
            'activated_at' => now(),
        ]);
        DB::table('care_relationship_permissions')->insert([
            'care_relationship_id' => $relationship->id,
            'permission_group' => 'health_data.view',
        ]);
        CareConnectionPair::query()->firstOrCreate([
            'patient_profile_id' => $patientProfile->id,
            'caregiver_user_id' => $caregiver->id,
        ]);
        $this->relationshipTerminationFixtures[] = (int) $relationship->id;

        $prefix = $this->newMarkerPrefix('care-relationship-termination-race');
        $workers = [];

        try {
            $workers[] = $this->startWorker('tests/Fixtures/care_relationship_termination_worker.php', [
                (string) $patient->id,
                (string) $relationship->id,
                $prefix,
                'winner',
                'winner',
            ], 'termination-winner');
            $workers[] = $this->startWorker('tests/Fixtures/care_relationship_termination_worker.php', [
                (string) $caregiver->id,
                (string) $relationship->id,
                $prefix,
                'loser',
                'loser',
            ], 'termination-loser');

            $winnerReady = $this->awaitMarker($prefix, 'ready.winner', 30, $workers);
            $loserReady = $this->awaitMarker($prefix, 'ready.loser', 30, $workers);
            $this->assertNotSame((int) $winnerReady['connection_id'], (int) $loserReady['connection_id']);

            $this->signal($prefix, 'start.winner');
            $this->awaitMarker($prefix, 'relationship-updated.winner', 30, $workers);
            $this->signal($prefix, 'start.loser');
            $timeoutEvidence = $this->awaitMarker($prefix, 'pair-lock-timeout.loser', 15, $workers);
            $this->assertSame(1205, (int) ($timeoutEvidence['mysql_error_number'] ?? 0));
            $this->assertMatchesRegularExpression('/care_connection_pairs/i', (string) ($timeoutEvidence['sql'] ?? ''));
            $this->assertSame(
                [(int) $patientProfile->id, (int) $caregiver->id],
                array_map('intval', array_slice($timeoutEvidence['bindings'] ?? [], 0, 2)),
                'The lock timeout must identify the same patient-caregiver pair.',
            );
            $this->assertTrue($timeoutEvidence['transaction_closed'] ?? false, json_encode($timeoutEvidence, JSON_THROW_ON_ERROR));

            $this->signal($prefix, 'release-winner');
            $this->awaitMarker($prefix, 'winner-committed.winner', 20, $workers);
            $this->signal($prefix, 'retry-loser');
            $this->assertTrue($this->reapWorkers($workers, 40), 'Termination workers did not exit before the deadline.');

            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code'], $this->workerDiagnostic($worker));
                $this->assertSame('', trim($worker['stderr']), $this->workerDiagnostic($worker));
            }

            $winnerResult = $this->workerResult($workers[0]);
            $loserResult = $this->workerResult($workers[1]);
            $this->assertSame('terminated', $winnerResult['status'] ?? null);
            $this->assertSame('not_active', $loserResult['status'] ?? null);
            $this->assertTrue($winnerResult['transaction_closed'] ?? false);
            $this->assertTrue($loserResult['transaction_closed'] ?? false);
            $this->assertTrue($loserResult['first_attempt_lock_timeout'] ?? false);
            $this->assertTrue($loserResult['first_attempt_transaction_closed'] ?? false);
            $this->assertSame((string) $timeoutEvidence['sql'], (string) ($loserResult['first_attempt_sql'] ?? ''));

            $persisted = CareRelationship::query()->findOrFail($relationship->id);
            $this->assertSame('TERMINATED', $persisted->status);
            $this->assertSame((int) $patient->id, (int) $persisted->terminated_by_user_id);
            $this->assertNotNull($persisted->terminated_at);
            $this->assertSame(1, CareRelationship::query()->whereKey($relationship->id)->count());
            $this->assertSame(1, DB::table('care_relationship_permissions')
                ->where('care_relationship_id', $relationship->id)->count());
            fwrite(STDOUT, 'WP-04 termination pair-lock contention evidence: '.json_encode([
                'timeout' => $timeoutEvidence,
                'winner' => $winnerResult,
                'loser' => $loserResult,
            ], JSON_THROW_ON_ERROR).PHP_EOL);
        } finally {
            $this->cleanupWorkers($workers, $prefix);
        }
    }

    public function test_wp02_invitation_wins_over_concurrent_wp03_caregiver_request(): void
    {
        $this->runCrossDirectionRace(RequestDirection::Invitation->value);
    }

    public function test_wp03_caregiver_request_wins_over_concurrent_wp02_invitation(): void
    {
        $this->runCrossDirectionRace(RequestDirection::CaregiverRequest->value);
    }

    private function runCrossDirectionRace(string $winnerDirection): void
    {
        $this->assertIsolatedMySqlDatabase();
        [$patient, $patientProfile] = $this->createRegisteredPatient();
        [$caregiver] = $this->createEligibleCaregiver();
        if ($winnerDirection === RequestDirection::CaregiverRequest->value) {
            $this->caregiverRequestFixtures[] = [
                'patient_profile_id' => (int) $patientProfile->id,
                'caregiver_user_id' => (int) $caregiver->id,
            ];
        }
        $loserDirection = $winnerDirection === RequestDirection::Invitation->value
            ? RequestDirection::CaregiverRequest->value
            : RequestDirection::Invitation->value;
        $winnerActor = $winnerDirection === RequestDirection::Invitation->value ? (int) $patient->id : (int) $caregiver->id;
        $loserActor = $winnerDirection === RequestDirection::Invitation->value ? (int) $caregiver->id : (int) $patient->id;
        $prefix = $this->newMarkerPrefix('care-cross-direction-race');
        $workers = [];

        try {
            $workers[] = $this->startWorker('tests/Fixtures/care_network_cross_direction_worker.php', [
                $winnerDirection,
                (string) $winnerActor,
                (string) $patientProfile->id,
                $patient->email,
                (string) $caregiver->id,
                json_encode(['health_data.view', 'medications.manage'], JSON_THROW_ON_ERROR),
                $prefix,
                'winner',
                'winner',
            ], 'cross-winner');
            $workers[] = $this->startWorker('tests/Fixtures/care_network_cross_direction_worker.php', [
                $loserDirection,
                (string) $loserActor,
                (string) $patientProfile->id,
                $patient->email,
                (string) $caregiver->id,
                json_encode(['health_data.view', 'medications.manage'], JSON_THROW_ON_ERROR),
                $prefix,
                'loser',
                'loser',
            ], 'cross-loser');
            $winnerReady = $this->awaitMarker($prefix, 'ready.winner', 30, $workers);
            $loserReady = $this->awaitMarker($prefix, 'ready.loser', 30, $workers);
            $this->assertGreaterThan(0, (int) ($winnerReady['connection_id'] ?? 0));
            $this->assertGreaterThan(0, (int) ($loserReady['connection_id'] ?? 0));
            $this->assertNotSame((int) $winnerReady['connection_id'], (int) $loserReady['connection_id']);
            $this->signal($prefix, 'start.winner');
            $this->awaitMarker($prefix, 'reservation-written.winner', 30, $workers);
            $this->signal($prefix, 'start.loser');
            $waitEvidence = $this->awaitMarker($prefix, 'lock-wait-observed.loser', 20, $workers);
            $this->assertSame(1205, (int) ($waitEvidence['mysql_error_number'] ?? 0), json_encode($waitEvidence, JSON_THROW_ON_ERROR));
            $this->assertTrue($waitEvidence['transaction_closed'] ?? false, json_encode($waitEvidence, JSON_THROW_ON_ERROR));
            $this->assertNotSame('', trim((string) ($waitEvidence['sql'] ?? '')));
            $this->assertMatchesRegularExpression('/\bpersonal_profiles\b/i', (string) $waitEvidence['sql']);
            $this->assertSame([(int) $caregiver->id], array_map('intval', $waitEvidence['bindings'] ?? []));
            $this->signal($prefix, 'release-winner');
            $this->awaitMarker($prefix, 'winner-committed.winner', 20, $workers);
            $this->signal($prefix, 'retry-loser');

            $this->assertTrue($this->reapWorkers($workers, 50), 'Cross-direction workers did not exit before the deadline.');
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code'], $this->workerDiagnostic($worker));
                $this->assertSame('', trim($worker['stderr']), $this->workerDiagnostic($worker));
            }
            $results = array_map(fn (array $worker): array => $this->workerResult($worker), $workers);
            foreach ($results as $result) {
                $this->assertTrue($result['transaction_closed'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
            }
            $this->assertSame('created', $results[0]['status'] ?? null);
            $this->assertSame('pending_request_conflict', $results[1]['status'] ?? null);
            $this->assertSame($winnerDirection, $results[0]['direction'] ?? null);
            $this->assertSame($loserDirection, $results[1]['direction'] ?? null);
            $this->assertSame(PendingConnectionConflictReason::PendingRequest->value, $results[1]['reason'] ?? null);
            $this->assertTrue($results[1]['first_attempt_lock_timeout'] ?? false, json_encode($results[1], JSON_THROW_ON_ERROR));
            $this->assertTrue($results[1]['first_attempt_transaction_closed'] ?? false, json_encode($results[1], JSON_THROW_ON_ERROR));
            $this->assertSame((string) $waitEvidence['sql'], (string) ($results[1]['first_attempt_sql'] ?? ''));
            $this->assertSame($waitEvidence['bindings'], $results[1]['first_attempt_bindings'] ?? null);
            fwrite(STDOUT, 'WP-02/WP-03 race (winner '.$winnerDirection.'): '.json_encode($results, JSON_THROW_ON_ERROR).PHP_EOL);

            $rows = CareInvitation::query()->where('patient_profile_id', $patientProfile->id)->get();
            $this->assertCount(1, $rows);
            $winningId = (int) $results[0]['request_id'];
            $this->assertSame($winningId, (int) $rows->first()->getKey());
            $this->assertSame($winnerDirection, $rows->first()->request_direction);
            $this->assertSame(InvitationStatus::Pending->value, $rows->first()->status);
            $this->assertSame(1, CareInvitation::query()->where('patient_profile_id', $patientProfile->id)
                ->where('status', InvitationStatus::Pending->value)->count());

            $pair = CareConnectionPair::query()->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)->firstOrFail();
            $this->assertSame($winnerDirection, $pair->pending_request_direction);
            $this->assertSame($winningId, (int) $pair->pending_request_id);
            $this->assertSame(0, CareRelationship::query()->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)->count());
            $expectedInvitationPermissions = $winnerDirection === RequestDirection::Invitation->value ? 2 : 0;
            $this->assertSame($expectedInvitationPermissions, CareInvitationPermission::query()->count());
            $this->assertSame(0, DB::table('care_relationship_permissions')->count());
            $this->assertSame(1, CareConnectionPair::query()->where('patient_profile_id', $patientProfile->id)
                ->where('caregiver_user_id', $caregiver->id)->count());
        } finally {
            $this->cleanupWorkers($workers, $prefix);
        }
    }

    /** @return array{User, PatientProfile} */
    private function createRegisteredPatient(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Cross Direction Patient',
            'date_of_birth' => '1980-01-02',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['patient']);
        DB::transaction(function () use ($profile, $roles): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($roles->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->save();
        });
        $this->actingAs($user)->post(route('usermanagement.patients.store-self'))->assertRedirect();

        return [$user, PatientProfile::query()->where('personal_profile_id', $profile->id)->firstOrFail()];
    }

    /** @return array{User, PatientProfile} */
    private function createRepresentedPatient(): array
    {
        [$representative] = $this->createEligibleCaregiver();
        $this->actingAs($representative)->post(route('usermanagement.patients.store-other'), [
            'full_name' => 'Concurrency Test Patient',
            'date_of_birth' => '1950-01-02',
            'gender' => 'female',
        ])->assertRedirect();

        $patientProfile = PatientProfile::query()
            ->where('created_by_user_id', $representative->id)
            ->firstOrFail();

        $this->assertDatabaseHas('authorized_representative_assignments', [
            'patient_profile_id' => $patientProfile->id,
            'representative_user_id' => $representative->id,
        ]);

        return [$representative, $patientProfile];
    }

    /** @return array{User, PersonalProfile} */
    private function createEligibleCaregiver(): array
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Concurrency Test Caregiver',
            'date_of_birth' => '1990-01-02',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['caregiver']);

        DB::transaction(function () use ($profile, $roles): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($roles->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->save();
        });

        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        return [$user, $profile->fresh()];
    }

    private function assertIsolatedMySqlDatabase(): void
    {
        $this->assertSame('mysql_testing', config('database.default'));
        $connection = DB::connection();
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('sanad_ai_test', $connection->getDatabaseName());
    }

    private function newMarkerPrefix(string $label): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.$label.'-'.bin2hex(random_bytes(12));
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function startWorker(string $fixture, array $arguments, string $id): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', base_path($fixture), ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        $this->assertIsResource($process, 'Could not start worker '.$id.'.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return [
            'id' => $id,
            'process' => $process,
            'pipes' => $pipes,
            'stdout' => '',
            'stderr' => '',
            'exit_code' => null,
            'finished' => false,
            'closed' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function awaitMarker(string $prefix, string $name, int $timeoutSeconds, ?array &$workers = null): array
    {
        $path = $prefix.'.'.$name;
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                $contents = (string) file_get_contents($path);
                $decoded = json_decode($contents, true);

                return is_array($decoded) ? $decoded : ['marker' => $contents];
            }

            usleep(10_000); // Bounded marker polling; workers synchronize on the marker files.
        }

        $diagnostics = [];
        if ($workers !== null) {
            foreach ($workers as &$worker) {
                $this->drainWorkerPipes($worker);
                $diagnostics[] = $this->workerDiagnostic($worker);
            }
            unset($worker);
        }
        $this->fail('Timed out waiting for worker marker '.$name.'. '.implode(' | ', $diagnostics));
    }

    private function signal(string $prefix, string $name): void
    {
        file_put_contents($prefix.'.'.$name, 'release', LOCK_EX);
    }

    /** @param list<array<string, mixed>> $workers */
    private function reapWorkers(array &$workers, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            $allFinished = true;
            foreach ($workers as &$worker) {
                $this->drainWorkerPipes($worker);
                if (! $worker['finished']) {
                    $status = proc_get_status($worker['process']);
                    if (! $status['running']) {
                        $worker['finished'] = true;
                        $worker['exit_code'] = $status['exitcode'];
                    } else {
                        $allFinished = false;
                    }
                }
            }
            unset($worker);

            if ($allFinished) {
                foreach ($workers as &$worker) {
                    if (! $worker['closed']) {
                        $this->drainWorkerPipes($worker);
                        foreach ([1, 2] as $pipeIndex) {
                            if (is_resource($worker['pipes'][$pipeIndex])) {
                                fclose($worker['pipes'][$pipeIndex]);
                            }
                        }
                        $closeCode = proc_close($worker['process']);
                        if (! is_int($worker['exit_code']) || $worker['exit_code'] < 0) {
                            $worker['exit_code'] = $closeCode;
                        }
                        $worker['closed'] = true;
                    }
                }
                unset($worker);

                return true;
            }

            usleep(10_000);
        }

        return false;
    }

    /** @param array<string, mixed> $worker */
    private function drainWorkerPipes(array &$worker): void
    {
        foreach ([1 => 'stdout', 2 => 'stderr'] as $pipeIndex => $streamKey) {
            if (is_resource($worker['pipes'][$pipeIndex])) {
                $worker[$streamKey] .= stream_get_contents($worker['pipes'][$pipeIndex]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $worker
     * @return array<string, mixed>
     */
    private function workerResult(array $worker): array
    {
        foreach (array_reverse(preg_split('/\R/', trim($worker['stdout'])) ?: []) as $line) {
            $result = json_decode($line, true);
            if (is_array($result)) {
                return $result;
            }
        }

        $this->fail($this->workerDiagnostic($worker));
    }

    /** @param array<string, mixed> $worker */
    private function workerDiagnostic(array $worker): string
    {
        return 'Worker '.$worker['id'].' failed. Exit='.$worker['exit_code'].'; stdout='.trim($worker['stdout']).'; stderr='.trim($worker['stderr']);
    }

    /** @param list<array<string, mixed>> $workers */
    private function cleanupWorkers(array &$workers, string $prefix): void
    {
        foreach (['abort', 'start', 'start.holder', 'start.contender', 'release.holder', 'retry.contender', 'start.winner', 'start.loser', 'release-winner', 'retry-loser'] as $gate) {
            $this->signal($prefix, $gate);
        }

        if (! $this->reapWorkers($workers, 12)) {
            foreach ($workers as &$worker) {
                if (! $worker['finished'] && is_resource($worker['process'])) {
                    @proc_terminate($worker['process']);
                    $worker['finished'] = true;
                }
            }
            unset($worker);

            foreach ($workers as &$worker) {
                if (is_resource($worker['process'])) {
                    @proc_close($worker['process']);
                }
                foreach ([1, 2] as $pipeIndex) {
                    if (is_resource($worker['pipes'][$pipeIndex])) {
                        fclose($worker['pipes'][$pipeIndex]);
                    }
                }
                $worker['closed'] = true;
            }
            unset($worker);
        }

        foreach (glob($prefix.'.*') ?: [] as $marker) {
            if (str_starts_with($marker, $prefix.'.') && is_file($marker)) {
                @unlink($marker);
            }
        }
    }
}
