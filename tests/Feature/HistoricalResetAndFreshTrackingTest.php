<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignApproval;
use App\Models\CampaignMember;
use App\Models\CampaignTemplate;
use App\Models\EmailAttachment;
use App\Models\GlobalSuppression;
use App\Models\InboundReply;
use App\Models\RecipientClick;
use App\Models\RecipientLog;
use App\Models\RecipientOpen;
use App\Models\SalesforceLead;
use App\Models\SendingDomain;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSignature;
use App\Services\CampaignProcessingService;
use App\Services\ReportingResetService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class HistoricalResetAndFreshTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected string $webhookToken = 'test-reset-webhook-token';
    protected string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->stateFile = storage_path('framework/testing_reporting_reset_' . Str::random(8) . '.json');
        Config::set('reporting.state_file', $this->stateFile);
        Config::set('reporting.reset_at_utc', null);
        Config::set('reporting.reset_at_ist', null);
        Config::set('pabbly.webhook_token', $this->webhookToken);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->stateFile)) {
            File::delete($this->stateFile);
        }

        parent::tearDown();
    }

    public function test_dry_run_and_transactional_reset_clear_history_while_preserving_core_business_data(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $template = CampaignTemplate::create([
            'name' => 'Preserved Template',
            'subject' => 'Saved Subject',
            'body' => '<p>Hello</p>',
            'user_id' => $admin->id,
        ]);

        $signature = UserSignature::create([
            'user_id' => $admin->id,
            'name' => 'Default Sig',
            'sign_off' => 'Best',
            'sender_name' => 'Admin',
        ]);

        $lead = SalesforceLead::create([
            'salesforce_id' => '00QPRESERVE0001',
            'first_name' => 'Keep',
            'last_name' => 'Lead',
            'name' => 'Keep Lead',
            'email' => 'keep.lead@example.com',
            'owner_id' => 'admin',
            'owner_verification_status' => 'verified',
        ]);

        // Pre-existing suppression and an unsubscribed log not yet in global_suppression
        GlobalSuppression::recordUnsubscribe('already.suppressed@example.com');

        // Historical executed campaign
        $histCampaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Old Executed Campaign',
            'body' => '<p>Old body</p>',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'reply_to' => 'support@b2bexportsllc.com',
            'user_id' => $admin->id,
            'template_id' => $template->id,
            'signature_id' => $signature->id,
            'total_requested' => 2,
            'total_approved' => 2,
            'status' => 'completed',
            'created_at' => Carbon::parse('2026-11-15 10:00:00', 'UTC'),
        ]);

        // Historical pending campaign + queued recipient log that must NOT run post-reset
        $pendingCampaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Old Pending Campaign',
            'body' => '<p>Pending body</p>',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'reply_to' => 'support@b2bexportsllc.com',
            'user_id' => $admin->id,
            'total_requested' => 1,
            'total_approved' => 1,
            'status' => 'queued',
            'created_at' => Carbon::parse('2026-11-20 10:00:00', 'UTC'),
        ]);

        // Saved campaign draft that must be preserved
        $draftCampaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Saved Draft Campaign',
            'body' => '<p>Draft body</p>',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'reply_to' => 'support@b2bexportsllc.com',
            'user_id' => $admin->id,
            'status' => 'draft',
        ]);

        $memberUnsub = CampaignMember::create([
            'campaign_id' => $histCampaign->id,
            'record_type' => 'Contact',
            'salesforce_record_id' => '003HIST01',
            'email' => 'hist.unsub@example.com',
            'status' => 'unsubscribed',
        ]);

        $logUnsub = RecipientLog::create([
            'campaign_id' => $histCampaign->id,
            'campaign_member_id' => $memberUnsub->id,
            'email' => 'hist.unsub@example.com',
            'salesforce_record_id' => '003HIST01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'unsubscribed',
            'provider_message_id' => 'hist-msg-unsub',
            'country' => 'United States',
            'region' => 'Texas',
            'city' => 'Austin',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-11-15 10:05:00', 'UTC'),
        ]);

        $logOpen = RecipientLog::create([
            'campaign_id' => $histCampaign->id,
            'email' => 'hist.open@example.com',
            'salesforce_record_id' => '003HIST02',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'opened',
            'provider_message_id' => 'hist-msg-open',
            'country' => 'India',
            'region' => 'Karnataka',
            'city' => 'Bengaluru',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-11-15 10:05:00', 'UTC'),
        ]);

        RecipientOpen::create([
            'recipient_log_id' => $logOpen->id,
            'opened_at' => Carbon::parse('2026-11-15 11:00:00', 'UTC'),
            'country' => 'India',
            'city' => 'Bengaluru',
        ]);

        RecipientClick::create([
            'recipient_log_id' => $logOpen->id,
            'clicked_at' => Carbon::parse('2026-11-15 11:02:00', 'UTC'),
            'url' => 'https://example.com/promo',
        ]);

        RecipientLog::create([
            'campaign_id' => $pendingCampaign->id,
            'email' => 'old.queued@example.com',
            'salesforce_record_id' => '003HIST_QUEUED',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'queued',
            'tracking_token' => (string) Str::uuid(),
        ]);

        CampaignApproval::create([
            'campaign_id' => $histCampaign->id,
            'approver_id' => $admin->id,
            'approver_role' => 'admin',
            'action' => 'approved',
            'previous_status' => 'pending_approval',
            'new_status' => 'completed',
        ]);

        EmailAttachment::create([
            'campaign_id' => $histCampaign->id,
            'uploaded_by' => $admin->id,
            'original_filename' => 'brochure.pdf',
            'storage_path' => 'email-attachments/test/brochure.pdf',
            'token' => Str::random(32),
            'token_hash' => hash('sha256', Str::random(32)),
        ]);

        InboundReply::create([
            'campaign_id' => $histCampaign->id,
            'recipient_email' => 'hist.open@example.com',
            'reply_subject' => 'Re: Old',
            'reply_body' => 'Old reply',
            'received_at' => Carbon::parse('2026-11-15 12:00:00', 'UTC'),
        ]);

        AuditLog::create(['user_id' => $admin->id, 'action' => 'Send Campaign', 'details' => 'Old campaign log']);
        AuditLog::create(['user_id' => $admin->id, 'action' => 'Login', 'details' => 'Admin login']);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'available_at' => time(),
            'created_at' => time(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Old failure',
        ]);

        $preCampaigns = Campaign::count();
        $preLogs = RecipientLog::count();
        $preOpens = RecipientOpen::count();

        // 1. Dry-run must NOT delete anything
        $this->artisan('email:reset-historical-data')->assertExitCode(0);
        $this->assertEquals($preCampaigns, Campaign::count());
        $this->assertEquals($preLogs, RecipientLog::count());
        $this->assertEquals($preOpens, RecipientOpen::count());
        $this->assertFileDoesNotExist($this->stateFile);

        // 2. Execute transactional reset anchored in Asia/Kolkata after historical & draft records were created
        $resetIst = Carbon::now('Asia/Kolkata')->addSeconds(5);
        $this->artisan('email:reset-historical-data', [
            '--execute' => true,
            '--force' => true,
            '--backup-verified' => true,
            '--reset-at' => $resetIst->format('Y-m-d H:i:s'),
        ])->assertExitCode(0);

        // Historical data removed, draft preserved
        $this->assertEquals(0, Campaign::where('status', '!=', 'draft')->count());
        $this->assertDatabaseHas('campaigns', ['id' => $draftCampaign->id, 'status' => 'draft']);
        $this->assertEquals(0, RecipientLog::count());
        $this->assertEquals(0, RecipientOpen::count());
        $this->assertEquals(0, RecipientClick::count());
        $this->assertEquals(0, CampaignMember::count());
        $this->assertEquals(0, CampaignApproval::count());
        $this->assertEquals(0, EmailAttachment::count());
        $this->assertEquals(0, InboundReply::count());
        $this->assertEquals(0, DB::table('jobs')->count());
        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(0, AuditLog::where('action', 'Send Campaign')->count());
        $this->assertEquals(1, AuditLog::where('action', 'Login')->count());

        // Essential business data preserved AND historical unsubscribes synced to global_suppression
        $this->assertGreaterThan(0, User::count());
        $this->assertGreaterThan(0, SendingDomain::count());
        $this->assertGreaterThan(0, Server::count());
        $this->assertDatabaseHas('campaign_templates', ['id' => $template->id]);
        $this->assertDatabaseHas('user_signatures', ['id' => $signature->id]);
        $this->assertDatabaseHas('salesforce_leads', ['salesforce_id' => $lead->salesforce_id]);
        $this->assertTrue(GlobalSuppression::isSuppressed('already.suppressed@example.com'));
        $this->assertTrue(GlobalSuppression::isSuppressed('hist.unsub@example.com'));

        // Reset timestamp saved in Asia/Kolkata and UTC
        $resetService = app(ReportingResetService::class);
        $state = $resetService->getResetState();
        $this->assertNotNull($state);
        $this->assertSame($resetIst->format('Y-m-d H:i:s T'), $state['reset_at_ist']);
        $this->assertSame($resetIst->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'), $state['reset_at_utc']);

        // Old pending job/campaign cannot dispatch
        $dispatched = app(CampaignProcessingService::class)->processQueuedEmails();
        $this->assertSame(0, $dispatched);

        // Dashboard stats and geo map are genuinely zero with zero division-by-zero
        $statsRes = $this->actingAs($admin)->getJson('/api/dashboard/stats');
        $statsRes->assertStatus(200);
        $stats = $statsRes->json();

        $this->assertSame(0, $stats['counters']['total_triggered']);
        $this->assertSame(0, $stats['counters']['total_sent']);
        $this->assertSame(0, $stats['counters']['delivered']);
        $this->assertSame(0, $stats['counters']['opened']);
        $this->assertSame(0, $stats['counters']['bounced']);
        $this->assertSame(0, $stats['counters']['undelivered']);
        $this->assertSame(0, $stats['counters']['spam_marked']);
        $this->assertSame(0, $stats['counters']['unsubscribed']);
        $this->assertEquals(0, $stats['counters']['open_rate']);
        $this->assertEquals(0, $stats['counters']['click_rate']);
        $this->assertEquals(0, $stats['counters']['unsubscribe_rate']);
        $this->assertSame([], $stats['geo_data']);
        $this->assertSame([], $stats['recent_campaigns']);

        // Team Campaigns page has zero executed/pending historical campaigns after reset
        $mgrRes = $this->actingAs($admin)->getJson('/api/manager/campaigns');
        $mgrRes->assertStatus(200);
        $this->assertSame(0, collect($mgrRes->json())->where('status', '!=', 'draft')->count());

        // Pre-reset unsubscribed email remains blocked by campaign validation
        $valRes = $this->actingAs($admin)
            ->withSession(['user_id' => $admin->id, 'username' => $admin->username, 'role' => 'admin'])
            ->postJson('/api/campaign/validate', [
                'recipient_emails' => ['hist.unsub@example.com', 'fresh.allowed@example.com'],
            ]);
        $valRes->assertStatus(200)
            ->assertJson([
                'total_selected' => 2,
                'total_approved' => 1,
                'total_blocked' => 1,
            ]);
    }

    public function test_fresh_post_reset_tracking_dedup_delayed_webhooks_and_filters(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $member = User::where('username', '!=', 'admin')->first() ?: $admin;

        // Execute clean reset first, then establish reporting reset timestamp 5 minutes before now in Asia/Kolkata
        $this->artisan('email:reset-historical-data', [
            '--execute' => true,
            '--force' => true,
            '--backup-verified' => true,
            '--reset-at' => Carbon::now('Asia/Kolkata')->subMinutes(5)->format('Y-m-d H:i:s'),
        ])->assertExitCode(0);
        $resetService = app(ReportingResetService::class);

        $todayIst = Carbon::now('Asia/Kolkata')->format('Y-m-d');

        // Create a fresh campaign AFTER reset timestamp
        $freshCampaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Fresh Launch Dec 1',
            'body' => '<p>Welcome</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'user_id' => $admin->id,
            'total_requested' => 2,
            'total_approved' => 2,
            'status' => 'completed',
        ]);

        $freshLog1 = RecipientLog::create([
            'campaign_id' => $freshCampaign->id,
            'email' => 'alice.new@example.com',
            'salesforce_record_id' => 'RAW_ALICE_01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => 'fresh-msg-1',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::now('UTC'),
        ]);

        $freshLog2 = RecipientLog::create([
            'campaign_id' => $freshCampaign->id,
            'email' => 'bob.new@example.com',
            'salesforce_record_id' => 'RAW_BOB_02',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => 'fresh-msg-2',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::now('UTC'),
        ]);

        // 1. Deliver + Duplicate Deliveries (must not inflate count or overwrite later states)
        $delivPayload = [
            'event_id' => 'evt-deliv-1',
            'event_type' => 'email_delivered',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'fresh-msg-1',
                'country' => 'United States',
                'region' => 'California',
                'city' => 'San Francisco',
            ],
        ];
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $delivPayload)->assertStatus(200);
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $delivPayload)
            ->assertStatus(200)
            ->assertJson(['duplicate' => true]);

        // 2. Open + Duplicate Opens (repeated event_id and rapid retry must create only 1 open row)
        $openPayload = [
            'event_id' => 'evt-open-1',
            'event_type' => 'email_opened',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'fresh-msg-1',
                'country' => 'United States',
                'city' => 'San Francisco',
            ],
        ];
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $openPayload)->assertStatus(200);
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $openPayload)->assertStatus(200);
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_opened',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'fresh-msg-1',
            ],
        ])->assertStatus(200);

        $this->assertEquals(1, RecipientOpen::where('recipient_log_id', $freshLog1->id)->count());

        // 3. Link click webhook + duplicate click webhook
        $clickPayload = [
            'event_id' => 'evt-click-1',
            'event_type' => 'link_clicked',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'fresh-msg-1',
                'url' => 'https://itbidauction.com/deals',
            ],
        ];
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $clickPayload)->assertStatus(200);
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $clickPayload)->assertStatus(200);
        $this->assertEquals(1, RecipientClick::where('recipient_log_id', $freshLog1->id)->count());

        // 4. Delayed historical delivery/open/unsubscribe/bounce MUST NOT recreate historical data or touch freshLog1/freshLog2
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_delivered',
            'timestamp' => '2026-11-25 10:00:00',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'old-deleted-msg-999',
                'country' => 'Germany',
                'city' => 'Berlin',
            ],
        ])->assertStatus(200)->assertJson(['ignored_historical' => true]);

        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_unsubscribed',
            'timestamp' => '2026-11-20 12:00:00',
            'data' => [
                'email' => 'alice.new@example.com',
                'message_id' => 'old-deleted-msg-999',
                'campaign_id' => 'old-deleted-campaign-999',
            ],
        ])->assertStatus(200)->assertJson(['historical_suppression_only' => true]);

        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_bounced',
            'timestamp' => '2026-11-20 12:00:00',
            'data' => [
                'email' => 'delayed.bounce@example.com',
                'message_id' => 'old-deleted-msg-888',
                'reason' => '550 User unknown',
            ],
        ])->assertStatus(200)->assertJson(['historical_suppression_only' => true]);

        $freshLog1->refresh();
        $this->assertSame('opened', $freshLog1->delivery_status); // unchanged by old historical event
        $this->assertSame(1, Campaign::count());
        $this->assertSame(2, RecipientLog::count());
        $this->assertTrue(GlobalSuppression::isSuppressed('alice.new@example.com'));
        $this->assertTrue(GlobalSuppression::isSuppressed('delayed.bounce@example.com'));

        // 5. Verify fresh dashboard stats & filter queries (Start Date, End Date, Team Member, Campaign Filter in Asia/Kolkata)
        $statsRes = $this->actingAs($admin)->getJson("/api/dashboard/stats?start_date={$todayIst}&end_date={$todayIst}&team_member_id={$admin->id}&campaign_id={$freshCampaign->id}");
        $statsRes->assertStatus(200);
        $stats = $statsRes->json();

        $this->assertSame(2, $stats['counters']['total_triggered']);
        $this->assertSame(2, $stats['counters']['total_sent']);
        $this->assertSame(2, $stats['counters']['delivered']);
        $this->assertSame(1, $stats['counters']['opened']);
        $this->assertSame(1, $stats['counters']['unique_clicks']);
        $this->assertEquals(50.0, $stats['counters']['open_rate']);
        $this->assertEquals(50.0, $stats['counters']['click_rate']);
        $this->assertCount(1, $stats['geo_data']);
        $this->assertSame('United States', $stats['geo_data'][0]['country']);

        // Future date filter yields clean zeros without NaN/division errors
        $emptyFilterRes = $this->actingAs($admin)->getJson('/api/dashboard/stats?start_date=2027-01-01&end_date=2027-01-02');
        $emptyFilterRes->assertStatus(200);
        $this->assertSame(0, $emptyFilterRes->json('counters.total_triggered'));
        $this->assertEquals(0, $emptyFilterRes->json('counters.open_rate'));

        // Different team member filter yields clean zeros
        if ($member->id !== $admin->id) {
            $otherMemberRes = $this->actingAs($admin)->getJson('/api/dashboard/stats?team_member_id=' . $member->id);
            $otherMemberRes->assertStatus(200);
            $this->assertSame(0, $otherMemberRes->json('counters.total_triggered'));
        }
    }
}
