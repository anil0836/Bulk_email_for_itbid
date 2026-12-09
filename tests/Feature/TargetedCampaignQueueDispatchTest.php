<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMember;
use App\Models\RecipientLog;
use App\Models\User;
use App\Services\CampaignProcessingService;
use App\Services\PabblyRateLimiterService;
use App\Services\PabblyService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TargetedCampaignQueueDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('username', 'admin')->first()
            ?: User::factory()->create(['role' => 'admin']);

        Config::set('pabbly.api_key', 'pem_targeted_test_key');
        Config::set('pabbly.rate_limit_enabled', true);
        Config::set('pabbly.dispatch_interval_seconds', 0);
        Config::set('pabbly.force_pabbly_in_testing', true);

        app(PabblyRateLimiterService::class)->clearState('pem_targeted_test_key');
    }

    /**
     * Helper to seed a campaign with mixed recipient statuses.
     *
     * @return array{campaign: Campaign, queued: RecipientLog[], sent: RecipientLog[], blocked: RecipientLog[]}
     */
    protected function createCampaignFixture(
        string $subject,
        string $status = 'sending',
        int $queuedCount = 3,
        int $alreadySentCount = 1,
        int $blockedCount = 0
    ): array {
        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'user_id' => $this->admin->id,
            'subject' => $subject,
            'body' => '<p>Hello {{Email}}, list your IT inventory today.</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauctions.com',
            'status' => $status,
            'total_requested' => $queuedCount + $alreadySentCount + $blockedCount,
            'total_approved' => $queuedCount + $alreadySentCount,
            'total_blocked' => $blockedCount,
            'approved_by' => $this->admin->id,
            'approval_at' => Carbon::now(),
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
                'record_owner_id' => 'admin',
                'decision' => 'approved',
                'delivery_status' => $i === 1 ? 'opened' : 'sent',
                'provider_message_id' => 'existing_pabbly_' . $i,
                'sent_at' => Carbon::now()->subMinutes(15),
                'validated_at' => Carbon::now()->subMinutes(15),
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
                'record_owner_id' => 'admin',
                'decision' => 'approved',
                'delivery_status' => 'queued',
                'provider_message_id' => null,
                'sent_at' => null,
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        $blocked = [];
        for ($i = 1; $i <= $blockedCount; $i++) {
            $email = "blocked{$i}_" . Str::lower(Str::random(4)) . '@example.com';
            $member = CampaignMember::create([
                'campaign_id' => $campaign->id,
                'record_type' => 'Contact',
                'salesforce_record_id' => 'RAW_' . substr(md5($email), 0, 15),
                'email' => $email,
                'name' => $email,
                'status' => 'blocked',
            ]);
            $blocked[] = RecipientLog::create([
                'campaign_id' => $campaign->id,
                'campaign_member_id' => $member->id,
                'email' => $email,
                'salesforce_record_id' => $member->salesforce_record_id,
                'salesforce_object' => 'Raw',
                'record_owner_id' => 'admin',
                'decision' => 'blocked',
                'decision_reason' => 'GLOBAL_SUPPRESSION',
                'delivery_status' => 'blocked',
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        return [
            'campaign' => $campaign,
            'queued' => $queued,
            'sent' => $sent,
            'blocked' => $blocked,
        ];
    }

    public function test_pabbly_service_recovers_from_repeated_unique_campaign_name_collisions(): void
    {
        $capturedNames = [];
        $attemptCounter = 0;

        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function ($request) use (&$capturedNames, &$attemptCounter) {
                $attemptCounter++;
                $capturedNames[] = $request['campaignDetails']['campaignName'] ?? '';
                if ($attemptCounter <= 3) {
                    return Http::response([
                        'status' => 'error',
                        'message' => 'Campaign name must be unique within the business',
                    ], 400);
                }
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_recovered_004'],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        $pabbly = app(PabblyService::class);
        $result = $pabbly->sendEmail(
            'buyer@example.com',
            'Buyer',
            'List Your IT Inventory- Connect with Verified IT Buyers',
            '<p>Body</p>'
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('pabbly_recovered_004', $result['pabbly_campaign_id']);
        $this->assertCount(4, $capturedNames);
        $this->assertMatchesRegularExpression('/\[r4-[a-f0-9]+\]$/', $capturedNames[3]);
    }

    public function test_pabbly_service_exact_campaign_name_mode_preserves_unique_suffix_and_subject(): void
    {
        $capturedPayload = null;

        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function ($request) use (&$capturedPayload) {
                $capturedPayload = $request->data();
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_exact_123'],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        $pabbly = app(PabblyService::class);
        $subject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $uniqueName = $pabbly->buildGuaranteedUniqueCampaignName($subject, 412);

        $result = $pabbly->sendEmail(
            'buyer@example.com',
            'Buyer',
            $subject,
            '<p>Body</p>',
            exactCampaignName: true,
            campaignName: $uniqueName
        );

        $this->assertTrue($result['success']);
        $this->assertSame($uniqueName, $capturedPayload['campaignDetails']['campaignName']);
        $this->assertSame($subject, $capturedPayload['campaignDetails']['subject']);
        $this->assertStringContainsString('[412-', $uniqueName);
    }

    public function test_targeted_processing_runs_only_existing_queued_emails_for_target_campaign_with_unique_names(): void
    {
        $targetSubject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $targetFixture = $this->createCampaignFixture($targetSubject, 'sending', queuedCount: 3, alreadySentCount: 2, blockedCount: 1);
        $otherFixture = $this->createCampaignFixture('Unrelated Campaign', 'queued', queuedCount: 2, alreadySentCount: 0);

        $createdCampaignNames = [];
        $dispatchedEmails = [];
        $seq = 0;

        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function ($request) use (&$createdCampaignNames, &$seq, $targetSubject) {
                $seq++;
                $details = $request['campaignDetails'] ?? [];
                $createdCampaignNames[] = $details['campaignName'] ?? '';
                $this->assertSame($targetSubject, $details['subject'] ?? '');
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_target_' . $seq],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => function ($request) use (&$dispatchedEmails) {
                $emails = $request['emails'] ?? [];
                $dispatchedEmails = array_merge($dispatchedEmails, $emails);
                return Http::response([
                    'status' => 'success',
                    'data' => ['queued' => count($emails)],
                ], 200);
            },
        ]);

        $processingService = app(CampaignProcessingService::class);
        $processed = $processingService->processQueuedEmails(
            campaignSubject: $targetSubject,
            useUniqueCampaignName: true
        );

        $this->assertSame(3, $processed);
        $this->assertCount(3, $dispatchedEmails);
        $this->assertCount(3, array_unique($createdCampaignNames));

        foreach ($createdCampaignNames as $name) {
            $this->assertStringStartsWith($targetSubject . ' [', $name);
        }

        // Verify previously sent/opened rows were untouched
        foreach ($targetFixture['sent'] as $idx => $sentLog) {
            $sentLog->refresh();
            $this->assertSame('existing_pabbly_' . ($idx + 1), $sentLog->provider_message_id);
        }

        // Verify target queued rows are all sent
        foreach ($targetFixture['queued'] as $qLog) {
            $qLog->refresh();
            $this->assertSame('sent', $qLog->delivery_status);
            $this->assertNotNull($qLog->sent_at);
            $this->assertStringStartsWith('pabbly_target_', (string) $qLog->provider_message_id);
        }

        $targetFixture['campaign']->refresh();
        $this->assertSame('completed', $targetFixture['campaign']->status);

        // Verify unrelated campaign and its queued recipients were NOT touched
        $otherFixture['campaign']->refresh();
        $this->assertSame('queued', $otherFixture['campaign']->status);
        foreach ($otherFixture['queued'] as $otherLog) {
            $otherLog->refresh();
            $this->assertSame('queued', $otherLog->delivery_status);
            $this->assertNull($otherLog->sent_at);
        }
    }

    public function test_artisan_command_dry_run_and_execute_for_specific_campaign(): void
    {
        $targetSubject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $targetFixture = $this->createCampaignFixture($targetSubject, 'sending', queuedCount: 2, alreadySentCount: 1);
        $otherFixture = $this->createCampaignFixture('Other Queued Campaign', 'queued', queuedCount: 2, alreadySentCount: 0);

        $counter = 0;
        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function () use (&$counter) {
                $counter++;
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_cmd_' . $counter],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        // 1. Dry-run must not send anything
        $this->artisan('email:process-campaign', [
            '--subject' => $targetSubject,
            '--dry-run' => true,
        ])->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame(2, app(CampaignProcessingService::class)->countRemainingQueued($targetFixture['campaign']->id));

        // 2. Live execution processes ONLY target campaign's 2 queued recipients
        $this->artisan('email:process-campaign', [
            '--subject' => $targetSubject,
        ])->assertExitCode(0);

        Http::assertSentCount(4); // 2 campaigns + 2 sends
        $targetFixture['campaign']->refresh();
        $this->assertSame('completed', $targetFixture['campaign']->status);
        $this->assertSame(0, app(CampaignProcessingService::class)->countRemainingQueued($targetFixture['campaign']->id));

        // Unrelated campaign remains queued
        $otherFixture['campaign']->refresh();
        $this->assertSame('queued', $otherFixture['campaign']->status);
        $this->assertSame(2, app(CampaignProcessingService::class)->countRemainingQueued($otherFixture['campaign']->id));
    }

    public function test_artisan_command_refuses_ambiguous_subject_and_allows_explicit_campaign_id(): void
    {
        $subject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $first = $this->createCampaignFixture($subject, 'sending', queuedCount: 2, alreadySentCount: 0);
        $second = $this->createCampaignFixture($subject, 'sending', queuedCount: 2, alreadySentCount: 0);

        $counter = 0;
        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function () use (&$counter) {
                $counter++;
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_amb_' . $counter],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        // Ambiguous subject without --campaign must abort safely
        $this->artisan('email:process-campaign', [
            '--subject' => $subject,
        ])->assertExitCode(1);

        Http::assertNothingSent();

        // Explicit --campaign UUID runs ONLY the first campaign
        $this->artisan('email:process-campaign', [
            '--campaign' => $first['campaign']->id,
        ])->assertExitCode(0);

        Http::assertSentCount(4);
        $first['campaign']->refresh();
        $second['campaign']->refresh();
        $this->assertSame('completed', $first['campaign']->status);
        $this->assertSame('sending', $second['campaign']->status);
        $this->assertSame(2, app(CampaignProcessingService::class)->countRemainingQueued($second['campaign']->id));
    }

    public function test_api_process_queued_enforces_auth_scoping_and_processes_single_campaign_batches(): void
    {
        $subject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $target = $this->createCampaignFixture($subject, 'sending', queuedCount: 3, alreadySentCount: 1);
        $other = $this->createCampaignFixture('Other Campaign', 'queued', queuedCount: 1, alreadySentCount: 0);
        $pending = $this->createCampaignFixture('Unapproved Campaign', 'pending_approval', queuedCount: 1, alreadySentCount: 0);

        $counter = 0;
        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function () use (&$counter) {
                $counter++;
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_api_' . $counter],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        // Unauthenticated -> 401
        $this->postJson("/api/campaign/{$target['campaign']->id}/process-queued")
            ->assertStatus(401);

        // User without required permission -> 403
        $restrictedUser = User::factory()->create([
            'username' => 'restricted_' . Str::lower(Str::random(5)),
            'role' => 'user',
            'manager_id' => $this->admin->id,
        ]);
        $this->actingAs($restrictedUser)
            ->withSession(['user_id' => $restrictedUser->id, 'username' => $restrictedUser->username, 'role' => 'user'])
            ->postJson("/api/campaign/{$target['campaign']->id}/process-queued")
            ->assertStatus(403);

        // User with bulk-mail.send who does not own the campaign -> 403
        $otherSender = User::factory()->create([
            'username' => 'othersender_' . Str::lower(Str::random(5)),
            'role' => 'user',
            'manager_id' => $this->admin->id,
        ]);
        $otherSender->givePermissionTo('bulk-mail.send');
        $this->actingAs($otherSender)
            ->withSession(['user_id' => $otherSender->id, 'username' => $otherSender->username, 'role' => 'user'])
            ->postJson("/api/campaign/{$target['campaign']->id}/process-queued")
            ->assertStatus(403);

        // Pending approval -> 422
        $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->postJson("/api/campaign/{$pending['campaign']->id}/process-queued")
            ->assertStatus(422);

        // Batch 1 (2 of 3 queued)
        $res1 = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->postJson("/api/campaign/{$target['campaign']->id}/process-queued", ['batch_size' => 2]);

        $res1->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 2,
                'remaining_queued' => 1,
                'campaign_status' => 'sending',
            ]);

        // Batch 2 (remaining 1 of 3 queued)
        $res2 = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->postJson("/api/campaign/{$target['campaign']->id}/process-queued", ['batch_size' => 2]);

        $res2->assertStatus(200)
            ->assertJson([
                'success' => true,
                'processed' => 1,
                'remaining_queued' => 0,
                'campaign_status' => 'completed',
            ]);

        // Unrelated campaign still untouched
        $other['campaign']->refresh();
        $this->assertSame('queued', $other['campaign']->status);
        $this->assertSame(1, app(CampaignProcessingService::class)->countRemainingQueued($other['campaign']->id));

        // Campaign detail view includes the live batch queue runner UI controls
        $detailPage = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->get("/campaign/{$target['campaign']->id}");
        $detailPage->assertStatus(200)
            ->assertSee('btn-process-queued')
            ->assertSee('toggleQueuedBatchRunner');
    }

    public function test_force_mode_clears_cooldown_and_future_retry_delays_to_dispatch_held_campaign(): void
    {
        $subject = 'List Your IT Inventory- Connect with Verified IT Buyers';
        $held = $this->createCampaignFixture($subject, 'sending', queuedCount: 2, alreadySentCount: 1);

        // Simulate held state: global cooldown active + future next_retry_at on queued recipients
        app(PabblyRateLimiterService::class)->setCooldown('pem_targeted_test_key', 600, 'Simulated stall');
        foreach ($held['queued'] as $qLog) {
            $qLog->update([
                'retry_count' => 1,
                'next_retry_at' => Carbon::now()->addMinutes(10),
                'error_message' => 'Rate limit hit (HTTP 429).',
            ]);
        }

        $counter = 0;
        Http::fake([
            'https://emails.pabbly.com/api/v2/campaigns' => function () use (&$counter) {
                $counter++;
                return Http::response([
                    'status' => 'success',
                    'data' => ['_id' => 'pabbly_force_' . $counter],
                ], 200);
            },
            'https://emails.pabbly.com/api/v2/campaigns/send-to-individual' => Http::response([
                'status' => 'success',
                'data' => ['queued' => 1],
            ], 200),
        ]);

        // Without force, cooldown prevents dispatch
        $blockedRes = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->postJson("/api/campaign/{$held['campaign']->id}/process-queued", ['batch_size' => 1, 'force' => false]);
        $blockedRes->assertStatus(200)->assertJson(['processed' => 0, 'remaining_queued' => 2]);

        // With force=true, batch 1 dispatches immediately
        $forceApiRes = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'username' => $this->admin->username, 'role' => 'admin'])
            ->postJson("/api/campaign/{$held['campaign']->id}/process-queued", ['batch_size' => 1, 'force' => true]);
        $forceApiRes->assertStatus(200)->assertJson(['processed' => 1, 'remaining_queued' => 1]);

        // Re-apply cooldown/delay on remaining recipient and verify Artisan --force clears & finishes it
        app(PabblyRateLimiterService::class)->setCooldown('pem_targeted_test_key', 600, 'Simulated stall 2');
        $held['queued'][1]->refresh();
        $held['queued'][1]->update(['next_retry_at' => Carbon::now()->addMinutes(10)]);

        $this->artisan('email:process-campaign', [
            '--campaign' => $held['campaign']->id,
            '--force' => true,
        ])->assertExitCode(0);

        $held['campaign']->refresh();
        $this->assertSame('completed', $held['campaign']->status);
        $this->assertSame(0, app(CampaignProcessingService::class)->countRemainingQueued($held['campaign']->id));
    }
}
