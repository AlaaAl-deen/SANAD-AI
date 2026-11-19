<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Modules\CareNetwork\Domain\InvitationStatus;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\CareNetwork\Events\CareRelationshipTerminated;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Models\InAppNotification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\MySqlIntegrationTestCase;

class CareNetworkNotificationAfterCommitTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    public function test_invitation_created_notification_is_written_only_after_commit(): void
    {
        $recipient = User::factory()->create();

        DB::beginTransaction();
        Event::dispatch(new CareInvitationCreated(601, (int) $recipient->id, RequestDirection::Invitation->value));
        $this->assertDatabaseCount('in_app_notifications', 0);
        DB::commit();

        $this->assertDatabaseHas('in_app_notifications', [
            'recipient_account_id' => $recipient->id,
            'type' => InAppNotificationType::InvitationCreated->value,
            'event_key' => 'care.invitation.created:601:created',
        ]);
    }

    public function test_rolled_back_invitation_response_creates_no_notification(): void
    {
        $recipient = User::factory()->create();

        DB::beginTransaction();
        Event::dispatch(new CareInvitationResponded(
            602,
            (int) $recipient->id,
            RequestDirection::Invitation->value,
            InvitationStatus::Accepted->value,
        ));
        DB::rollBack();

        $this->assertDatabaseCount('in_app_notifications', 0);
    }

    public function test_relationship_termination_notifies_distinct_parties_once_and_retains_actor_notice(): void
    {
        $sameParty = User::factory()->create();
        $caregiver = User::factory()->create();

        Event::dispatch(new CareRelationshipTerminated(
            relationshipId: 603,
            patientAccountId: (int) $sameParty->id,
            currentRepresentativeAccountId: null,
            caregiverAccountId: (int) $caregiver->id,
            actorAccountId: (int) $sameParty->id,
        ));

        $this->assertSame(2, InAppNotification::query()->count());
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $sameParty->id)->count());
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $caregiver->id)->count());
        $this->assertSame(2, InAppNotification::query()->where('type', InAppNotificationType::RelationshipTerminated->value)->count());
    }

    public function test_repeated_committed_event_processing_is_database_idempotent(): void
    {
        $recipient = User::factory()->create();
        $event = new CareInvitationResponded(
            604,
            (int) $recipient->id,
            RequestDirection::Invitation->value,
            InvitationStatus::Rejected->value,
        );

        Event::dispatch($event);
        Event::dispatch($event);

        $this->assertSame(1, InAppNotification::query()->count());
        $this->assertSame(InAppNotificationType::InvitationRejected->value, InAppNotification::query()->firstOrFail()->type);
    }
}
