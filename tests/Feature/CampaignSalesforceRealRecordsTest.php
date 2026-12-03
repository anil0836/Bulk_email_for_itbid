<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMember;
use App\Models\RecipientLog;
use App\Models\SalesforceAccount;
use App\Models\SalesforceContact;
use App\Models\SalesforceLead;
use App\Models\SalesforceSfUser;
use App\Models\SalesforceUser;
use App\Models\SendingDomain;
use App\Models\User;
use App\Services\SalesforceService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignSalesforceRealRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected SalesforceService $sfService;
    protected User $admin;
    protected User $standardUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->sfService = app(SalesforceService::class);

        $this->admin = User::where('username', 'admin')->first();
        $this->standardUser = User::where('username', 'user')->first();
    }

    public function test_campaign_dispatch_with_real_salesforce_leads_creates_campaign_members_and_tracks_owners(): void
    {
        // 1. Create a real synced Salesforce Lead owned by admin
        $sfUser = SalesforceUser::create([
            'salesforce_id' => '005SF0000000001',
            'name' => 'Alice Walker',
            'username' => 'admin',
            'email' => 'admin@b2bexportsllc.com',
            'is_active' => true,
        ]);

        $lead = SalesforceLead::create([
            'salesforce_id' => '00QREAL000000001',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'name' => 'John Doe',
            'company' => 'Acme Corporation',
            'email' => 'john.doe@acme.com',
            'phone' => '+1 555-0100',
            'status' => 'Open - Not Contacted',
            'owner_id' => $sfUser->salesforce_id,
            'owner_name' => 'Alice Walker',
            'owner_email' => 'alice@salesforce.com',
            'owner_verification_status' => 'verified',
            'last_owner_verified_at' => Carbon::now(),
            'salesforce_created_at' => Carbon::now()->subDays(10),
            'salesforce_updated_at' => Carbon::now()->subDays(1),
            'synced_at' => Carbon::now(),
        ]);

        // 2. Validate recipient via Pre-Send Validation API
        $valRes = $this->actingAs($this->admin)
            ->withSession([
                'user_id' => $this->admin->id,
                'username' => $this->admin->username,
                'role' => $this->admin->role,
            ])
            ->postJson('/api/campaign/validate', [
                'recipient_ids' => [$lead->salesforce_id],
            ]);

        $valRes->assertStatus(200);
        $valRes->assertJson([
            'total_selected' => 1,
            'total_approved' => 1,
            'total_blocked' => 0,
        ]);
        $valRes->assertJsonFragment([
            'record_type' => 'Lead',
            'owner_name' => 'Alice Walker',
            'owner_verification_status' => 'verified',
        ]);

        // 3. Dispatch Campaign
        $sendPayload = [
            'subject' => 'Exclusive Q4 Proposal',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'body' => '<p>Hello John, check our new offerings.</p>',
            'recipient_ids' => [$lead->salesforce_id],
        ];

        $sendRes = $this->actingAs($this->admin)
            ->withSession([
                'user_id' => $this->admin->id,
                'username' => $this->admin->username,
                'role' => $this->admin->role,
            ])
            ->postJson('/api/campaign/send', $sendPayload);

        $sendRes->assertStatus(200);
        $campaignId = $sendRes->json('campaign_id');
        $this->assertNotEmpty($campaignId);

        // 4. Verify CampaignMember is created with proper owner metadata and links
        $member = CampaignMember::where('campaign_id', $campaignId)->first();
        $this->assertNotNull($member);
        $this->assertEquals('Lead', $member->record_type);
        $this->assertEquals($lead->id, $member->local_record_id);
        $this->assertEquals($lead->salesforce_id, $member->salesforce_record_id);
        $this->assertEquals('john.doe@acme.com', $member->email);
        $this->assertEquals('John Doe', $member->name);
        $this->assertEquals('Acme Corporation', $member->company);
        $this->assertEquals($sfUser->salesforce_id, $member->salesforce_owner_id);
        $this->assertEquals('Alice Walker', $member->owner_name);
        $this->assertEquals('alice@salesforce.com', $member->owner_email);
        $this->assertEquals('verified', $member->owner_verification_status);

        // 5. Verify RecipientLog links to CampaignMember and has owner verification status
        $log = RecipientLog::where('campaign_id', $campaignId)->first();
        $this->assertNotNull($log);
        $this->assertEquals($member->id, $log->campaign_member_id);
        $this->assertEquals('verified', $log->owner_verification_status);

        // 6. Test Model Relationships
        $this->assertInstanceOf(SalesforceLead::class, $member->lead);
        $this->assertEquals($lead->id, $member->lead->id);
        $this->assertInstanceOf(Campaign::class, $member->campaign);
        $this->assertEquals(1, $lead->campaignMembers()->count());
    }

    public function test_campaign_dispatch_with_real_salesforce_contacts_and_accounts(): void
    {
        SalesforceUser::firstOrCreate(
            ['salesforce_id' => '005SF0000000001'],
            ['name' => 'Alice Walker', 'username' => 'admin', 'email' => 'admin@b2bexportsllc.com', 'is_active' => true]
        );

        $account = SalesforceAccount::create([
            'salesforce_id' => '001REAL000000001',
            'name' => 'Stark Industries',
            'phone' => '+1 800-STARK',
            'owner_id' => '005SF0000000001',
            'owner_name' => 'Alice Walker',
            'owner_verification_status' => 'verified',
            'last_owner_verified_at' => Carbon::now(),
        ]);

        $contact = SalesforceContact::create([
            'salesforce_id' => '003REAL000000001',
            'account_id' => $account->salesforce_id,
            'first_name' => 'Tony',
            'last_name' => 'Stark',
            'name' => 'Tony Stark',
            'email' => 'tony@stark.com',
            'owner_id' => '005SF0000000001',
            'owner_name' => 'Alice Walker',
            'owner_verification_status' => 'verified',
            'last_owner_verified_at' => Carbon::now(),
        ]);

        // Send campaign to this Contact
        $sendRes = $this->actingAs($this->admin)
            ->withSession([
                'user_id' => $this->admin->id,
                'username' => $this->admin->username,
                'role' => $this->admin->role,
            ])
            ->postJson('/api/campaign/send', [
                'subject' => 'Stark Initiative',
                'sending_domain' => 'proitbuyer.com',
                'from_address' => 'rma@proitbuyer.com',
                'body' => '<p>Welcome Tony</p>',
                'recipient_ids' => [$contact->salesforce_id],
            ]);

        $sendRes->assertStatus(200);
        $campaignId = $sendRes->json('campaign_id');

        $member = CampaignMember::where('campaign_id', $campaignId)->first();
        $this->assertNotNull($member);
        $this->assertEquals('Contact', $member->record_type);
        $this->assertEquals($contact->id, $member->local_record_id);
        $this->assertEquals('Tony Stark', $member->name);
        $this->assertEquals('Stark Industries', $member->company);
        $this->assertInstanceOf(SalesforceContact::class, $member->contact);
    }

    public function test_sync_service_owner_change_detection(): void
    {
        // Create initial lead
        $lead = SalesforceLead::create([
            'salesforce_id' => '00QTEST000000099',
            'name' => 'Bob Builder',
            'email' => 'bob@build.com',
            'owner_id' => '005ORIGINAL00001',
            'owner_name' => 'Original Owner',
            'owner_verification_status' => 'verified',
            'last_owner_verified_at' => Carbon::now()->subDays(5),
        ]);

        // Call updateSalesforceRecord with a new owner
        $updated = $this->sfService->updateSalesforceRecord('00QTEST000000099', [
            'owner_id' => '005NEWOWNER00002',
        ]);

        $lead->refresh();
        $this->assertEquals('005NEWOWNER00002', $lead->owner_id);
        $this->assertEquals('005ORIGINAL00001', $lead->previous_owner_id);
        $this->assertEquals('changed', $lead->owner_verification_status);
        $this->assertNotNull($lead->last_owner_verified_at);
    }

    public function test_admin_salesforce_leads_directory_search_and_filter(): void
    {
        // Create 2 leads with different verification statuses
        SalesforceLead::create([
            'salesforce_id' => '00QVERIFIED00001',
            'name' => 'Verified Lead',
            'email' => 'verified@lead.com',
            'company' => 'Alpha Inc',
            'owner_verification_status' => 'verified',
            'salesforce_updated_at' => Carbon::now(),
        ]);

        SalesforceLead::create([
            'salesforce_id' => '00QCHANGED000002',
            'name' => 'Changed Lead',
            'email' => 'changed@lead.com',
            'company' => 'Beta Corp',
            'owner_verification_status' => 'changed',
            'previous_owner_id' => '005OLD00001',
            'salesforce_updated_at' => Carbon::now()->subDay(),
        ]);

        // 1. Filter by verification_status = changed
        $res = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'role' => 'admin', 'username' => 'admin'])
            ->get('/admin/salesforce-leads?verification_status=changed');

        $res->assertStatus(200);
        $res->assertSee('Changed Lead');
        $res->assertDontSee('Verified Lead');

        // 2. Test show API endpoint
        $lead = SalesforceLead::where('salesforce_id', '00QCHANGED000002')->first();
        $detailRes = $this->actingAs($this->admin)
            ->withSession(['user_id' => $this->admin->id, 'role' => 'admin', 'username' => 'admin'])
            ->getJson('/admin/salesforce-leads/' . $lead->id);

        $detailRes->assertStatus(200);
        $detailRes->assertJsonFragment([
            'owner_verification_status' => 'changed',
            'previous_owner_id' => '005OLD00001',
        ]);
    }

    public function test_any_user_can_view_validate_and_send_to_any_database_lead_regardless_of_owner(): void
    {
        // Leads owned by different reps and unmatched owners
        $lead1 = SalesforceLead::create([
            'salesforce_id' => '00QDIFF000000001',
            'name' => 'Foreign Lead One',
            'email' => 'foreign1@other.com',
            'company' => 'Other Corp',
            'owner_id' => '005SOMEONEELSE999',
            'owner_name' => 'Someone Else',
            'Custom_Owner__c' => 'Thomas',
            'custom_owner' => 'Thomas',
            'owner_verification_status' => 'verified',
        ]);

        $lead2 = SalesforceLead::create([
            'salesforce_id' => '00QDIFF000000002',
            'name' => 'Foreign Lead Two',
            'email' => 'foreign2@other.com',
            'company' => 'Second Corp',
            'owner_id' => '005ANOTHER000001',
            'owner_name' => 'Another Rep',
            'Custom_Owner__c' => 'Hazel',
            'custom_owner' => 'Hazel',
            'owner_verification_status' => 'verified',
        ]);

        $manager = User::where('username', 'manager')->firstOrFail();
        $lineManager = User::where('username', 'linemanager')->firstOrFail();

        $actors = [$this->admin, $manager, $lineManager, $this->standardUser];

        foreach ($actors as $actor) {
            $actor->givePermissionTo(['campaign.create', 'crm-directory.view']);

            $session = [
                'user_id' => $actor->id,
                'role' => $actor->role,
                'username' => $actor->username,
                'email' => $actor->email,
            ];

            // 1. Synced Leads directory shows all DB leads for each user
            $dirRes = $this->actingAs($actor)->withSession($session)->get('/admin/salesforce-leads');
            $dirRes->assertStatus(200);
            $dirRes->assertSee('Foreign Lead One');
            $dirRes->assertSee('Foreign Lead Two');

            $showRes = $this->actingAs($actor)->withSession($session)->getJson('/admin/salesforce-leads/' . $lead1->id);
            $showRes->assertStatus(200)->assertJsonFragment(['salesforce_id' => $lead1->salesforce_id]);

            $statusRes = $this->actingAs($actor)->withSession($session)->getJson('/admin/salesforce-leads/sync-status');
            $statusRes->assertStatus(200)->assertJson(['total_local_leads' => 2]);

            // 2. Create Campaign recipients API returns all DB leads for each user
            $recRes = $this->actingAs($actor)->withSession($session)->getJson('/api/salesforce/recipients?type=Lead');
            $recRes->assertStatus(200);
            $recIds = collect($recRes->json())->pluck('id')->all();
            $this->assertContains($lead1->salesforce_id, $recIds);
            $this->assertContains($lead2->salesforce_id, $recIds);

            // 3. Pre-send validation approves any DB lead regardless of owner
            $valRes = $this->actingAs($actor)
                ->withSession($session)
                ->postJson('/api/campaign/validate', [
                    'source_mode' => 'crm',
                    'recipient_ids' => [$lead1->salesforce_id, $lead2->salesforce_id],
                ]);

            $valRes->assertStatus(200);
            $valRes->assertJson([
                'total_selected' => 2,
                'total_approved' => 2,
                'total_blocked' => 0,
            ]);
            $this->assertCount(0, $valRes->json('blocked_by_reason.DIFFERENT_OWNER'));
        }

        // 4. Standard employee can also send campaign to foreign-owned DB leads
        $sendRes = $this->actingAs($this->standardUser)
            ->withSession([
                'user_id' => $this->standardUser->id,
                'role' => $this->standardUser->role,
                'username' => $this->standardUser->username,
                'email' => $this->standardUser->email,
            ])
            ->postJson('/api/campaign/send', [
                'source_mode' => 'crm',
                'subject' => 'All Leads Access Campaign',
                'sending_domain' => 'proitbuyer.com',
                'from_address' => 'rma@proitbuyer.com',
                'body' => '<p>Hello Lead</p>',
                'recipient_ids' => [$lead1->salesforce_id, $lead2->salesforce_id],
            ]);

        $sendRes->assertStatus(200)->assertJson(['success' => true]);
        $campaignId = $sendRes->json('campaign_id');
        $this->assertEquals(2, CampaignMember::where('campaign_id', $campaignId)->count());
        $this->assertEquals(2, RecipientLog::where('campaign_id', $campaignId)->where('decision', 'approved')->count());
    }

    public function test_api_recipients_returns_all_leads_without_1000_cap(): void
    {
        $now = Carbon::now();
        $rows = [];
        for ($i = 1; $i <= 1050; $i++) {
            $rows[] = [
                'salesforce_id' => sprintf('00QCAP%09d', $i),
                'name' => "Bulk Lead {$i}",
                'email' => "bulklead{$i}@example.com",
                'owner_name' => 'Thomas',
                'status' => 'New',
                'is_converted' => false,
                'salesforce_updated_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            SalesforceLead::insert($chunk);
        }

        $res = $this->actingAs($this->admin)
            ->withSession([
                'user_id' => $this->admin->id,
                'role' => $this->admin->role,
                'username' => $this->admin->username,
                'email' => $this->admin->email,
            ])
            ->getJson('/api/salesforce/recipients?type=Lead');

        $res->assertStatus(200);
        $this->assertCount(1050, $res->json());
    }

    public function test_queued_campaign_dispatches_foreign_owned_database_lead_and_blocks_missing_email(): void
    {
        $leadValid = SalesforceLead::create([
            'salesforce_id' => '00QQUEUE000001',
            'name' => 'Queued Lead',
            'email' => 'queued.lead@example.com',
            'owner_id' => '005OTHER999',
            'owner_name' => 'Other Rep',
            'status' => 'New',
        ]);

        $leadEmpty1 = SalesforceLead::create([
            'salesforce_id' => '00QEMPTY000001',
            'name' => 'No Email Lead 1',
            'email' => null,
            'owner_name' => 'Other Rep',
            'status' => 'New',
        ]);

        $leadEmpty2 = SalesforceLead::create([
            'salesforce_id' => '00QEMPTY000002',
            'name' => 'No Email Lead 2',
            'email' => '',
            'owner_name' => 'Other Rep',
            'status' => 'New',
        ]);

        $this->standardUser->givePermissionTo('campaign.create');
        $session = [
            'user_id' => $this->standardUser->id,
            'role' => $this->standardUser->role,
            'username' => $this->standardUser->username,
            'email' => $this->standardUser->email,
        ];

        // All 3 leads are shown in recipients list
        $recRes = $this->actingAs($this->standardUser)->withSession($session)->getJson('/api/salesforce/recipients?type=Lead');
        $recRes->assertStatus(200);
        $ids = collect($recRes->json())->pluck('id')->all();
        $this->assertContains($leadValid->salesforce_id, $ids);
        $this->assertContains($leadEmpty1->salesforce_id, $ids);
        $this->assertContains($leadEmpty2->salesforce_id, $ids);

        // Both empty-email leads are flagged as INVALID_EMAIL (not duplicates)
        $valRes = $this->actingAs($this->standardUser)->withSession($session)->postJson('/api/campaign/validate', [
            'source_mode' => 'crm',
            'recipient_ids' => [$leadValid->salesforce_id, $leadEmpty1->salesforce_id, $leadEmpty2->salesforce_id],
        ]);
        $valRes->assertStatus(200)->assertJson([
            'total_selected' => 3,
            'total_approved' => 1,
            'total_blocked' => 2,
        ]);
        $this->assertCount(2, $valRes->json('blocked_by_reason.INVALID_EMAIL'));
        $this->assertCount(0, $valRes->json('duplicates'));

        // Queue processing dispatches the foreign-owned valid DB lead cleanly
        $campaign = Campaign::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'subject' => 'Queued Lead Dispatch',
            'body' => '<p>Hi {{FirstName}}</p>',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'reply_to' => 'support@b2bexportsllc.com',
            'user_id' => $this->standardUser->id,
            'total_approved' => 1,
            'total_blocked' => 0,
            'status' => 'queued',
        ]);

        RecipientLog::create([
            'campaign_id' => $campaign->id,
            'email' => $leadValid->email,
            'salesforce_record_id' => $leadValid->salesforce_id,
            'salesforce_object' => 'Lead',
            'record_owner_id' => $leadValid->owner_id,
            'decision' => 'approved',
            'delivery_status' => 'queued',
            'tracking_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $processed = app(\App\Services\CampaignProcessingService::class)->processQueuedEmails();
        $this->assertEquals(1, $processed);

        $log = RecipientLog::where('campaign_id', $campaign->id)->firstOrFail();
        $this->assertEquals('sent', $log->delivery_status);
        $this->assertEquals('approved', $log->decision);
    }

    public function test_any_user_can_view_validate_and_send_to_any_database_contact_regardless_of_owner(): void
    {
        $contact1 = SalesforceContact::create([
            'salesforce_id' => '003DIFF000000001',
            'name' => 'Foreign Contact One',
            'email' => 'contact1@other.com',
            'owner_id' => '005SOMEONEELSE999',
            'owner_name' => 'Someone Else',
            'Custom_Owner__c' => 'Thomas',
            'owner_verification_status' => 'verified',
        ]);

        $contact2 = SalesforceContact::create([
            'salesforce_id' => '003DIFF000000002',
            'name' => 'Foreign Contact Two',
            'email' => 'contact2@other.com',
            'owner_id' => '005ANOTHER000001',
            'owner_name' => 'Another Rep',
            'Custom_Owner__c' => 'Hazel',
            'owner_verification_status' => 'verified',
        ]);

        $manager = User::where('username', 'manager')->firstOrFail();
        $lineManager = User::where('username', 'linemanager')->firstOrFail();

        foreach ([$this->admin, $manager, $lineManager, $this->standardUser] as $actor) {
            $actor->givePermissionTo(['campaign.create', 'crm-directory.view']);

            $session = [
                'user_id' => $actor->id,
                'role' => $actor->role,
                'username' => $actor->username,
                'email' => $actor->email,
            ];

            // 1. Synced Contacts directory shows all DB contacts for each user
            $dirRes = $this->actingAs($actor)->withSession($session)->get('/admin/salesforce-contacts');
            $dirRes->assertStatus(200);
            $dirRes->assertSee('Foreign Contact One');
            $dirRes->assertSee('Foreign Contact Two');

            $statusRes = $this->actingAs($actor)->withSession($session)->getJson('/admin/salesforce-contacts/sync-status');
            $statusRes->assertStatus(200)->assertJson(['total_local_contacts' => 2]);

            // 2. Create Campaign recipients API returns all DB contacts for each user
            $recRes = $this->actingAs($actor)->withSession($session)->getJson('/api/salesforce/recipients?type=Contact');
            $recRes->assertStatus(200);
            $recIds = collect($recRes->json())->pluck('id')->all();
            $this->assertContains($contact1->salesforce_id, $recIds);
            $this->assertContains($contact2->salesforce_id, $recIds);

            // 3. Pre-send validation approves any DB contact regardless of owner
            $valRes = $this->actingAs($actor)
                ->withSession($session)
                ->postJson('/api/campaign/validate', [
                    'source_mode' => 'crm',
                    'recipient_ids' => [$contact1->salesforce_id, $contact2->salesforce_id],
                ]);

            $valRes->assertStatus(200)->assertJson([
                'total_selected' => 2,
                'total_approved' => 2,
                'total_blocked' => 0,
            ]);
            $this->assertCount(0, $valRes->json('blocked_by_reason.DIFFERENT_OWNER'));
        }

        // 4. Standard employee can send and queue-dispatch to foreign-owned DB contacts
        $sendRes = $this->actingAs($this->standardUser)
            ->withSession([
                'user_id' => $this->standardUser->id,
                'role' => $this->standardUser->role,
                'username' => $this->standardUser->username,
                'email' => $this->standardUser->email,
            ])
            ->postJson('/api/campaign/send', [
                'source_mode' => 'crm',
                'subject' => 'All Contacts Access Campaign',
                'sending_domain' => 'proitbuyer.com',
                'from_address' => 'rma@proitbuyer.com',
                'body' => '<p>Hello Contact</p>',
                'recipient_ids' => [$contact1->salesforce_id, $contact2->salesforce_id],
            ]);

        $sendRes->assertStatus(200)->assertJson(['success' => true]);
        $campaignId = $sendRes->json('campaign_id');
        $this->assertEquals(2, CampaignMember::where('campaign_id', $campaignId)->where('record_type', 'Contact')->count());
        $this->assertEquals(2, RecipientLog::where('campaign_id', $campaignId)->where('decision', 'approved')->count());

        $queuedCamp = Campaign::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'subject' => 'Queued Contact Dispatch',
            'body' => '<p>Hi {{FirstName}}</p>',
            'sending_domain' => 'proitbuyer.com',
            'from_address' => 'rma@proitbuyer.com',
            'reply_to' => 'support@b2bexportsllc.com',
            'user_id' => $this->standardUser->id,
            'total_approved' => 1,
            'total_blocked' => 0,
            'status' => 'queued',
        ]);

        RecipientLog::create([
            'campaign_id' => $queuedCamp->id,
            'email' => $contact1->email,
            'salesforce_record_id' => $contact1->salesforce_id,
            'salesforce_object' => 'Contact',
            'record_owner_id' => $contact1->owner_id,
            'decision' => 'approved',
            'delivery_status' => 'queued',
            'tracking_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $processed = app(\App\Services\CampaignProcessingService::class)->processQueuedEmails();
        $this->assertEquals(1, $processed);
    }

    public function test_api_recipients_returns_all_contacts_without_1000_cap_and_blocks_missing_email(): void
    {
        $now = Carbon::now();
        $rows = [];
        for ($i = 1; $i <= 1050; $i++) {
            $rows[] = [
                'salesforce_id' => sprintf('003CAP%09d', $i),
                'name' => "Bulk Contact {$i}",
                'email' => "bulkcontact{$i}@example.com",
                'owner_name' => 'Thomas',
                'salesforce_updated_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            SalesforceContact::insert($chunk);
        }

        $emptyContact1 = SalesforceContact::create([
            'salesforce_id' => '003EMPTY000001',
            'name' => 'Empty Contact 1',
            'email' => null,
            'owner_name' => 'Other Rep',
        ]);
        $emptyContact2 = SalesforceContact::create([
            'salesforce_id' => '003EMPTY000002',
            'name' => 'Empty Contact 2',
            'email' => '',
            'owner_name' => 'Other Rep',
        ]);

        $session = [
            'user_id' => $this->admin->id,
            'role' => $this->admin->role,
            'username' => $this->admin->username,
            'email' => $this->admin->email,
        ];

        $res = $this->actingAs($this->admin)->withSession($session)->getJson('/api/salesforce/recipients?type=Contact');
        $res->assertStatus(200);
        $this->assertCount(1052, $res->json());

        $valRes = $this->actingAs($this->admin)->withSession($session)->postJson('/api/campaign/validate', [
            'source_mode' => 'crm',
            'recipient_ids' => [$emptyContact1->salesforce_id, $emptyContact2->salesforce_id],
        ]);
        $valRes->assertStatus(200)->assertJson([
            'total_selected' => 2,
            'total_approved' => 0,
            'total_blocked' => 2,
        ]);
        $this->assertCount(2, $valRes->json('blocked_by_reason.INVALID_EMAIL'));
        $this->assertCount(0, $valRes->json('duplicates'));
    }

    public function test_picklists_and_campaign_new_expose_deduped_buyer_seller_names_from_leads_and_contacts(): void
    {
        \App\Models\SalesforceLead::create([
            'salesforce_id' => '00QPICK000001',
            'name' => 'Lead Picklist One',
            'email' => 'lead.pick1@example.com',
            'country' => 'United States',
            'lead_type' => 'Buyer',
            'owner_name' => 'Thomas',
            'Custom_Owner__c' => 'thomas',
        ]);
        \App\Models\SalesforceLead::create([
            'salesforce_id' => '00QPICK000002',
            'name' => 'Lead Picklist Two',
            'email' => 'lead.pick2@example.com',
            'country' => 'United Kingdom',
            'custom_owner' => 'Jason',
            'raw_data' => ['Lead_Type__c' => 'Seller'],
        ]);

        SalesforceContact::create([
            'salesforce_id' => '003PICK000001',
            'name' => 'Contact Picklist One',
            'email' => 'contact.pick1@example.com',
            'mailing_country' => 'United States',
            'lead_type' => 'seller',
            'owner_name' => 'Hazel',
            'Custom_Owner__c' => 'HAZEL',
        ]);
        SalesforceContact::create([
            'salesforce_id' => '003PICK000002',
            'name' => 'Contact Picklist Two',
            'email' => 'contact.pick2@example.com',
            'mailing_country' => 'Germany',
            'custom_owner' => 'Ben',
            'raw_data' => ['Lead_Type__c' => 'Buyer'],
        ]);

        \Illuminate\Support\Facades\Cache::flush();

        $session = [
            'user_id' => $this->admin->id,
            'role' => $this->admin->role,
            'username' => $this->admin->username,
            'email' => $this->admin->email,
        ];

        $leadPickRes = $this->actingAs($this->admin)->withSession($session)->getJson('/api/salesforce/lead-picklists');
        $leadPickRes->assertStatus(200)
            ->assertJsonPath('fields.OwnerName.key', 'buyer_seller_name')
            ->assertJsonPath('fields.OwnerName.label', 'Buyer & Seller Name')
            ->assertJsonPath('fields.Lead_Type__c.key', 'lead_type')
            ->assertJsonPath('fields.Lead_Type__c.label', 'Lead Type');

        $leadOwners = array_column($leadPickRes->json('fields.OwnerName.values') ?? [], 'value');
        $this->assertContains('Thomas', $leadOwners);
        $this->assertContains('Jason', $leadOwners);
        $this->assertCount(1, array_filter($leadOwners, fn ($v) => strcasecmp((string) $v, 'thomas') === 0));

        $leadTypes = array_column($leadPickRes->json('fields.Lead_Type__c.values') ?? [], 'value');
        $this->assertSame(['Buyer', 'Seller'], array_slice($leadTypes, 0, 2));

        $contactPickRes = $this->actingAs($this->admin)->withSession($session)->getJson('/api/salesforce/contact-picklists');
        $contactPickRes->assertStatus(200)
            ->assertJsonPath('fields.OwnerName.key', 'buyer_seller_name')
            ->assertJsonPath('fields.OwnerName.label', 'Buyer & Seller Name')
            ->assertJsonPath('fields.Lead_Type__c.key', 'lead_type')
            ->assertJsonPath('fields.Lead_Type__c.label', 'Lead Type');

        $contactOwners = array_column($contactPickRes->json('fields.OwnerName.values') ?? [], 'value');
        $this->assertContains('Hazel', $contactOwners);
        $this->assertContains('Ben', $contactOwners);
        $this->assertCount(1, array_filter($contactOwners, fn ($v) => strcasecmp((string) $v, 'hazel') === 0));

        $contactLeadTypes = array_column($contactPickRes->json('fields.Lead_Type__c.values') ?? [], 'value');
        $this->assertSame(['Buyer', 'Seller'], $contactLeadTypes);

        $recRes = $this->actingAs($this->admin)->withSession($session)->getJson('/api/salesforce/recipients?type=all');
        $recRes->assertStatus(200);
        $byId = collect($recRes->json())->keyBy('id');
        $this->assertSame('Buyer', $byId['00QPICK000001']['lead_type'] ?? null);
        $this->assertSame('Seller', $byId['00QPICK000002']['Lead_Type__c'] ?? null);
        $this->assertSame('seller', $byId['003PICK000001']['lead_type'] ?? null);
        $this->assertSame('Buyer', $byId['003PICK000002']['Lead_Type__c'] ?? null);

        $viewRes = $this->actingAs($this->admin)->withSession($session)->get('/campaign/new');
        $viewRes->assertStatus(200);
        $viewRes->assertSee('Buyer &amp; Seller Name', false);
        $viewRes->assertSee('All Buyers &amp; Sellers', false);
        $viewRes->assertSee('>Lead Type<', false);
        $viewRes->assertSee('All Lead Types', false);
        $viewRes->assertSee('>Buyer<', false);
        $viewRes->assertSee('>Seller<', false);
        $viewRes->assertSee('id="btn-filter-lead-type"', false);
        $viewRes->assertSee('All Countries', false);
        $viewRes->assertSee('Thomas');
        $viewRes->assertSee('Jason');
        $viewRes->assertSee('Hazel');
        $viewRes->assertSee('Ben');
        $viewRes->assertDontSee('>Deal Category<', false);
        $viewRes->assertDontSee('>Region<', false);
        $viewRes->assertDontSee('All Categories', false);
        $viewRes->assertDontSee('All Regions', false);
        $viewRes->assertDontSee('id="btn-filter-category"', false);
        $viewRes->assertDontSee('id="btn-filter-region"', false);
    }
}
