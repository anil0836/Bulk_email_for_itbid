<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\GlobalSuppression;
use App\Models\RecipientLog;
use App\Models\User;
use App\Services\EmailSuppressionService;
use App\Services\PabblyService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PabblyBounceSyncAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected string $webhookToken = 'test-bounce-webhook-token';
    protected string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('username', 'admin')->firstOrFail();

        $this->stateFile = storage_path('framework/testing_bounce_reset_' . Str::random(8) . '.json');
        Config::set('reporting.state_file', $this->stateFile);
        Config::set('reporting.reset_at_utc', null);
        Config::set('reporting.reset_at_ist', null);
        Config::set('pabbly.api_key', 'test-pabbly-api-key-1234567890');
        Config::set('pabbly.base_url', 'https://emails.pabbly.com/api/v2');
        Config::set('pabbly.webhook_token', $this->webhookToken);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->stateFile)) {
            File::delete($this->stateFile);
        }
        parent::tearDown();
    }

    public function test_extract_campaign_bounce_info_handles_zero_total_bounced_field(): void
    {
        $service = app(PabblyService::class);

        $hardResp = [
            'data' => [
                'totalStats' => [
                    'sent' => 1, 'delivered' => 0, 'failed' => 0,
                    'bounced' => 0, 'hardBounced' => 1, 'softBounced' => 0,
                ],
                'bounceReasonStats' => [['reason' => 'bad-mailbox', 'count' => 1]],
                'updatedAt' => '2026-12-22T10:00:00.000Z',
            ],
        ];
        $hard = $service->extractCampaignBounceInfo($hardResp);
        $this->assertTrue($hard['is_bounced']);
        $this->assertSame('hard_bounce', $hard['bounce_type']);
        $this->assertSame(1, $hard['total_bounced']);
        $this->assertSame(1, $hard['hard_bounced']);
        $this->assertSame('bad-mailbox', $hard['reason']);

        $softResp = [
            'data' => [
                'totalStats' => [
                    'sent' => 1, 'delivered' => 0, 'failed' => 0,
                    'bounced' => 0, 'hardBounced' => 0, 'softBounced' => 1,
                ],
                'bounceReasonStats' => [['reason' => 'quota-issues', 'count' => 1]],
                'updatedAt' => '2026-12-22T10:05:00.000Z',
            ],
        ];
        $soft = $service->extractCampaignBounceInfo($softResp);
        $this->assertTrue($soft['is_bounced']);
        $this->assertSame('soft_bounce', $soft['bounce_type']);
        $this->assertSame(1, $soft['soft_bounced']);
        $this->assertSame('quota-issues', $soft['reason']);
    }

    public function test_api_sync_command_updates_hard_and_soft_bounces_and_dashboard(): void
    {
        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Bounce API Sync Campaign',
            'body' => '<p>Hello</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'user_id' => $this->admin->id,
            'total_requested' => 4,
            'total_approved' => 4,
            'status' => 'completed',
        ]);

        $hardPabblyId = '6b1c0a6f6f48cb750e79f71e';
        $softSubPabblyId = '6b1c0a206f48cb750e783041';
        $softCampOnlyPabblyId = '6b2a3cc956f2ad43e05ae979';

        $hardLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'hard.bounce@example.com',
            'salesforce_record_id' => 'RAW_HARD',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => $hardPabblyId,
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-12-22 08:00:00', 'UTC'),
        ]);

        $softLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'soft.bounce@example.com',
            'salesforce_record_id' => 'RAW_SOFT',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => $softSubPabblyId,
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-12-22 08:00:00', 'UTC'),
        ]);

        $campOnlySoftLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'quota.full@example.com',
            'salesforce_record_id' => 'RAW_QUOTA',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => $softCampOnlyPabblyId,
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-12-22 08:00:00', 'UTC'),
        ]);

        // Local API failure (no 24-hex Pabbly ID) must NOT be turned into a bounce even if email is bounced in Pabbly
        $localFailLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'local.fail@example.com',
            'salesforce_record_id' => 'RAW_FAIL',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'failed',
            'provider_message_id' => null,
            'error_message' => 'HTTP 400 Bad Request',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => null,
        ]);

        Http::fake([
            'https://emails.pabbly.com/api/v2/subscribers/stats' => Http::response([
                'success' => true,
                'data' => [
                    'statusAnalytics' => ['subscribed' => 10, 'unsubscribed' => 1, 'bounced' => 3, 'spam' => 0],
                ],
            ]),
            'https://emails.pabbly.com/api/v2/subscribers?status=bounced&page=1&limit=100' => Http::response([
                'success' => true,
                'data' => [
                    'subscribers' => [
                        [
                            '_id' => 'sub-1',
                            'email' => 'hard.bounce@example.com',
                            'status' => 'bounced',
                            'bounceType' => 'hard_bounce',
                            'isSuppressed' => true,
                            'updatedAt' => '2026-12-22T09:00:00.000Z',
                            'suppressionDetail' => ['reason' => 'bounced', 'type' => 'bounced', 'updatedAt' => '2026-12-22T09:00:00.000Z'],
                        ],
                        [
                            '_id' => 'sub-2',
                            'email' => 'local.fail@example.com',
                            'status' => 'bounced',
                            'bounceType' => 'hard_bounce',
                            'isSuppressed' => true,
                            'updatedAt' => '2026-12-22T09:00:00.000Z',
                        ],
                    ],
                    'pagination' => ['currentPage' => 1, 'itemsPerPage' => 100, 'totalItems' => 3, 'totalPages' => 2, 'hasNextPage' => true],
                ],
            ]),
            'https://emails.pabbly.com/api/v2/subscribers?status=bounced&page=2&limit=100' => Http::response([
                'success' => true,
                'data' => [
                    'subscribers' => [
                        [
                            '_id' => 'sub-3',
                            'email' => 'soft.bounce@example.com',
                            'status' => 'bounced',
                            'bounceType' => 'soft_bounce',
                            'isSuppressed' => true,
                            'updatedAt' => '2026-12-22T09:05:00.000Z',
                            'suppressionDetail' => ['reason' => 'bounced', 'type' => 'bounced', 'updatedAt' => '2026-12-22T09:05:00.000Z'],
                        ],
                    ],
                    'pagination' => ['currentPage' => 2, 'itemsPerPage' => 100, 'totalItems' => 3, 'totalPages' => 2, 'hasNextPage' => false],
                ],
            ]),
            "https://emails.pabbly.com/api/v2/campaigns/{$hardPabblyId}" => Http::response([
                'success' => true,
                'data' => [
                    'totalStats' => ['sent' => 1, 'delivered' => 0, 'failed' => 0, 'bounced' => 0, 'hardBounced' => 1, 'softBounced' => 0],
                    'bounceReasonStats' => [['reason' => 'bad-mailbox', 'count' => 1]],
                    'updatedAt' => '2026-12-22T09:01:00.000Z',
                ],
            ]),
            "https://emails.pabbly.com/api/v2/campaigns/{$softSubPabblyId}" => Http::response([
                'success' => true,
                'data' => [
                    'totalStats' => ['sent' => 1, 'delivered' => 0, 'failed' => 0, 'bounced' => 0, 'hardBounced' => 0, 'softBounced' => 1],
                    'bounceReasonStats' => [['reason' => 'ip-blacklist', 'count' => 1]],
                    'updatedAt' => '2026-12-22T09:06:00.000Z',
                ],
            ]),
            "https://emails.pabbly.com/api/v2/campaigns/{$softCampOnlyPabblyId}" => Http::response([
                'success' => true,
                'data' => [
                    'totalStats' => ['sent' => 1, 'delivered' => 0, 'failed' => 0, 'bounced' => 0, 'hardBounced' => 0, 'softBounced' => 1],
                    'bounceReasonStats' => [['reason' => 'quota-issues', 'count' => 1]],
                    'updatedAt' => '2026-12-22T09:10:00.000Z',
                ],
            ]),
        ]);

        $beforeSupStats = app(EmailSuppressionService::class)->getStatistics();

        // Run command
        $this->artisan('pabbly:sync-bounces', ['--check-campaigns' => 10])
            ->assertExitCode(0);

        $hardLog->refresh();
        $softLog->refresh();
        $campOnlySoftLog->refresh();
        $localFailLog->refresh();

        $this->assertSame('bounce', $hardLog->delivery_status);
        $this->assertSame('hard_bounce', $hardLog->bounce_type);
        $this->assertStringContainsString('bad-mailbox', (string) $hardLog->error_message);
        $this->assertNotNull($hardLog->bounced_at);

        $this->assertSame('bounce', $softLog->delivery_status);
        $this->assertSame('soft_bounce', $softLog->bounce_type);
        $this->assertStringContainsString('ip-blacklist', (string) $softLog->error_message);

        $this->assertSame('bounce', $campOnlySoftLog->delivery_status);
        $this->assertSame('soft_bounce', $campOnlySoftLog->bounce_type);
        $this->assertStringContainsString('quota-issues', (string) $campOnlySoftLog->error_message);

        $this->assertSame('failed', $localFailLog->delivery_status);
        $this->assertNull($localFailLog->bounce_type);

        // Hard bounce is globally suppressed; soft bounces are not globally suppressed
        $this->assertTrue(GlobalSuppression::isSuppressed('hard.bounce@example.com'));
        $this->assertFalse(GlobalSuppression::isSuppressed('soft.bounce@example.com'));
        $this->assertFalse(GlobalSuppression::isSuppressed('quota.full@example.com'));

        // Suppression statistics classify Pabbly API hard bounces under hard_bounces, NOT unsubscribed
        $supStats = app(EmailSuppressionService::class)->getStatistics();
        $this->assertSame($beforeSupStats['hard_bounces'] + 2, $supStats['hard_bounces']);
        $this->assertSame($beforeSupStats['unsubscribed'], $supStats['unsubscribed']);

        // Dashboard stats API reflects total, hard, soft bounce counts + cached sync info
        $statsRes = $this->actingAs($this->admin)->getJson('/api/dashboard/stats?campaign_id=' . $campaign->id);
        $statsRes->assertStatus(200);
        $counters = $statsRes->json('counters');
        $this->assertSame(3, $counters['bounced']);
        $this->assertSame(1, $counters['hard_bounced']);
        $this->assertSame(2, $counters['soft_bounced']);
        $this->assertSame(100.0, (float) $counters['bounce_rate']);
        $this->assertSame(1, $statsRes->json('pabbly_bounce_sync.pabbly_soft_bounced'));
        $this->assertSame(2, $statsRes->json('pabbly_bounce_sync.pabbly_hard_bounced'));

        // Drilldown modal filters by bounce, hard_bounce, and soft_bounce
        $this->actingAs($this->admin)->getJson('/api/dashboard/recipient-list?status=bounce&campaign_id=' . $campaign->id)
            ->assertStatus(200)
            ->assertJsonCount(3);

        $hardModal = $this->actingAs($this->admin)->getJson('/api/dashboard/recipient-list?status=hard_bounce&campaign_id=' . $campaign->id)
            ->assertStatus(200)
            ->assertJsonCount(1);
        $this->assertSame('hard.bounce@example.com', $hardModal->json('0.email'));
        $this->assertSame('hard_bounce', $hardModal->json('0.bounce_type'));

        $softModal = $this->actingAs($this->admin)->getJson('/api/dashboard/recipient-list?status=soft_bounce&campaign_id=' . $campaign->id)
            ->assertStatus(200)
            ->assertJsonCount(2);
        $this->assertSame('soft_bounce', $softModal->json('0.bounce_type'));

        // Dashboard HTML renders bounce breakdown dropdown and sync button
        $viewRes = $this->actingAs($this->admin)->get('/dashboard');
        $viewRes->assertStatus(200);
        $viewRes->assertSee('Hard Bounce', false);
        $viewRes->assertSee('Soft Bounce', false);
        $viewRes->assertSee('Sync Bounces from Pabbly', false);
    }

    public function test_dashboard_sync_endpoint_runs_sync_and_requires_permission(): void
    {
        Http::fake([
            'https://emails.pabbly.com/api/v2/subscribers/stats' => Http::response([
                'success' => true,
                'data' => ['statusAnalytics' => ['bounced' => 0]],
            ]),
            'https://emails.pabbly.com/api/v2/subscribers*' => Http::response([
                'success' => true,
                'data' => [
                    'subscribers' => [],
                    'pagination' => ['currentPage' => 1, 'itemsPerPage' => 100, 'totalItems' => 0, 'totalPages' => 1, 'hasNextPage' => false],
                ],
            ]),
        ]);

        // Unauthenticated rejected
        $this->postJson('/api/dashboard/sync-pabbly-bounces')->assertStatus(401);

        // Admin succeeds
        $this->actingAs($this->admin)
            ->postJson('/api/dashboard/sync-pabbly-bounces')
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_webhook_handles_hard_and_soft_bounce_variants_and_upgrade(): void
    {
        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Webhook Bounce Variants',
            'body' => '<p>Test</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'user_id' => $this->admin->id,
            'status' => 'completed',
        ]);

        $softLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'soft.wh@example.com',
            'salesforce_record_id' => 'RAW_SWH',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => 'wh-soft-1',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        // Soft bounce via camelCase bounceType
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_bounced',
            'data' => [
                'email' => 'soft.wh@example.com',
                'message_id' => 'wh-soft-1',
                'bounceType' => 'soft_bounce',
                'reason' => 'quota-issues',
            ],
        ])->assertStatus(200)->assertJson([
            'success' => true,
            'event' => 'bounce',
            'bounce_type' => 'soft_bounce',
        ]);

        $softLog->refresh();
        $this->assertSame('bounce', $softLog->delivery_status);
        $this->assertSame('soft_bounce', $softLog->bounce_type);
        $this->assertFalse(GlobalSuppression::isSuppressed('soft.wh@example.com'));

        // Upgrade same recipient to hard bounce via email_hard_bounced event
        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_hard_bounced',
            'data' => [
                'email' => 'soft.wh@example.com',
                'message_id' => 'wh-soft-1',
                'reason' => '550 User unknown',
            ],
        ])->assertStatus(200)->assertJson([
            'success' => true,
            'event' => 'bounce',
            'bounce_type' => 'hard_bounce',
        ]);

        $softLog->refresh();
        $this->assertSame('hard_bounce', $softLog->bounce_type);
        $this->assertTrue(GlobalSuppression::isSuppressed('soft.wh@example.com'));
    }

    public function test_api_sync_respects_reporting_reset_cutoff_for_historical_bounces(): void
    {
        $resetUtc = Carbon::parse('2026-12-10 00:00:00', 'UTC');
        File::put($this->stateFile, json_encode([
            'reset_at_utc' => $resetUtc->format('Y-m-d H:i:s'),
            'reset_at_ist' => $resetUtc->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s T'),
        ]));

        $freshCampaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Post-Reset Campaign',
            'body' => '<p>Hello</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'created_at' => Carbon::parse('2026-12-15 10:00:00', 'UTC'),
        ]);

        $freshLog = RecipientLog::create([
            'campaign_id' => $freshCampaign->id,
            'email' => 'old.bounce@example.com',
            'salesforce_record_id' => 'RAW_OLD',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'delivered',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => Carbon::parse('2026-12-15 10:05:00', 'UTC'),
        ]);

        Http::fake([
            'https://emails.pabbly.com/api/v2/subscribers/stats' => Http::response([
                'success' => true,
                'data' => ['statusAnalytics' => ['bounced' => 1]],
            ]),
            'https://emails.pabbly.com/api/v2/subscribers*' => Http::response([
                'success' => true,
                'data' => [
                    'subscribers' => [[
                        '_id' => 'old-1',
                        'email' => 'old.bounce@example.com',
                        'status' => 'bounced',
                        'bounceType' => 'hard_bounce',
                        'updatedAt' => '2026-12-01T10:00:00.000Z',
                    ]],
                    'pagination' => ['currentPage' => 1, 'itemsPerPage' => 100, 'totalItems' => 1, 'totalPages' => 1, 'hasNextPage' => false],
                ],
            ]),
        ]);

        Cache::flush();
        $this->artisan('pabbly:sync-bounces', ['--check-campaigns' => 0])
            ->assertExitCode(0);

        $freshLog->refresh();
        $this->assertSame('delivered', $freshLog->delivery_status);
        $this->assertTrue(GlobalSuppression::isSuppressed('old.bounce@example.com'));
    }
}
