<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\User;
use App\Services\LiveKitGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ReopenMeetingTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->host = User::factory()->create();
        $gateway = Mockery::mock(LiveKitGateway::class);
        $gateway->shouldReceive('ensureRoom')->andReturn('room-sid')->byDefault();
        $gateway->shouldReceive('token')->andReturn('token')->byDefault();
        $gateway->shouldReceive('deleteRoom', 'remove')->andReturnNull()->byDefault();
        $this->app->instance(LiveKitGateway::class, $gateway);
    }

    private function actAs(User $user): self
    {
        $this->actingAs($user)->withSession(['authenticated_at' => time()]);

        return $this;
    }

    private function meeting(array $attributes = []): Meeting
    {
        return Meeting::create(array_merge(['uuid' => (string) Str::uuid(), 'meeting_code' => Meeting::generateCode(), 'host_id' => $this->host->id, 'title' => 'Weekly sync',
            'max_participants' => 5, 'duration_minutes' => 45, 'status' => 'ended', 'ended_at' => now()->subHour(), 'livekit_sid' => 'old-sid', 'locked' => true,
            'expires_at' => now()->subMinutes(30)], $attributes));
    }

    public function test_host_reopens_an_ended_meeting_with_the_same_code_and_a_fresh_window(): void
    {
        $meeting = $this->meeting();
        $oldRoom = $meeting->uuid;

        $this->actAs($this->host)->postJson("/api/v1/meetings/{$meeting->meeting_code}/reopen")
            ->assertOk()
            ->assertJsonPath('meeting.meeting_code', $meeting->meeting_code)
            ->assertJsonPath('meeting.status', 'created')
            ->assertJsonPath('meeting.locked', false)
            ->assertJsonPath('meeting.can_join', true);

        $meeting->refresh();
        $this->assertNotSame($oldRoom, $meeting->uuid);
        $this->assertNull($meeting->ended_at);
        $this->assertNull($meeting->livekit_sid);
        $this->assertEqualsWithDelta(now()->addMinutes(45)->timestamp, $meeting->expires_at->timestamp, 5);
        $this->assertDatabaseHas('meeting_events', ['meeting_id' => $meeting->id, 'event_type' => 'meeting.reopened']);
        $this->postJson("/api/v1/meetings/{$meeting->meeting_code}/join", ['display_name' => 'Host'])->assertOk();
    }

    public function test_expired_meetings_can_be_reopened_and_open_ones_cannot(): void
    {
        $expired = $this->meeting(['status' => 'active', 'ended_at' => null]);
        $this->actAs($this->host)->postJson("/api/v1/meetings/{$expired->meeting_code}/reopen")->assertOk();

        $open = $this->meeting(['status' => 'created', 'ended_at' => null, 'expires_at' => now()->addHour()]);
        $this->postJson("/api/v1/meetings/{$open->meeting_code}/reopen")->assertConflict();
    }

    public function test_only_the_host_can_reopen(): void
    {
        $meeting = $this->meeting();
        $this->postJson("/api/v1/meetings/{$meeting->meeting_code}/reopen")->assertUnauthorized();
        $this->actAs(User::factory()->create())->postJson("/api/v1/meetings/{$meeting->meeting_code}/reopen")->assertForbidden();
        $this->assertSame('ended', $meeting->fresh()->status);
    }

    public function test_previous_approvals_reset_while_rejections_and_removals_persist(): void
    {
        $meeting = $this->meeting(['access_mode' => 'approval']);
        $meeting->admissions()->create(['participant_identifier' => 'guest:approved', 'display_name' => 'Approved', 'status' => 'approved']);
        $meeting->admissions()->create(['participant_identifier' => 'guest:waiting', 'display_name' => 'Waiting', 'status' => 'pending']);
        $meeting->admissions()->create(['participant_identifier' => 'guest:rejected', 'display_name' => 'Rejected', 'status' => 'rejected']);
        $meeting->participants()->create(['identity' => 'guest:removed', 'display_name' => 'Removed', 'role' => 'participant', 'removed_at' => now()->subHour()]);

        $this->actAs($this->host)->postJson("/api/v1/meetings/{$meeting->meeting_code}/reopen")->assertOk();

        $this->assertSame(['rejected'], $meeting->admissions()->pluck('status')->all());
        $this->assertNotNull($meeting->participants()->where('identity', 'guest:removed')->value('removed_at'));
    }

    public function test_a_scheduled_meeting_reopens_as_an_instant_meeting_within_the_current_duration_cap(): void
    {
        config(['meeting.max_minutes' => 30]);
        $meeting = $this->meeting(['scheduled_at' => now()->subHours(2), 'duration_minutes' => 60]);

        $this->actAs($this->host)->postJson("/api/v1/meetings/{$meeting->meeting_code}/reopen")->assertOk()->assertJsonPath('meeting.scheduled_at', null);

        $this->assertSame(30, $meeting->fresh()->duration_minutes);
    }
}
