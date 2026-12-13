<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->host = User::factory()->create();
    }

    private function admin(): self
    {
        $this->actingAs($this->admin)->withSession(['authenticated_at' => time()]);

        return $this;
    }

    private function host(): self
    {
        $this->actingAs($this->host)->withSession(['authenticated_at' => time()]);

        return $this;
    }

    private function meeting(array $attributes = []): Meeting
    {
        return Meeting::create(array_merge(['uuid' => (string) Str::uuid(), 'meeting_code' => bin2hex(random_bytes(16)), 'host_id' => $this->host->id, 'title' => 'Team meeting', 'max_participants' => 3, 'expires_at' => now()->addHour()], $attributes));
    }

    public function test_non_admin_cannot_list_all_meetings(): void
    {
        $this->host()->getJson('/api/v1/admin/meetings')->assertForbidden();
    }

    public function test_guest_cannot_list_all_meetings(): void
    {
        $this->getJson('/api/v1/admin/meetings')->assertUnauthorized();
    }

    public function test_admin_lists_all_meetings_across_hosts(): void
    {
        $a = $this->meeting(['title' => 'First']);
        $b = $this->meeting(['title' => 'Second', 'host_id' => User::factory()->create()->id]);

        $response = $this->admin()->getJson('/api/v1/admin/meetings')->assertOk();

        $meetings = collect($response->json('meetings'));
        $codes = $meetings->pluck('meeting_code');
        $this->assertContains($a->meeting_code, $codes);
        $this->assertContains($b->meeting_code, $codes);
        $this->assertSame(2, $meetings->count());
        $this->assertNotNull($meetings->firstWhere('meeting_code', $b->meeting_code)['host']['email']);
    }

    public function test_admin_views_meeting_records(): void
    {
        $m = $this->meeting();
        $m->participants()->create(['identity' => 'guest-1', 'display_name' => 'Alice', 'role' => 'participant', 'joined_at' => now()]);
        $m->admissions()->create(['participant_identifier' => 'guest-2', 'display_name' => 'Bob', 'status' => 'pending']);
        $m->events()->create(['event_type' => 'meeting.created', 'payload' => ['actor' => $this->host->id]]);

        $response = $this->admin()->getJson('/api/v1/admin/meetings/'.$m->meeting_code.'/records')->assertOk();

        $response->assertJsonPath('meeting.title', 'Team meeting');
        $response->assertJsonCount(1, 'participants');
        $response->assertJsonCount(1, 'admissions');
        $response->assertJsonCount(1, 'events');
    }

    public function test_admin_lists_users(): void
    {
        $this->admin()->getJson('/api/v1/admin/users')->assertOk()
            ->assertJsonPath('users.0.email', $this->host->email);
    }
}
