<?php

namespace Tests\Feature;

use App\Models\SalesforceContact;
use App\Models\SalesforceLead;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CampaignRecipientsPaginationAndSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected array $adminSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->adminSession = [
            'user_id' => $this->admin->id,
            'role' => $this->admin->role,
            'username' => $this->admin->username,
            'email' => $this->admin->email,
        ];
    }

    public function test_paginated_api_recipients_slices_across_leads_and_contacts_cleanly(): void
    {
        $now = Carbon::now();
        for ($i = 1; $i <= 5; $i++) {
            SalesforceLead::create([
                'salesforce_id' => "00QPAG00000{$i}",
                'name' => "Lead {$i}",
                'email' => "lead{$i}@example.com",
                'lead_type' => $i % 2 === 0 ? 'Supplier' : 'Buyer',
                'country' => $i <= 3 ? 'United States' : 'Germany',
                'salesforce_updated_at' => $now->copy()->subMinutes($i),
            ]);
        }

        for ($i = 1; $i <= 4; $i++) {
            SalesforceContact::create([
                'salesforce_id' => "003PAG00000{$i}",
                'name' => "Contact {$i}",
                'email' => "contact{$i}@example.com",
                'lead_type' => 'Buyer',
                'mailing_country' => $i <= 2 ? 'United States' : 'India',
                'salesforce_updated_at' => $now->copy()->subMinutes($i),
            ]);
        }

        // Page 1: 4 items -> 4 leads
        $p1 = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&page=1&per_page=4');
        $p1->assertStatus(200)
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 4)
            ->assertJsonPath('meta.total', 9)
            ->assertJsonPath('meta.leads_total', 5)
            ->assertJsonPath('meta.contacts_total', 4)
            ->assertJsonPath('meta.has_more', true);
        $this->assertCount(4, $p1->json('data'));

        // Page 2: 4 items -> remaining 1 lead + 3 contacts
        $p2 = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&page=2&per_page=4');
        $p2->assertStatus(200)
            ->assertJsonPath('meta.has_more', true);
        $this->assertCount(4, $p2->json('data'));
        $this->assertSame(['Lead', 'Contact', 'Contact', 'Contact'], array_column($p2->json('data'), 'object_type'));

        // Page 3: remaining 1 contact
        $p3 = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&page=3&per_page=4');
        $p3->assertStatus(200)
            ->assertJsonPath('meta.has_more', false);
        $this->assertCount(1, $p3->json('data'));
        $this->assertSame('Contact', $p3->json('data.0.object_type'));

        // Verify all 9 unique IDs returned across pages without duplicates or gaps
        $allIds = array_merge(
            array_column($p1->json('data'), 'id'),
            array_column($p2->json('data'), 'id'),
            array_column($p3->json('data'), 'id')
        );
        $this->assertCount(9, array_unique($allIds));
    }

    public function test_paginated_server_filters_lead_type_country_search_and_ids_only(): void
    {
        SalesforceLead::create([
            'salesforce_id' => '00QFILT000001',
            'name' => 'Alpha Buyer Lead',
            'email' => 'alpha@usbuyer.com',
            'lead_type' => 'Buyer',
            'country' => 'United States',
        ]);
        SalesforceLead::create([
            'salesforce_id' => '00QFILT000002',
            'name' => 'Beta Raw Supplier Lead',
            'email' => 'beta@desupplier.com',
            'lead_type' => null,
            'country' => 'Germany',
            'raw_data' => ['Lead_Type__c' => 'Supplier'],
        ]);
        SalesforceContact::create([
            'salesforce_id' => '003FILT000001',
            'name' => 'Gamma Buyer Contact',
            'email' => 'gamma@usbuyer.com',
            'lead_type' => 'Buyer',
            'mailing_country' => 'United States',
        ]);

        // Filter Buyer + United States
        $res = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&lead_types[]=Buyer&countries[]=United%20States');
        $res->assertStatus(200)
            ->assertJsonPath('meta.total', 2);
        $ids = array_column($res->json('data'), 'id');
        $this->assertEqualsCanonicalizing(['00QFILT000001', '003FILT000001'], $ids);

        // Filter Supplier from raw_data fallback
        $supRes = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&lead_types[]=Supplier');
        $supRes->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
        $this->assertSame('00QFILT000002', $supRes->json('data.0.id'));

        // ids_only=1 with search
        $idsRes = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1&ids_only=1&search=usbuyer.com');
        $idsRes->assertStatus(200)
            ->assertJsonPath('total', 2);
        $this->assertEqualsCanonicalizing(['00QFILT000001', '003FILT000001'], $idsRes->json('ids'));
    }

    public function test_api_recipients_handles_missing_relation_tables_and_malformed_utf8(): void
    {
        $now = Carbon::now();
        DB::table('salesforce_leads')->insert([
            'salesforce_id' => '00QUTF8000001',
            'name' => "Bad UTF8 \xB1\x31 Lead",
            'email' => 'badutf8@example.com',
            'company' => "Acme \xC3\x28 Corp",
            'status' => 'New',
            'is_converted' => 0,
            'owner_verification_status' => 'verified',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Drop optional Salesforce relation tables to verify schema guards prevent 500 errors
        Schema::dropIfExists('salesforce_accounts');
        Schema::dropIfExists('salesforce_users');
        Schema::dropIfExists('salesforce_sf_users');

        $res = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->getJson('/api/salesforce/recipients?paginated=1');

        $res->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', '00QUTF8000001');
    }

    public function test_campaign_new_view_includes_paginated_recipients_controls(): void
    {
        $res = $this->actingAs($this->admin)->withSession($this->adminSession)
            ->get('/campaign/new');

        $res->assertStatus(200);
        $res->assertSee('id="recipient-pagination-bar"', false);
        $res->assertSee('id="btn-load-more-recipients"', false);
        $res->assertSee('id="btn-select-all-matching"', false);
        $res->assertSee('debouncedFilterRecipients()', false);
    }
}
