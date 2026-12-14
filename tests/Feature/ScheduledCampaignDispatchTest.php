<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMember;
use App\Models\RecipientLog;
use App\Models\User;
use App\Services\CampaignApprovalService;
use App\Services\CampaignProcessingService;
use App\Services\PabblyRateLimiterService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScheduledCampaignDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('username', 'admin')->first()
            ?: User::factory()->create(['role' => 'admin']);

        Config::set('pabbly.api_key', 'pem_scheduled_test_key');
        Config::set('pabbly.rate_limit_enabled', true);
        Config::set('pabbly.dispatch_interval_seconds', 0);
        Config::set('pabbly.force_pabbly_in_testing', true);

        app(PabblyRateLimiterService::class)->clearState('pem_scheduled_test_key');
    }

    protected function actingAsAppUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'user_id' => $user->id,
            'username' => $user->username,
            'role' => $user->effectiveRoleSlug(),
            'email' => $user->email,
        ]);
    }

    protected function fakePabblySuccess(): void
    {
        $seq = 0;
        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function () use (&$seq) {
                $seq++;
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_sched_' . $seq],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);
    }

    /**
     * @return array{campaign: Campaign, logs: RecipientLog[]}
     */
    protected function createScheduledCampaign(Carbon $scheduledAt, int $count = 2, ?User $owner = null): array
    {
        $creator = $owner ?: $this->admin;

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'user_id' => $creator->id,
            'subject' => 'Scheduled Campaign ' . Str::random(6),
            'body' => '<p>Hello {{Email}}</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauctions.com',
            'status' => 'scheduled',
            'scheduled_at' => $scheduledAt,
            'total_requested' => $count,
            'total_approved' => $count,
            'total_blocked' => 0,
            'approved_by' => $this->admin->id,
            'approval_at' => Carbon::now()->subHour(),
        ]);

        $logs = [];
        for ($i = 1; $i <= $count; $i++) {
            $email = "sched{$i}_" . Str::lower(Str::random(4)) . '@example.com';
            $member = CampaignMember::create([
                'campaign_id' => $campaign->id,
                'record_type' => 'Contact',
                'salesforce_record_id' => 'RAW_' . substr(md5($email), 0, 15),
                'email' => $email,
                'name' => $email,
                'status' => 'scheduled',
            ]);
            $logs[] = RecipientLog::create([
                'campaign_id' => $campaign->id,
                'campaign_member_id' => $member->id,
                'email' => $email,
                'salesforce_record_id' => $member->salesforce_record_id,
                'salesforce_object' => 'Raw',
                'record_owner_id' => $creator->username,
                'decision' => 'approved',
                'delivery_status' => 'scheduled',
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        return ['campaign' => $campaign, 'logs' => $logs];
    }

    public function test_api_send_converts_scheduled_timezone_to_utc_and_sets_utc_validated_at(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 10, 0, 0, 'UTC'));
        try {
            // Schedule 2 hours ahead in Asia/Kolkata (+05:30): 10:00 UTC + 2h = 12:00 UTC = 17:30 IST
            $istInput = Carbon::now('Asia/Kolkata')->addHours(2)->format('Y-m-d\TH:i');

            $res = $this->actingAsAppUser($this->admin)
                ->postJson('/api/campaign/send', [
                    'subject' => 'Timezone Scheduled Campaign',
                    'body' => '<p>Scheduled body</p>',
                    'sending_domain' => 'itbidauction.com',
                    'from_address' => 'contact@itbidauction.com',
                    'reply_to' => 'support@itbidauctions.com',
                    'recipient_emails' => ['buyer1@example.com'],
                    'scheduled_at' => $istInput,
                    'scheduled_timezone' => 'Asia/Kolkata',
                ]);

            $res->assertStatus(200)
                ->assertJson([
                    'success' => true,
                    'status' => 'scheduled',
                ]);

            $campaign = Campaign::findOrFail($res->json('campaign_id'));
            $this->assertSame('2026-12-12 12:00:00', $campaign->scheduled_at->format('Y-m-d H:i:s'));

            $log = RecipientLog::where('campaign_id', $campaign->id)->firstOrFail();
            $this->assertSame('scheduled', $log->delivery_status);
            $this->assertSame('2026-12-12 10:00:00', $log->validated_at->format('Y-m-d H:i:s'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_detail_api_exposes_schedule_info_for_future_campaign_and_promotes_when_due(): void
    {
        $future = $this->createScheduledCampaign(Carbon::now()->addMinutes(45), count: 2);
        $futureId = $future['campaign']->id;

        // Future scheduled campaign stays 'scheduled' and reports remaining schedule telemetry
        $futureRes = $this->actingAsAppUser($this->admin)->getJson("/api/campaign/{$futureId}");
        $futureRes->assertStatus(200)
            ->assertJsonPath('campaign.status', 'scheduled')
            ->assertJsonPath('schedule_info.is_scheduled', true)
            ->assertJsonPath('schedule_info.is_due', false)
            ->assertJsonPath('schedule_info.scheduled_pending', 2)
            ->assertJsonPath('schedule_info.remaining_queued', 0);
        $this->assertGreaterThan(0, $futureRes->json('schedule_info.seconds_until_due'));
        $this->assertNotEmpty($futureRes->json('campaign.scheduled_at_iso'));

        // Due scheduled campaign automatically promotes to 'queued' on apiDetail
        $due = $this->createScheduledCampaign(Carbon::now()->subMinutes(5), count: 2);
        $dueId = $due['campaign']->id;

        $dueRes = $this->actingAsAppUser($this->admin)->getJson("/api/campaign/{$dueId}");
        $dueRes->assertStatus(200)
            ->assertJsonPath('campaign.status', 'queued')
            ->assertJsonPath('schedule_info.remaining_queued', 2);

        foreach ($due['logs'] as $log) {
            $log->refresh();
            $this->assertSame('queued', $log->delivery_status);
        }
    }

    public function test_due_scheduled_campaign_auto_executes_via_process_queued_and_artisan_commands(): void
    {
        $this->fakePabblySuccess();

        // 1. Due scheduled campaign via UI/API auto trigger
        $dueUi = $this->createScheduledCampaign(Carbon::now()->subMinutes(3), count: 2);
        $autoRes = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$dueUi['campaign']->id}/process-queued", [
                'batch_size' => 3,
                'trigger' => 'auto',
                'runner_id' => 'sched-tab-1',
            ]);
        $autoRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 2,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
            ]);

        // 2. Due scheduled campaign via email:process-campaign --dry-run and live execution
        $dueCli = $this->createScheduledCampaign(Carbon::now()->subMinutes(10), count: 2);
        $this->assertSame(2, app(CampaignProcessingService::class)->countRemainingQueued($dueCli['campaign']->id));

        $this->artisan('email:process-campaign', [
            '--campaign' => $dueCli['campaign']->id,
            '--dry-run' => true,
        ])->assertExitCode(0);

        // Dry-run must leave DB untouched
        $dueCli['campaign']->refresh();
        $this->assertSame('scheduled', $dueCli['campaign']->status);

        $this->artisan('email:process-campaign', [
            '--campaign' => $dueCli['campaign']->id,
        ])->assertExitCode(0);

        $dueCli['campaign']->refresh();
        $this->assertSame('completed', $dueCli['campaign']->status);

        // 3. Due scheduled campaign via scheduler queue command records cron health
        $dueCron = $this->createScheduledCampaign(Carbon::now()->subMinutes(2), count: 1);
        $this->artisan('email:process-queue')->assertExitCode(0);
        $dueCron['campaign']->refresh();
        $this->assertSame('completed', $dueCron['campaign']->status);
        $this->assertTrue(app(CampaignProcessingService::class)->getCronHealthStatus()['cron_active']);
    }

    public function test_web_due_queue_pump_promotes_and_dispatches_due_scheduled_without_touching_paused_or_future(): void
    {
        $this->fakePabblySuccess();

        $due = $this->createScheduledCampaign(Carbon::now()->subMinutes(5), count: 2);
        $future = $this->createScheduledCampaign(Carbon::now()->addHours(2), count: 2);
        $paused = $this->createScheduledCampaign(Carbon::now()->subMinutes(5), count: 2);
        app(CampaignProcessingService::class)->pauseCampaignQueue($paused['campaign']->id, $this->admin->id);

        $res = $this->actingAsAppUser($this->admin)
            ->postJson('/api/campaigns/process-due', [
                'exclude_campaign_id' => $paused['campaign']->id,
            ]);

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'campaign_id' => $due['campaign']->id,
                'processed' => 2,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
            ]);

        // Future campaign remains untouched
        $future['campaign']->refresh();
        $this->assertSame('scheduled', $future['campaign']->status);

        // Paused campaign was excluded and has not sent
        foreach ($paused['logs'] as $log) {
            $log->refresh();
            $this->assertNull($log->sent_at);
        }
    }

    public function test_approving_campaign_after_past_scheduled_time_queues_instead_of_scheduling(): void
    {
        $manager = User::factory()->create(['role' => 'manager', 'username' => 'mgr_sched']);
        $lm = User::factory()->create(['role' => 'line_manager', 'username' => 'lm_sched', 'manager_id' => $manager->id]);

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'user_id' => $lm->id,
            'subject' => 'Late Approved Scheduled Campaign',
            'body' => '<p>Body</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauctions.com',
            'status' => 'pending_manager',
            'current_approver_id' => $manager->id,
            'manager_user_id' => $manager->id,
            'scheduled_at' => Carbon::now()->subMinutes(15),
            'total_requested' => 1,
            'total_approved' => 1,
            'total_blocked' => 0,
        ]);

        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'late@example.com',
            'salesforce_record_id' => 'RAW_late_1',
            'salesforce_object' => 'Raw',
            'record_owner_id' => $lm->username,
            'decision' => 'approved',
            'delivery_status' => 'pending_manager',
            'tracking_token' => (string) Str::uuid(),
        ]);

        $result = app(CampaignApprovalService::class)->approve($campaign, $manager, 'Approved late');
        $this->assertTrue($result['success']);
        $this->assertSame('queued', $result['new_status']);
    }
}
