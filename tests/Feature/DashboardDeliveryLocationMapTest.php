<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\RecipientLog;
use App\Models\RecipientOpen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardDeliveryLocationMapTest extends TestCase
{
    use RefreshDatabase;

    protected string $webhookToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->webhookToken = config('pabbly.webhook_token') ?: 'test-webhook-token-dashboard';
        config(['pabbly.webhook_token' => $this->webhookToken]);
    }

    /**
     * Test Dashboard Stats API returns geo_data with delivered and open counts.
     */
    public function test_dashboard_stats_api_returns_delivery_and_open_locations(): void
    {
        $admin = User::where('username', 'admin')->first();
        if (!$admin) {
            $admin = User::factory()->create([
                'username' => 'admin',
                'role' => 'admin',
                'email' => 'admin@test.com',
            ]);
        }

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Map Test Campaign',
            'body' => '<p>Hello</p>',
            'sending_domain' => 'test.com',
            'from_address' => 'from@test.com',
            'reply_to' => 'reply@test.com',
            'user_id' => $admin->id,
            'total_requested' => 3,
            'total_approved' => 3,
            'status' => 'completed',
        ]);

        $logDelivered = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'deliv.map@example.com',
            'salesforce_record_id' => '003SF_MAP_01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'delivered',
            'country' => 'United States',
            'region' => 'California',
            'city' => 'San Francisco',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        $logOpened = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'opened.map@example.com',
            'salesforce_record_id' => '003SF_MAP_02',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'opened',
            'country' => 'United States',
            'region' => 'California',
            'city' => 'San Francisco',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        RecipientOpen::create([
            'recipient_log_id' => $logOpened->id,
            'opened_at' => now(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test Agent',
            'country' => 'United States',
            'region' => 'California',
            'city' => 'San Francisco',
        ]);

        $response = $this->actingAs($admin)->getJson('/api/dashboard/stats?campaign_id=' . $campaign->id);
        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('geo_data', $data);
        $this->assertNotEmpty($data['geo_data']);

        $firstGeo = $data['geo_data'][0];
        $this->assertEquals('United States', $firstGeo['country']);
        $this->assertEquals('San Francisco', $firstGeo['city']);
        $this->assertEquals(2, $firstGeo['delivered_count']);
        $this->assertEquals(1, $firstGeo['open_count']);
    }

    /**
     * Test Pabbly delivery webhook records location telemetry.
     */
    public function test_pabbly_delivery_webhook_records_location_telemetry(): void
    {
        $admin = User::where('username', 'admin')->first();
        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Webhook Delivery Location Test',
            'body' => '<p>Test</p>',
            'sending_domain' => 'test.com',
            'from_address' => 'from@test.com',
            'reply_to' => 'reply@test.com',
            'user_id' => $admin ? $admin->id : 1,
            'status' => 'sending',
        ]);

        $log = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'webhook.deliv.loc@example.com',
            'salesforce_record_id' => '003SF_WH_DELIV',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => 'msg-loc-test-123',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        $payload = [
            'event_type' => 'email_delivered',
            'data' => [
                'email' => 'webhook.deliv.loc@example.com',
                'message_id' => 'msg-loc-test-123',
                'country' => 'United Kingdom',
                'region' => 'England',
                'city' => 'London',
            ],
        ];

        $res = $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", $payload);
        $res->assertStatus(200)->assertJson(['event' => 'delivered']);

        $log->refresh();
        $this->assertEquals('delivered', $log->delivery_status);
        $this->assertEquals('United Kingdom', $log->country);
        $this->assertEquals('England', $log->region);
        $this->assertEquals('London', $log->city);
    }

    /**
     * Test Dashboard view contains OpenStreetMap tile layer and no CartoDB API key requirement.
     */
    public function test_dashboard_view_renders_openstreetmap_tile_layer(): void
    {
        $admin = User::where('username', 'admin')->first();
        $res = $this->actingAs($admin)->get('/dashboard');
        $res->assertStatus(200);

        // Verify OpenStreetMap tile URL is present
        $res->assertSee('tile.openstreetmap.org', false);
        // Verify deprecated CartoDB tile layer is not present
        $res->assertDontSee('basemaps.cartocdn.com', false);
        // Verify email delivery map and telemetry labels
        $res->assertSee('Email Delivery & Telemetry Map', false);
        $res->assertSee('Top Delivery & Engagement Hubs', false);

        // Verify charts removed as requested
        $res->assertDontSee('Dispatch Volumetric Trend');
        $res->assertDontSee('Engagement Open Timeline');
        $res->assertDontSee('id="volumeChart"', false);
        $res->assertDontSee('id="openTimelineChart"', false);
    }

    /**
     * Test delivered count includes 'sent', 'delivered', 'opened', 'unsubscribed' and open_rate is correct.
     */
    public function test_dashboard_stats_accurately_counts_delivered_and_open_rate(): void
    {
        $admin = User::where('username', 'admin')->first();
        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Accuracy Test Campaign',
            'body' => '<p>Hello</p>',
            'sending_domain' => 'test.com',
            'from_address' => 'from@test.com',
            'reply_to' => 'reply@test.com',
            'user_id' => $admin->id,
            'total_requested' => 10,
            'total_approved' => 10,
            'status' => 'completed',
        ]);

        // 5 emails sent (inbox delivered, not opened yet)
        for ($i = 0; $i < 5; $i++) {
            RecipientLog::create([
                'campaign_id' => $campaign->id,
                'email' => "sent{$i}@example.com",
                'salesforce_record_id' => "003ACC_S_{$i}",
                'salesforce_object' => 'Contact',
                'record_owner_id' => 'admin',
                'decision' => 'approved',
                'delivery_status' => 'sent',
                'tracking_token' => (string) Str::uuid(),
                'sent_at' => now(),
            ]);
        }

        // 3 emails opened
        for ($i = 0; $i < 3; $i++) {
            $log = RecipientLog::create([
                'campaign_id' => $campaign->id,
                'email' => "opened{$i}@example.com",
                'salesforce_record_id' => "003ACC_O_{$i}",
                'salesforce_object' => 'Contact',
                'record_owner_id' => 'admin',
                'decision' => 'approved',
                'delivery_status' => 'opened',
                'tracking_token' => (string) Str::uuid(),
                'sent_at' => now(),
            ]);
            RecipientOpen::create([
                'recipient_log_id' => $log->id,
                'opened_at' => now(),
            ]);
        }

        // 1 email unsubscribed
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'unsub@example.com',
            'salesforce_record_id' => '003ACC_U_1',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'unsubscribed',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        // 1 email failed before send
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'failed@example.com',
            'salesforce_record_id' => '003ACC_F_1',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'failed',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => null,
        ]);

        // 2 emails queued in queue for dispatch
        for ($i = 0; $i < 2; $i++) {
            RecipientLog::create([
                'campaign_id' => $campaign->id,
                'email' => "queued{$i}@example.com",
                'salesforce_record_id' => "003ACC_Q_{$i}",
                'salesforce_object' => 'Contact',
                'record_owner_id' => 'admin',
                'decision' => 'approved',
                'delivery_status' => 'queued',
                'tracking_token' => (string) Str::uuid(),
                'sent_at' => null,
            ]);
        }

        // Total sent = 5 (sent) + 3 (opened) + 1 (unsubscribed) = 9
        // Undelivered = 1
        // Delivered = total_sent - undelivered = 9 - 1 = 8
        // Opened = 3
        // Total triggered = 9 (sent) + 1 (failed) = 10
        // Queued = 2
        // Open rate = 3 / 8 * 100 = 37.5%
        $res = $this->actingAs($admin)->getJson('/api/dashboard/stats?campaign_id=' . $campaign->id);
        $res->assertStatus(200);

        $data = $res->json();
        $this->assertEquals(10, $data['counters']['total_triggered']);
        $this->assertEquals(2, $data['counters']['queued']);
        $this->assertEquals(9, $data['counters']['total_sent']);
        $this->assertEquals(8, $data['counters']['delivered']);
        $this->assertEquals(3, $data['counters']['opened']);
        $this->assertEquals(1, $data['counters']['undelivered']);
        $this->assertEquals(37.5, $data['counters']['open_rate']);

        // Check recipient list drilldown for triggered status
        $resModalTriggered = $this->actingAs($admin)->getJson('/api/dashboard/recipient-list?status=triggered&campaign_id=' . $campaign->id);
        $resModalTriggered->assertStatus(200);
        $this->assertCount(10, $resModalTriggered->json());

        // Check recipient list drilldown for queued status
        $resModalQueued = $this->actingAs($admin)->getJson('/api/dashboard/recipient-list?status=queued&campaign_id=' . $campaign->id);
        $resModalQueued->assertStatus(200);
        $this->assertCount(2, $resModalQueued->json());

        // Check recipient list drilldown for delivered status
        $resModal = $this->actingAs($admin)->getJson('/api/dashboard/recipient-list?status=delivered&campaign_id=' . $campaign->id);
        $resModal->assertStatus(200);
        $this->assertCount(9, $resModal->json());

        // Check dashboard view contains Total Email Triggered
        $resView = $this->actingAs($admin)->get('/dashboard');
        $resView->assertStatus(200);
        $resView->assertSee('Total Email Triggered');
    }

    /**
     * Test Dashboard Stats API resolves CRM/open fallback locations, all sending statuses, and unlocated dispatches.
     */
    public function test_dashboard_map_resolves_crm_and_open_locations_and_all_sending_statuses(): void
    {
        $admin = User::where('username', 'admin')->first();

        $lead = \App\Models\SalesforceLead::create([
            'salesforce_id' => '00QMAPFALL001',
            'name' => 'Sofia Lead',
            'email' => 'sofia.lead@example.com',
            'country' => 'Bulgaria',
            'state' => 'Sofia',
            'city' => 'Sofia',
        ]);

        \App\Models\SalesforceContact::create([
            'salesforce_id' => '003MAPFALL001',
            'name' => 'Kampala Contact',
            'email' => 'kampala.contact@example.com',
            'mailing_country' => 'Uganda',
            'mailing_state' => 'Central',
            'mailing_city' => 'Kampala',
        ]);

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Multi Status Geo Fallback Campaign',
            'body' => '<p>Body</p>',
            'sending_domain' => 'test.com',
            'from_address' => 'from@test.com',
            'reply_to' => 'reply@test.com',
            'user_id' => $admin->id,
            'total_requested' => 4,
            'total_approved' => 4,
            'status' => 'sending',
        ]);

        // 1. CRM Lead with null country on log -> resolves Bulgaria via lead record
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => $lead->email,
            'salesforce_record_id' => $lead->salesforce_id,
            'salesforce_object' => 'Lead',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        // 2. Queued Lead on same CRM record
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'sofia.queued@example.com',
            'salesforce_record_id' => $lead->salesforce_id,
            'salesforce_object' => 'Lead',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'queued',
            'tracking_token' => (string) Str::uuid(),
        ]);

        // 3. Bulk RAW recipient whose email matches Contact in Uganda -> failed status resolved on map
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'kampala.contact@example.com',
            'salesforce_record_id' => 'RAW_KAMPALA_01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'failed',
            'tracking_token' => (string) Str::uuid(),
        ]);

        // 4. Corporate CRM domain match & ccTLD fallback (e.g. .in -> India) without exact email record
        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'himanshu@retrotech.in',
            'salesforce_record_id' => 'RAW_RETRO_01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        // 5. Bulk RAW generic webmail recipient without CRM match -> reported in unlocated_summary, backfilled on open
        $bulkRawLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'direct.bulk@example.com',
            'salesforce_record_id' => 'RAW_DIRECT_01',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'tracking_token' => 'token-map-backfill-01',
            'sent_at' => now(),
        ]);

        $res = $this->actingAs($admin)->getJson('/api/dashboard/stats?campaign_id=' . $campaign->id);
        $res->assertStatus(200);
        $this->assertSame('India', $res->json('default_dispatch_country'));

        $geoByCountry = collect($res->json('geo_data'))->keyBy('country');
        $this->assertTrue($geoByCountry->has('Bulgaria'));
        $this->assertSame(1, $geoByCountry['Bulgaria']['sent_count']);
        $this->assertSame(1, $geoByCountry['Bulgaria']['queued_count']);
        $this->assertSame(2, $geoByCountry['Bulgaria']['total_count']);

        $this->assertTrue($geoByCountry->has('Uganda'));
        $this->assertSame(0, $geoByCountry['Uganda']['delivered_count']);
        $this->assertSame(1, $geoByCountry['Uganda']['failed_count']);

        $this->assertTrue($geoByCountry->has('India'));
        $this->assertSame(1, $geoByCountry['India']['sent_count']);

        $this->assertSame(1, $res->json('unlocated_summary.total_count'));
        $this->assertSame(1, $res->json('unlocated_summary.sent_count'));

        // Opening the tracking pixel for the raw bulk recipient backfills its RecipientLog geolocation
        $this->get('/track/open/token-map-backfill-01?country=India&region=Gujarat&city=Ahmedabad')
            ->assertStatus(200);

        $bulkRawLog->refresh();
        $this->assertSame('opened', $bulkRawLog->delivery_status);
        $this->assertSame('India', $bulkRawLog->country);
        $this->assertSame('Gujarat', $bulkRawLog->region);
        $this->assertSame('Ahmedabad', $bulkRawLog->city);

        $resAfterOpen = $this->actingAs($admin)->getJson('/api/dashboard/stats?campaign_id=' . $campaign->id);
        $resAfterOpen->assertStatus(200);
        $indiaHubs = collect($resAfterOpen->json('geo_data'))->where('country', 'India');
        $this->assertSame(2, $indiaHubs->sum('delivered_count'));
        $this->assertSame(1, $indiaHubs->sum('open_count'));
        $ahmedabadHub = $indiaHubs->firstWhere('city', 'Ahmedabad');
        $this->assertNotNull($ahmedabadHub);
        $this->assertSame(1, $ahmedabadHub['open_count']);
        $this->assertSame(0, $resAfterOpen->json('unlocated_summary.total_count'));

        // Verify dashboard view includes status legend, expanded CRM/city coordinates, and no West Africa [20.0, 0.0] placeholder
        $viewRes = $this->actingAs($admin)->get('/dashboard');
        $viewRes->assertStatus(200);
        $viewRes->assertSee('Delivered/Sent', false);
        $viewRes->assertSee('Bounced/Failed', false);
        $viewRes->assertSee('Direct/Pending Geo', false);
        $viewRes->assertSee('"BULGARIA"', false);
        $viewRes->assertSee('"UGANDA"', false);
        $viewRes->assertSee('"YEMEN"', false);
        $viewRes->assertSee('"FRANKFURT AM MAIN"', false);
        $viewRes->assertSee('"SAN JOSE"', false);
        $viewRes->assertDontSee('[20.0, 0.0]', false);
    }

    /**
     * Test corporate email domains resolve cached MX geolocation on send and backfill RecipientLog rows.
     */
    public function test_bulk_corporate_domain_geolocation_is_persisted_and_returned_on_dashboard(): void
    {
        $admin = User::where('username', 'admin')->first();

        \Illuminate\Support\Facades\Cache::put('geo_domain_mx_v1:spacex.com', [
            'country' => 'United States',
            'region' => 'California',
            'city' => 'San Jose',
        ], 3600);
        \Illuminate\Support\Facades\Cache::put('geo_domain_mx_v1:bata.com', [
            'country' => 'Germany',
            'region' => 'Hesse',
            'city' => 'Frankfurt am Main',
        ], 3600);

        $session = [
            'user_id' => $admin->id,
            'role' => $admin->role,
            'username' => $admin->username,
            'email' => $admin->email,
        ];

        $sendRes = $this->actingAs($admin)->withSession($session)->postJson('/api/campaign/send', [
            'source_mode' => 'bulk',
            'subject' => 'Corporate Domain Geo Campaign',
            'body' => '<p>Hello team</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'recipient_emails' => ['starlinkresolutions@spacex.com', 'corporate@bata.com'],
        ]);
        $sendRes->assertStatus(200);
        $campaignId = $sendRes->json('campaign_id');

        $spacexLog = RecipientLog::where('campaign_id', $campaignId)
            ->where('email', 'starlinkresolutions@spacex.com')
            ->firstOrFail();
        $this->assertSame('United States', $spacexLog->country);
        $this->assertSame('California', $spacexLog->region);
        $this->assertSame('San Jose', $spacexLog->city);

        // Simulate an older unlocated row for bata.com that gets backfilled when stats load
        $bataLog = RecipientLog::where('campaign_id', $campaignId)
            ->where('email', 'corporate@bata.com')
            ->firstOrFail();
        $bataLog->update(['country' => null, 'region' => null, 'city' => null, 'delivery_status' => 'sent']);

        $statsRes = $this->actingAs($admin)->withSession($session)->getJson('/api/dashboard/stats?campaign_id=' . $campaignId);
        $statsRes->assertStatus(200);

        $bataLog->refresh();
        $this->assertSame('Germany', $bataLog->country);
        $this->assertSame('Hesse', $bataLog->region);
        $this->assertSame('Frankfurt am Main', $bataLog->city);

        $geoByCountry = collect($statsRes->json('geo_data'))->keyBy('country');
        $this->assertTrue($geoByCountry->has('United States'));
        $this->assertTrue($geoByCountry->has('Germany'));
    }

    /**
     * Test live public-IP geolocation on open pixel tracking and Pabbly webhook payloads.
     */
    public function test_open_pixel_and_webhook_geolocate_public_ip_addresses(): void
    {
        $admin = User::where('username', 'admin')->first();

        \Illuminate\Support\Facades\Cache::put('geo_ip_v1:8.8.8.8', [
            'country' => 'United Kingdom',
            'region' => 'England',
            'city' => 'London',
        ], 3600);
        \Illuminate\Support\Facades\Cache::put('geo_ip_v1:1.1.1.1', [
            'country' => 'Australia',
            'region' => 'New South Wales',
            'city' => 'Sydney',
        ], 3600);

        $campaign = Campaign::create([
            'id' => (string) Str::uuid(),
            'subject' => 'Live IP Geo Tracking Campaign',
            'body' => '<p>Hello</p>',
            'sending_domain' => 'itbidauction.com',
            'from_address' => 'contact@itbidauction.com',
            'reply_to' => 'support@itbidauction.com',
            'user_id' => $admin->id,
            'total_requested' => 2,
            'total_approved' => 2,
            'status' => 'completed',
        ]);

        $openLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'live.gmail.user@gmail.com',
            'salesforce_record_id' => 'RAW_LIVE_OPEN',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'tracking_token' => 'token-live-public-ip',
            'sent_at' => now(),
        ]);

        $this->withHeaders(['X-Forwarded-For' => '8.8.8.8'])
            ->get('/track/open/token-live-public-ip')
            ->assertStatus(200);

        $openLog->refresh();
        $this->assertSame('opened', $openLog->delivery_status);
        $this->assertSame('United Kingdom', $openLog->country);
        $this->assertSame('London', $openLog->city);

        $webhookLog = RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => 'live.webhook.user@gmail.com',
            'salesforce_record_id' => 'RAW_LIVE_WEBHOOK',
            'salesforce_object' => 'Contact',
            'record_owner_id' => 'admin',
            'decision' => 'approved',
            'delivery_status' => 'sent',
            'provider_message_id' => 'msg-live-ip-wh',
            'tracking_token' => (string) Str::uuid(),
            'sent_at' => now(),
        ]);

        $this->postJson("/api/webhooks/pabbly?token={$this->webhookToken}", [
            'event_type' => 'email_delivered',
            'data' => [
                'email' => 'live.webhook.user@gmail.com',
                'message_id' => 'msg-live-ip-wh',
                'ip' => '1.1.1.1',
            ],
        ])->assertStatus(200);

        $webhookLog->refresh();
        $this->assertSame('delivered', $webhookLog->delivery_status);
        $this->assertSame('Australia', $webhookLog->country);
        $this->assertSame('Sydney', $webhookLog->city);
    }
}
