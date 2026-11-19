<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use App\Modules\CareNetwork\Events\CareInvitationResponded;
use App\Modules\Notifications\Application\InAppNotificationWriter;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Listeners\HandleCareNetworkNotifications;
use App\Modules\Notifications\Models\InAppNotification;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class InAppNotificationsTest extends MySqlIntegrationTestCase
{
    use RefreshDatabase;

    public function test_committed_care_events_create_arabic_notifications_for_the_intended_account(): void
    {
        app()->setLocale('ar');
        $recipient = $this->activeAccount();
        $unrelated = $this->activeAccount();
        $listener = app(HandleCareNetworkNotifications::class);

        $listener->invitationCreated(new CareInvitationCreated(41, (int) $recipient->id, RequestDirection::Invitation->value));
        $listener->invitationResponded(new CareInvitationResponded(41, (int) $recipient->id, RequestDirection::Invitation->value, 'ACCEPTED'));

        $this->assertDatabaseCount('in_app_notifications', 2);
        $this->assertDatabaseHas('in_app_notifications', [
            'recipient_account_id' => $recipient->id,
            'type' => InAppNotificationType::InvitationCreated->value,
            'event_key' => 'care.invitation.created:41:created',
        ]);
        $created = InAppNotification::query()->where('event_key', 'care.invitation.created:41:created')->firstOrFail();
        $this->assertSame([], $created->payload);
        $this->assertSame(0, InAppNotification::query()->where('recipient_account_id', $unrelated->id)->count());
        $this->assertSame('لديك دعوة جديدة للانضمام إلى شبكة الرعاية.', InAppNotification::query()->firstOrFail()->message);
    }

    public function test_database_uniqueness_makes_event_retries_idempotent_and_allows_distinct_recipients(): void
    {
        $first = $this->activeAccount();
        $second = $this->activeAccount();
        $writer = app(InAppNotificationWriter::class);

        $writer->write((int) $first->id, InAppNotificationType::CaregiverRequestCreated, 'event-100');
        $writer->write((int) $first->id, InAppNotificationType::CaregiverRequestCreated, 'event-100');
        $writer->write((int) $second->id, InAppNotificationType::CaregiverRequestCreated, 'event-100');

        $this->assertSame(2, InAppNotification::query()->count());
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $first->id)->count());
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $second->id)->count());
    }

    public function test_inactive_and_missing_recipients_receive_no_notification(): void
    {
        $inactive = $this->activeAccount();
        $inactive->forceFill(['status' => 'suspended'])->save();
        $writer = app(InAppNotificationWriter::class);

        $writer->write((int) $inactive->id, InAppNotificationType::InvitationCreated, 'inactive-event');
        $writer->write(0, InAppNotificationType::InvitationCreated, 'invalid-event');

        $this->assertDatabaseCount('in_app_notifications', 0);
    }

    public function test_authenticated_user_can_only_list_and_read_their_own_notifications(): void
    {
        $owner = $this->activeAccount();
        $other = $this->activeAccount();
        $own = $this->notification((int) $owner->id, 'own-event', InAppNotificationType::InvitationCreated);
        $foreign = $this->notification((int) $other->id, 'foreign-event', InAppNotificationType::InvitationRejected);

        $this->actingAs($owner)->get(route('notifications.index'))->assertOk()
            ->assertSee('الإشعارات')->assertSee($own->title)->assertDontSee($foreign->title);
        $this->actingAs($owner)->post(route('notifications.read', ['notification' => $foreign->id]))->assertNotFound();
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_read_state_count_and_bulk_read_are_scoped_to_the_authenticated_account(): void
    {
        $owner = $this->activeAccount();
        $other = $this->activeAccount();
        $first = $this->notification((int) $owner->id, 'one');
        $second = $this->notification((int) $owner->id, 'two');
        $foreign = $this->notification((int) $other->id, 'three');

        $this->actingAs($owner)->post(route('notifications.read', ['notification' => $first->id]))->assertRedirect(route('notifications.index'));
        $this->assertSame(1, InAppNotification::query()->where('recipient_account_id', $owner->id)->whereNull('read_at')->count());
        $this->actingAs($owner)->post(route('notifications.read-all'))->assertRedirect(route('notifications.index'));
        $this->assertSame(0, InAppNotification::query()->where('recipient_account_id', $owner->id)->whereNull('read_at')->count());
        $this->assertNull($foreign->fresh()->read_at);
        $this->assertNotNull($second->fresh()->read_at);
    }

    public function test_unauthenticated_user_cannot_access_notification_operations(): void
    {
        $item = $this->notification((int) $this->activeAccount()->id, 'private-event');
        auth()->logout();

        $this->get(route('notifications.index'))->assertRedirect(route('identity.login'));
        $this->post(route('notifications.read', ['notification' => $item->id]))->assertRedirect(route('identity.login'));
        $this->post(route('notifications.read-all'))->assertRedirect(route('identity.login'));
    }

    public function test_notifications_contain_no_patient_or_health_data_and_action_links_are_module_routes(): void
    {
        $recipient = $this->activeAccount();
        $listener = app(HandleCareNetworkNotifications::class);
        $listener->invitationCreated(new CareInvitationCreated(77, (int) $recipient->id, RequestDirection::Invitation->value));
        $item = InAppNotification::query()->firstOrFail();

        $this->assertSame([], $item->payload);
        $this->assertStringNotContainsString((string) $recipient->email, json_encode($item->payload));
        $this->assertSame(route('care-network.invitations.incoming'), $item->action_url);
    }

    public function test_notification_content_is_localized_without_storing_rendered_text(): void
    {
        app()->setLocale('ar');
        $this->assertSame('دعوة رعاية جديدة', InAppNotificationType::InvitationCreated->title());
        app()->setLocale('en');
        $this->assertSame('New care invitation', InAppNotificationType::InvitationCreated->title());
        $this->assertDatabaseCount('in_app_notifications', 0);
    }

    private function activeAccount(): User
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Test Account',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $roles = app(InitialRoleSelectionContract::class);
        $roles->replaceForProfile((int) $profile->id, ['patient']);
        DB::table('personal_profiles')->where('id', $profile->id)->update(['profile_completion_status' => 'complete']);

        return $user;
    }

    private function notification(int $recipientId, string $eventKey, InAppNotificationType $type = InAppNotificationType::RelationshipTerminated): InAppNotification
    {
        return InAppNotification::query()->create([
            'recipient_account_id' => $recipientId,
            'type' => $type->value,
            'event_key' => $eventKey,
            'payload' => [],
        ]);
    }
}
