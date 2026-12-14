<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMember;
use App\Models\GlobalSuppression;
use App\Models\RecipientLog;
use App\Models\User;
use App\Services\CampaignProcessingService;
use App\Services\PabblyRateLimiterService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutoExecuteCampaignQueueTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('username', 'admin')->first()
            ?: User::factory()->create(['role' => 'admin']);

        Config::set('pabbly.api_key', 'pem_auto_queue_test_key');
        Config::set('pabbly.rate_limit_enabled', true);
        Config::set('pabbly.dispatch_interval_seconds', 0);
        Config::set('pabbly.force_pabbly_in_testing', true);

        app(PabblyRateLimiterService::class)->clearState('pem_auto_queue_test_key');
    }

    /**
     * @return array{campaign: Campaign, queued: RecipientLog[], sent: RecipientLog[]}
     */
    protected function createCampaignFixture(
        string $status = 'sending',
        int $queuedCount = 3,
        int $alreadySentCount = 1,
        ?User $owner = null,
        ?Carbon $scheduledAt = null
    ): array {
        $creator = $owner ?: $this->admin;

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'user_id' => $creator->id,
            'subject' => 'Auto Queue Test ' . Str::random(6),
            'body' => '<p>Hello {{Email}}</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'status' => $status,
            'total_requested' => $queuedCount + $alreadySentCount,
            'total_approved' => $queuedCount + $alreadySentCount,
            'total_blocked' => 0,
            'approved_by' => $this->admin->id,
            'approval_at' => Carbon::now(),
            'scheduled_at' => $scheduledAt,
        ]);

        $sent = [];
        for ($i = 1; $i <= $alreadySentCount; $i++) {
            $email = "sent{$i}_" . Str::lower(Str::random(4)) . '@example.com';
            $member = CampaignMember::create([
                'campaign_id' => $campaign->id,
                'record_type' => 'Contact',
                'salesforce_record_id' => 'RAW_' . substr(md5($email), 0, 15),
                'email' => $email,
                'name' => $email,
                'status' => 'sent',
            ]);
            $sent[] = RecipientLog::create([
                'campaign_id' => $campaign->id,
                'campaign_member_id' => $member->id,
                'email' => $email,
                'salesforce_record_id' => $member->salesforce_record_id,
                'salesforce_object' => 'Raw',
                'record_owner_id' => $creator->username,
                'decision' => 'approved',
                'delivery_status' => 'sent',
                'provider_message_id' => 'existing_msg_' . $i,
                'sent_at' => Carbon::now()->subMinutes(10),
                'validated_at' => Carbon::now()->subMinutes(10),
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        $queued = [];
        for ($i = 1; $i <= $queuedCount; $i++) {
            $email = "queued{$i}_" . Str::lower(Str::random(4)) . '@example.com';
            $member = CampaignMember::create([
                'campaign_id' => $campaign->id,
                'record_type' => 'Contact',
                'salesforce_record_id' => 'RAW_' . substr(md5($email), 0, 15),
                'email' => $email,
                'name' => $email,
                'status' => 'queued',
            ]);
            $queued[] = RecipientLog::create([
                'campaign_id' => $campaign->id,
                'campaign_member_id' => $member->id,
                'email' => $email,
                'salesforce_record_id' => $member->salesforce_record_id,
                'salesforce_object' => 'Raw',
                'record_owner_id' => $creator->username,
                'decision' => 'approved',
                'delivery_status' => 'queued',
                'provider_message_id' => null,
                'sent_at' => null,
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        return [
            'campaign' => $campaign,
            'queued' => $queued,
            'sent' => $sent,
        ];
    }

    protected function actingAsAppUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'user_id' => $user->id,
            'username' => $user->username,
            'role' => $user->effectiveRoleSlug(),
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
                    'data' => ['_id' => 'pabbly_auto_' . $seq],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);
    }

    public function test_detail_page_includes_auto_runner_and_respects_user_execution_permission(): void
    {
        $fixture = $this->createCampaignFixture('sending', queuedCount: 2, alreadySentCount: 0);

        $authorizedHtml = $this->actingAsAppUser($this->admin)
            ->get("/campaign/{$fixture['campaign']->id}");
        $authorizedHtml->assertStatus(200)
            ->assertSee('maybeAutoStartQueueRunner')
            ->assertSee('requestPauseQueueRunner')
            ->assertSee('const canProcessQueued = true;', false);

        // User with report viewing permission only (no send/create/approve execution permission)
        $viewer = User::factory()->create([
            'username' => 'report_viewer_' . Str::lower(Str::random(4)),
            'role' => 'user',
            'manager_id' => $this->admin->id,
        ]);
        $viewer->syncRoles([]);
        $viewer->givePermissionTo('campaign.reports');

        $viewerCampaign = $this->createCampaignFixture('sending', queuedCount: 2, alreadySentCount: 0, owner: $viewer);

        $viewerHtml = $this->actingAsAppUser($viewer)
            ->get("/campaign/{$viewerCampaign['campaign']->id}");
        $viewerHtml->assertStatus(200)
            ->assertSee('const canProcessQueued = false;', false);

        // Server also blocks unauthorized direct execution, pause, and release calls
        $this->actingAsAppUser($viewer)
            ->postJson("/api/campaign/{$viewerCampaign['campaign']->id}/process-queued", ['trigger' => 'auto'])
            ->assertStatus(403);

        $this->actingAsAppUser($viewer)
            ->postJson("/api/campaign/{$viewerCampaign['campaign']->id}/queue-runner/pause")
            ->assertStatus(403);

        $this->actingAsAppUser($viewer)
            ->postJson("/api/campaign/{$viewerCampaign['campaign']->id}/queue-runner/release", ['runner_id' => 'tab-1'])
            ->assertStatus(403);
    }

    public function test_auto_trigger_dispatches_eligible_campaign_and_preserves_rate_limit_cooldown(): void
    {
        $this->fakePabblySuccess();
        $fixture = $this->createCampaignFixture('sending', queuedCount: 4, alreadySentCount: 1);
        $campaignId = $fixture['campaign']->id;

        // Detail API returns inactive, unpaused queue runner state
        $detailRes = $this->actingAsAppUser($this->admin)
            ->getJson("/api/campaign/{$campaignId}");
        $detailRes->assertStatus(200)
            ->assertJsonPath('queue_runner.active', false)
            ->assertJsonPath('queue_runner.paused', false);

        // Auto trigger with force=true attempted in payload must still NOT bypass active cooldown
        app(PabblyRateLimiterService::class)->setCooldown('pem_auto_queue_test_key', 30, 'Active cooldown');
        $cooldownRes = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'force' => true,
                'trigger' => 'auto',
                'runner_id' => 'tab-1',
            ]);
        $cooldownRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 0,
                'remaining_queued' => 4,
            ]);
        $this->assertGreaterThan(0, $cooldownRes->json('cooldown_seconds'));
        Http::assertNothingSent();

        // Once cooldown clears, auto trigger dispatches batch 1 (3 emails) and keeps 1 remaining
        app(PabblyRateLimiterService::class)->clearState('pem_auto_queue_test_key');
        $batch1 = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'force' => false,
                'trigger' => 'auto',
                'runner_id' => 'tab-1',
            ]);
        $batch1->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 3,
                'remaining_queued' => 1,
                'campaign_status' => 'sending',
                'already_running' => false,
            ]);

        // Continuation batch dispatches remaining 1 email and marks campaign completed
        $batch2 = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'force' => false,
                'trigger' => 'continue',
                'runner_id' => 'tab-1',
            ]);
        $batch2->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 1,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
                'already_running' => false,
            ]);

        // Previously sent email remained untouched; all 4 queued emails sent exactly once
        $fixture['sent'][0]->refresh();
        $this->assertSame('existing_msg_1', $fixture['sent'][0]->provider_message_id);
        foreach ($fixture['queued'] as $qLog) {
            $qLog->refresh();
            $this->assertSame('sent', $qLog->delivery_status);
            $this->assertNotNull($qLog->sent_at);
        }
        Http::assertSentCount(8); // 4 Pabbly campaigns + 4 send-to-individual calls
    }

    public function test_concurrent_tabs_and_users_cannot_duplicate_dispatch_or_run_conflicting_runners(): void
    {
        $this->fakePabblySuccess();
        $creator = User::where('username', 'user')->first();
        $fixture = $this->createCampaignFixture('sending', queuedCount: 4, alreadySentCount: 0, owner: $creator);
        $campaignId = $fixture['campaign']->id;

        // Tab 1 (creator) runs first batch and holds runner lease for tab-1
        $tab1Res = $this->actingAsAppUser($creator)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 2,
                'trigger' => 'auto',
                'runner_id' => 'tab-1-uuid',
            ]);
        $tab1Res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 2,
                'remaining_queued' => 2,
                'already_running' => false,
            ]);

        // Detail API viewed by another authorized user (admin) reports active runner lease
        $adminDetail = $this->actingAsAppUser($this->admin)
            ->getJson("/api/campaign/{$campaignId}");
        $adminDetail->assertStatus(200)
            ->assertJsonPath('queue_runner.active', true)
            ->assertJsonPath('queue_runner.lease_active', true)
            ->assertJsonPath('queue_runner.runner_id', 'tab-1-uuid');

        // Tab 2 (different browser tab / different user) attempting to start gets already_running and sends nothing
        $tab2Res = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'trigger' => 'auto',
                'runner_id' => 'tab-2-uuid',
            ]);
        $tab2Res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'already_running' => true,
                'processed' => 0,
                'remaining_queued' => 2,
            ]);

        // Unrelated lease release by Tab 2 must NOT release Tab 1's lease
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/queue-runner/release", ['runner_id' => 'tab-2-uuid'])
            ->assertStatus(200)
            ->assertJson(['released' => false]);

        // Active server-side campaign lock (e.g. CLI cron processing) also blocks concurrent API execution
        $campaignLock = Cache::lock("pabbly:campaign_lock:{$campaignId}", 60);
        $this->assertTrue($campaignLock->get());
        try {
            $lockedRes = $this->actingAsAppUser($creator)
                ->postJson("/api/campaign/{$campaignId}/process-queued", [
                    'batch_size' => 2,
                    'trigger' => 'continue',
                    'runner_id' => 'tab-1-uuid',
                ]);
            $lockedRes->assertStatus(200)
                ->assertJson([
                    'success' => true,
                    'already_running' => true,
                    'processed' => 0,
                ]);
        } finally {
            $campaignLock->release();
        }

        // Only the 2 emails from Tab 1's first batch were sent
        Http::assertSentCount(4);
    }

    public function test_ineligible_campaigns_never_auto_execute(): void
    {
        $this->fakePabblySuccess();

        // 1. Completed campaign (even if a stale queued row existed)
        $completed = $this->createCampaignFixture('completed', queuedCount: 1, alreadySentCount: 1);
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$completed['campaign']->id}/process-queued", [
                'trigger' => 'auto',
                'runner_id' => 'r-comp',
            ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'skipped' => true,
                'reason' => 'ineligible_status',
                'processed' => 0,
            ]);

        // 2. Campaign without pending emails
        $empty = $this->createCampaignFixture('sending', queuedCount: 0, alreadySentCount: 2);
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$empty['campaign']->id}/process-queued", [
                'trigger' => 'auto',
                'runner_id' => 'r-empty',
            ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'skipped' => true,
                'reason' => 'no_pending_emails',
                'processed' => 0,
            ]);

        // 3. Unapproved / rejected / paused / cancelled / future scheduled campaigns
        foreach (['draft', 'pending_approval', 'pending_line_manager', 'pending_manager', 'rejected', 'paused', 'cancelled'] as $badStatus) {
            $bad = $this->createCampaignFixture($badStatus, queuedCount: 2, alreadySentCount: 0);
            $this->actingAsAppUser($this->admin)
                ->postJson("/api/campaign/{$bad['campaign']->id}/process-queued", [
                    'trigger' => 'auto',
                    'runner_id' => 'r-' . $badStatus,
                ])
                ->assertStatus(422);
        }

        $futureScheduled = $this->createCampaignFixture('scheduled', queuedCount: 2, alreadySentCount: 0, scheduledAt: Carbon::now()->addHour());
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$futureScheduled['campaign']->id}/process-queued", [
                'trigger' => 'auto',
                'runner_id' => 'r-sched',
            ])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_manual_pause_persists_across_refresh_polling_and_cron_and_manual_resume_continues(): void
    {
        $this->fakePabblySuccess();
        $fixture = $this->createCampaignFixture('sending', queuedCount: 3, alreadySentCount: 0);
        $campaignId = $fixture['campaign']->id;

        // Auto runner dispatches batch of 1
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 1,
                'trigger' => 'auto',
                'runner_id' => 'tab-1',
            ])
            ->assertStatus(200)
            ->assertJson(['processed' => 1, 'remaining_queued' => 2]);

        // User manually clicks "Pause Queue Runner"
        $pauseRes = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/queue-runner/pause", [
                'runner_id' => 'tab-1',
            ]);
        $pauseRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'paused' => true,
                'remaining_queued' => 2,
            ]);

        // Detail endpoint reports paused=true, active=false across page refresh / polling
        $this->actingAsAppUser($this->admin)
            ->getJson("/api/campaign/{$campaignId}")
            ->assertStatus(200)
            ->assertJsonPath('queue_runner.paused', true)
            ->assertJsonPath('queue_runner.active', false);

        // Simulated page refresh calling trigger=auto must NOT restart
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'trigger' => 'auto',
                'runner_id' => 'tab-1-refreshed',
            ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'skipped' => true,
                'paused' => true,
                'processed' => 0,
                'remaining_queued' => 2,
            ]);

        // In-flight loop continuation calling trigger=continue must also stop cleanly
        $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'trigger' => 'continue',
                'runner_id' => 'tab-1',
            ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'skipped' => true,
                'paused' => true,
                'processed' => 0,
            ]);

        // Background scheduler / processing service also respects manual pause
        $cronProcessed = app(CampaignProcessingService::class)->processQueuedEmails(campaignId: $campaignId);
        $this->assertSame(0, $cronProcessed);
        Http::assertSentCount(2); // Still only the 1 email from before pause

        // User manually clicks "Run Queued Emails" to resume (trigger=manual, resume=true)
        $resumeRes = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$campaignId}/process-queued", [
                'batch_size' => 3,
                'force' => true,
                'resume' => true,
                'trigger' => 'manual',
                'runner_id' => 'tab-1-refreshed',
            ]);
        $resumeRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 2,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
                'paused' => false,
            ]);

        Http::assertSentCount(6); // Total 3 emails sent (1 before pause + 2 after resume)
    }

    public function test_compliance_suppression_check_remains_enforced_during_auto_execution(): void
    {
        $this->fakePabblySuccess();
        $fixture = $this->createCampaignFixture('queued', queuedCount: 2, alreadySentCount: 0);

        // Suppress the first recipient after campaign creation (send-time compliance)
        GlobalSuppression::create([
            'email' => $fixture['queued'][0]->email,
            'reason' => 'Manual Suppression',
        ]);

        $res = $this->actingAsAppUser($this->admin)
            ->postJson("/api/campaign/{$fixture['campaign']->id}/process-queued", [
                'batch_size' => 3,
                'trigger' => 'auto',
                'runner_id' => 'tab-compliance',
            ]);

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 1,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
            ]);

        $fixture['queued'][0]->refresh();
        $fixture['queued'][1]->refresh();

        $this->assertSame('blocked', $fixture['queued'][0]->decision);
        $this->assertSame('GLOBAL_SUPPRESSION', $fixture['queued'][0]->decision_reason);
        $this->assertSame('blocked', $fixture['queued'][0]->delivery_status);
        $this->assertNull($fixture['queued'][0]->sent_at);

        $this->assertSame('sent', $fixture['queued'][1]->delivery_status);
        $this->assertNotNull($fixture['queued'][1]->sent_at);
        Http::assertSentCount(2); // Only the 1 eligible recipient was dispatched
    }
}
