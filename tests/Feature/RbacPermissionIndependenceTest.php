<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\SalesforceLead;
use App\Models\SendingDomain;
use App\Models\Server;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RbacPermissionIndependenceTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $manager;
    protected User $lineManager;
    protected User $employee;

    protected Role $adminRole;
    protected Role $managerRole;
    protected Role $lineManagerRole;
    protected Role $employeeRole;

    protected Server $server;
    protected SendingDomain $domain;
    protected SalesforceLead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->adminRole = Role::where('name', 'Admin')->firstOrFail();
        $this->managerRole = Role::where('name', 'Manager')->firstOrFail();
        $this->employeeRole = Role::where('name', 'Employee')->firstOrFail();
        $this->lineManagerRole = Role::whereIn('name', ['Line Manager', 'line_manager'])->firstOrFail();

        $this->server = Server::create([
            'name' => 'Primary SMTP',
            'host' => 'smtp.example.com',
            'port' => 587,
            'sending_ip' => '127.0.0.1',
            'is_active' => true,
        ]);

        $this->domain = SendingDomain::create([
            'domain_name' => 'mailer-test.example.com',
            'status' => 'enabled',
            'server_id' => $this->server->id,
            'is_default' => true,
            'rate_limit_per_hour' => 1000,
        ]);

        $this->admin = User::create([
            'emp_id' => 'EMP-ADMIN-1',
            'username' => 'rbac_admin',
            'name' => 'RBAC Admin',
            'email' => 'rbac_admin@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'daily_limit' => 5000,
        ]);
        $this->admin->syncRoles([$this->adminRole->name]);

        $this->manager = User::create([
            'emp_id' => 'EMP-MGR-1',
            'username' => 'rbac_manager',
            'name' => 'RBAC Manager',
            'email' => 'rbac_manager@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'manager',
            'daily_limit' => 2000,
        ]);
        $this->manager->syncRoles([$this->managerRole->name]);

        $this->lineManager = User::create([
            'emp_id' => 'EMP-LM-1',
            'username' => 'rbac_linemgr',
            'name' => 'RBAC Line Manager',
            'email' => 'rbac_linemgr@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'line_manager',
            'manager_id' => $this->manager->id,
            'daily_limit' => 1500,
        ]);
        $this->lineManager->syncRoles([$this->lineManagerRole->name]);

        $this->employee = User::create([
            'emp_id' => 'EMP-USER-1',
            'username' => 'rbac_employee',
            'name' => 'RBAC Employee',
            'email' => 'rbac_employee@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'user',
            'manager_id' => $this->lineManager->id,
            'daily_limit' => 1000,
        ]);
        $this->employee->syncRoles([$this->employeeRole->name]);

        $this->lead = SalesforceLead::create([
            'salesforce_id' => '00QRBAC000001',
            'first_name' => 'Sam',
            'last_name' => 'Prospect',
            'name' => 'Sam Prospect',
            'email' => 'sam.prospect@example.com',
            'company' => 'Prospect Corp',
            'owner_id' => $this->manager->username,
            'owner_email' => $this->manager->email,
            'has_opted_out_of_email' => false,
            'is_converted' => false,
        ]);
    }

    private function asUser(User $user): self
    {
        return $this->actingAs($user)->withSession([
            'user_id' => $user->id,
            'username' => $user->username,
            'email' => $user->email,
        ]);
    }

    private function syncRoleViaApi(Role $role, array $permissions): void
    {
        $res = $this->asUser($this->admin)->postJson("/api/admin/roles/{$role->id}/permissions", [
            'permissions' => $permissions,
        ]);
        $res->assertStatus(200)->assertJson(['success' => true]);
    }

    /**
     * Scenario 1: Bulk Email Only (with legacy bulk-mail/campaign.new aliases still unable to escalate).
     */
    public function test_scenario_1_bulk_email_only_blocks_create_campaign_for_manager_line_manager_and_employee(): void
    {
        $targets = [
            [$this->manager, $this->managerRole],
            [$this->lineManager, $this->lineManagerRole],
            [$this->employee, $this->employeeRole],
        ];

        foreach ($targets as [$actor, $role]) {
            // Enable Bulk Email + Dashboard (even keep legacy aliases enabled to prove NO bypass)
            // Keep campaign.create DISABLED
            $this->syncRoleViaApi($role, [
                'dashboard.view',
                'bulk-mail.view',
                'bulk-mail.create',
                'bulk-mail.send',
                'bulk-mail',
                'campaign.new',
                '/campaign/new',
            ]);

            // Bulk Email UI + API work cleanly
            $bulkPage = $this->asUser($actor)->get('/campaign/bulk');
            $bulkPage->assertStatus(200);
            $bulkPage->assertSee('Verify & Dispatch');
            $bulkPage->assertSee('Confirm Dispatch');

            // Sidebar & Dashboard hide Create Campaign link cleanly
            $bulkPage->assertDontSee(route('campaign_create_view'), false);
            $dash = $this->asUser($actor)->get('/dashboard');
            $dash->assertStatus(200);
            $dash->assertDontSee('New Campaign');
            $dash->assertSee('Bulk Email');

            $this->asUser($actor)->get('/campaign/sample-csv')->assertStatus(200);
            $this->asUser($actor)->getJson('/api/sending-domains')->assertStatus(200);

            $csvFile = UploadedFile::fake()->createWithContent('list.csv', "email\nclient@example.com\n");
            $this->asUser($actor)->postJson('/api/campaign/parse-csv', ['file' => $csvFile])->assertStatus(200);

            $this->asUser($actor)->postJson('/api/campaign/validate', [
                'source_mode' => 'bulk',
                'recipient_emails' => ['bulk1@example.com'],
            ])->assertStatus(200);

            $this->asUser($actor)->postJson('/api/campaign/send', [
                'source_mode' => 'bulk',
                'subject' => 'Bulk Only Test',
                'body' => '<p>Bulk body</p>',
                'sending_domain' => 'mailer-test.example.com',
                'from_address' => 'sender@mailer-test.example.com',
                'recipient_emails' => ['bulk1@example.com'],
            ])->assertStatus(200);

            // Create Campaign URL, CRM endpoints, and CRM payloads MUST ALL return 403
            $this->asUser($actor)->get('/campaign/new')->assertStatus(403);
            $this->asUser($actor)->get('/campaign/create')->assertStatus(403);
            $this->asUser($actor)->get('/campaign/new?mode=paste')->assertStatus(403);
            $this->asUser($actor)->getJson('/api/salesforce/recipients')->assertStatus(403);
            $this->asUser($actor)->getJson('/api/salesforce/campaign-recipients')->assertStatus(403);
            $this->asUser($actor)->getJson('/api/salesforce/lead-picklists')->assertStatus(403);
            $this->asUser($actor)->getJson('/api/salesforce/contact-picklists')->assertStatus(403);

            $this->asUser($actor)->postJson('/api/campaign/validate', [
                'source_mode' => 'crm',
                'recipient_ids' => [$this->lead->salesforce_id],
            ])->assertStatus(403);

            $this->asUser($actor)->postJson('/api/campaign/send', [
                'source_mode' => 'crm',
                'subject' => 'Sneak CRM Campaign',
                'body' => '<p>Unauthorized</p>',
                'sending_domain' => 'mailer-test.example.com',
                'from_address' => 'sender@mailer-test.example.com',
                'recipient_ids' => [$this->lead->salesforce_id],
            ])->assertStatus(403);
        }
    }

    /**
     * Scenario 2: Create Campaign Only blocks all Bulk Email routes, CSV parsing, and bulk payloads.
     */
    public function test_scenario_2_create_campaign_only_blocks_bulk_email(): void
    {
        $this->syncRoleViaApi($this->managerRole, [
            'dashboard.view',
            'campaign.create',
        ]);

        // Create Campaign page & CRM endpoints succeed
        $createPage = $this->asUser($this->manager)->get('/campaign/new');
        $createPage->assertStatus(200);
        $createPage->assertSee('Configure Recipients');
        $createPage->assertDontSee('id="paste-pane"', false);
        $createPage->assertDontSee(route('campaign_bulk_view'), false);

        $this->asUser($this->manager)->getJson('/api/salesforce/recipients')->assertStatus(200);

        $this->asUser($this->manager)->postJson('/api/campaign/validate', [
            'source_mode' => 'crm',
            'recipient_ids' => [$this->lead->salesforce_id],
        ])->assertStatus(200);

        $this->asUser($this->manager)->postJson('/api/campaign/send', [
            'source_mode' => 'crm',
            'subject' => 'CRM Campaign Allowed',
            'body' => '<p>CRM Content</p>',
            'sending_domain' => 'mailer-test.example.com',
            'from_address' => 'sender@mailer-test.example.com',
            'recipient_ids' => [$this->lead->salesforce_id],
        ])->assertStatus(200);

        // Bulk Email module & raw bulk payloads MUST be rejected with 403
        $this->asUser($this->manager)->get('/campaign/bulk')->assertStatus(403);
        $this->asUser($this->manager)->get('/campaign/sample-csv')->assertStatus(403);
        $this->asUser($this->manager)->get('/campaign/new?mode=paste')->assertStatus(200); // forces mode='crm', no paste-pane rendered!

        $csvFile = UploadedFile::fake()->createWithContent('list.csv', "email\nclient@example.com\n");
        $this->asUser($this->manager)->postJson('/api/campaign/parse-csv', ['file' => $csvFile])->assertStatus(403);

        $this->asUser($this->manager)->postJson('/api/campaign/validate', [
            'source_mode' => 'bulk',
            'recipient_emails' => ['bulk@example.com'],
        ])->assertStatus(403);

        $this->asUser($this->manager)->postJson('/api/campaign/send', [
            'source_mode' => 'bulk',
            'subject' => 'Sneak Bulk Send',
            'body' => '<p>No perm</p>',
            'sending_domain' => 'mailer-test.example.com',
            'from_address' => 'sender@mailer-test.example.com',
            'recipient_emails' => ['bulk@example.com'],
        ])->assertStatus(403);
    }

    /**
     * Scenario 3 & 4: Both Enabled works; Both Disabled blocks everything cleanly.
     */
    public function test_scenario_3_and_4_both_enabled_vs_both_disabled(): void
    {
        // Scenario 3: Both enabled for Line Manager
        $this->syncRoleViaApi($this->lineManagerRole, [
            'dashboard.view',
            'bulk-mail.view',
            'bulk-mail.create',
            'bulk-mail.send',
            'campaign.create',
        ]);

        $this->asUser($this->lineManager)->get('/campaign/bulk')->assertStatus(200);
        $this->asUser($this->lineManager)->get('/campaign/new')->assertStatus(200);
        $this->asUser($this->lineManager)->postJson('/api/campaign/validate', [
            'recipient_emails' => ['a@example.com'],
        ])->assertStatus(200);
        $this->asUser($this->lineManager)->postJson('/api/campaign/validate', [
            'recipient_ids' => [$this->lead->salesforce_id],
        ])->assertStatus(200);

        // Scenario 4: Both disabled for Line Manager
        $this->syncRoleViaApi($this->lineManagerRole, ['dashboard.view']);

        $dash = $this->asUser($this->lineManager)->get('/dashboard');
        $dash->assertStatus(200);
        $dash->assertDontSee(route('campaign_create_view'), false);
        $dash->assertDontSee(route('campaign_bulk_view'), false);

        $this->asUser($this->lineManager)->get('/campaign/bulk')->assertStatus(403);
        $this->asUser($this->lineManager)->get('/campaign/new')->assertStatus(403);
        $this->asUser($this->lineManager)->getJson('/api/salesforce/recipients')->assertStatus(403);
        $this->asUser($this->lineManager)->postJson('/api/campaign/validate', ['recipient_emails' => ['a@example.com']])->assertStatus(403);
        $this->asUser($this->lineManager)->postJson('/api/campaign/send', ['recipient_emails' => ['a@example.com']])->assertStatus(403);
    }

    /**
     * Scenario 5: Within-module granularity (View != Compose != Send; View Campaigns != Reports; View Team != Approve).
     */
    public function test_within_module_action_independence_and_illustrative_matrix(): void
    {
        // 1. Bulk View ONLY on Employee (Compose=No, Send=No)
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'bulk-mail.view']);

        $bulkPage = $this->asUser($this->employee)->get('/campaign/bulk');
        $bulkPage->assertStatus(200);
        $bulkPage->assertSee('View-Only Access');
        $bulkPage->assertSee('Compose Restricted');

        $csvFile = UploadedFile::fake()->createWithContent('list.csv', "email\nclient@example.com\n");
        $this->asUser($this->employee)->postJson('/api/campaign/parse-csv', ['file' => $csvFile])->assertStatus(403);
        $this->asUser($this->employee)->postJson('/api/campaign/validate', ['recipient_emails' => ['x@example.com']])->assertStatus(403);
        $this->asUser($this->employee)->postJson('/api/campaign/send', [
            'subject' => 'Test',
            'body' => 'Body',
            'recipient_emails' => ['x@example.com'],
        ])->assertStatus(403);

        // 2. Bulk View + Compose (Send=No)
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'bulk-mail.view', 'bulk-mail.create']);

        $composePage = $this->asUser($this->employee)->get('/campaign/bulk');
        $composePage->assertStatus(200);
        $composePage->assertSee('Verify Recipients');
        $composePage->assertSee('Dispatch Restricted');
        $composePage->assertDontSee('Confirm Dispatch');

        $this->asUser($this->employee)->postJson('/api/campaign/validate', ['recipient_emails' => ['x@example.com']])->assertStatus(200);
        $this->asUser($this->employee)->postJson('/api/campaign/send', [
            'subject' => 'Blocked Send',
            'body' => 'Body',
            'sending_domain' => 'mailer-test.example.com',
            'from_address' => 'sender@mailer-test.example.com',
            'recipient_emails' => ['x@example.com'],
        ])->assertStatus(403);

        // 3. Campaigns View != Campaign Reports
        $ownCampaign = Campaign::create([
            'id' => 'camp-own-001',
            'user_id' => $this->employee->id,
            'subject' => 'Employee History',
            'body' => '<p>Test</p>',
            'sending_domain' => 'mailer-test.example.com',
            'from_address' => 'sender@mailer-test.example.com',
            'reply_to' => 'reply@mailer-test.example.com',
            'status' => 'completed',
            'total_requested' => 1,
            'total_approved' => 1,
        ]);

        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'campaigns.view']);
        $listPage = $this->asUser($this->employee)->get('/campaign/list');
        $listPage->assertStatus(200);
        $listPage->assertDontSee('View Telemetry');
        $this->asUser($this->employee)->get("/campaign/{$ownCampaign->id}")->assertStatus(403);
        $this->asUser($this->employee)->getJson("/api/campaign/{$ownCampaign->id}")->assertStatus(403);

        // 4. Manager team-campaigns.view != team-campaigns.approve (no implicit approval by role name!)
        $pendingCamp = Campaign::create([
            'id' => 'camp-pend-001',
            'user_id' => $this->employee->id,
            'manager_user_id' => $this->manager->id,
            'line_manager_id' => $this->lineManager->id,
            'current_approver_id' => $this->lineManager->id,
            'status' => 'pending_line_manager',
            'subject' => 'Needs Approval',
            'body' => '<p>Body</p>',
            'sending_domain' => 'mailer-test.example.com',
            'from_address' => 'sender@mailer-test.example.com',
            'reply_to' => 'reply@mailer-test.example.com',
            'total_requested' => 1,
            'total_approved' => 1,
        ]);

        $this->syncRoleViaApi($this->lineManagerRole, ['dashboard.view', 'team-campaigns.view']);
        $this->asUser($this->lineManager)->get('/manager/campaigns')->assertStatus(200);
        $this->asUser($this->lineManager)->getJson('/api/manager/campaigns')->assertStatus(200);
        $this->asUser($this->lineManager)->postJson('/api/campaign/approve', [
            'campaign_id' => $pendingCamp->id,
            'decision' => 'approve',
        ])->assertStatus(403);
    }

    /**
     * Scenario 6 & 7: Dynamic Live Permission Revocation, Immediate Enforcement Without Restart,
     * and Persistence Across Logout & Re-Login.
     */
    public function test_scenario_6_and_7_dynamic_revocation_immediate_effect_and_persistence_after_relogin(): void
    {
        // Grant Create Campaign to Employee
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'campaign.create']);

        // Login via real HTTP login endpoint
        $loginRes = $this->post('/login', [
            'email' => $this->employee->email,
            'password' => 'secret123',
        ]);
        $loginRes->assertRedirect();

        // While logged in, Employee accesses /campaign/new -> 200 OK
        $this->asUser($this->employee)->get('/campaign/new')->assertStatus(200);

        // Admin revokes campaign.create in live DB via Role & Permission API
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'bulk-mail.view']);

        // Subsequent request by ALREADY-AUTHENTICATED Employee immediately returns 403 (no logout/restart needed)
        $this->asUser($this->employee)->get('/campaign/new')->assertStatus(403);

        // Sidebar and page also reflect revoked state immediately
        $dashAfter = $this->asUser($this->employee)->get('/dashboard');
        $dashAfter->assertStatus(200);
        $dashAfter->assertDontSee(route('campaign_create_view'), false);

        // Logout & Login again -> permission state remains persisted across session cycle
        $this->asUser($this->employee)->get('/logout')->assertRedirect(route('login'));
        $relogin = $this->post('/login', [
            'email' => $this->employee->email,
            'password' => 'secret123',
        ]);
        $relogin->assertRedirect();
        $this->get('/campaign/new')->assertStatus(403);
        $this->get('/campaign/bulk')->assertStatus(200);
    }

    /**
     * Scenario 8 & 9: Role Reassignment, Legacy Role Sync, Direct User Permission Overrides & Admin Protections.
     */
    public function test_scenario_8_and_9_role_reassignment_direct_overrides_and_admin_lockout_protection(): void
    {
        $this->syncRoleViaApi($this->managerRole, ['dashboard.view', 'team-campaigns.view', 'campaign.create']);
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'bulk-mail.view']);

        // 1. Reassign rbac_manager -> Employee via API (must replace, NOT accumulate Manager + Employee)
        $reassignRes = $this->asUser($this->admin)->postJson("/api/admin/users/{$this->manager->id}/assign-role", [
            'role' => 'Employee',
        ]);
        $reassignRes->assertStatus(200)->assertJson(['success' => true]);

        $this->manager->refresh();
        $this->assertEquals('user', $this->manager->role);
        $this->assertEquals(['Employee'], $this->manager->getRoleNames()->values()->all());

        // Formerly-manager user immediately loses Manager permissions on next request
        $this->asUser($this->manager)->get('/manager/campaigns')->assertStatus(403);
        $this->asUser($this->manager)->get('/campaign/new')->assertStatus(403);
        $this->asUser($this->manager)->get('/campaign/bulk')->assertStatus(200);

        // 2. Direct user permission override visibility & cleanup (Scenario 9 / Direct User Conflict)
        $this->employee->givePermissionTo('campaign.create');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Direct permission surfaces in Roles & Permissions API
        $dataRes = $this->asUser($this->admin)->getJson('/api/admin/roles-permissions');
        $dataRes->assertStatus(200);
        $empPayload = collect($dataRes->json('users'))->firstWhere('id', $this->employee->id);
        $this->assertContains('campaign.create', $empPayload['direct_permissions']);

        // Direct permission still grants /campaign/new even when Employee role lacks it
        $this->asUser($this->employee)->get('/campaign/new')->assertStatus(200);

        // Clearing direct permission override via API revokes access immediately
        $clearRes = $this->asUser($this->admin)->postJson("/api/admin/users/{$this->employee->id}/direct-permissions", [
            'permissions' => [],
        ]);
        $clearRes->assertStatus(200)->assertJson(['success' => true, 'direct_permissions' => []]);
        $this->asUser($this->employee)->get('/campaign/new')->assertStatus(403);

        // 3. Dynamic non-admin administrative delegation vs protection
        $this->asUser($this->admin)->get('/admin/roles-permissions')->assertStatus(200);
        $this->asUser($this->employee)->get('/admin/roles-permissions')->assertStatus(403);
        $this->asUser($this->employee)->get('/admin/users')->assertStatus(403);

        // Grant ONLY users.manage to Employee -> Users page allowed, Roles & Infra remain 403!
        $this->syncRoleViaApi($this->employeeRole, ['dashboard.view', 'users.manage']);
        $this->asUser($this->employee)->get('/admin/users')->assertStatus(200);
        $this->asUser($this->employee)->getJson('/api/admin/users')->assertStatus(200);
        $this->asUser($this->employee)->get('/admin/roles-permissions')->assertStatus(403);
        $this->asUser($this->employee)->get('/admin/infrastructure')->assertStatus(403);
        $this->asUser($this->employee)->get('/admin/email-suppressions')->assertStatus(403);
        $this->asUser($this->employee)->get('/admin/salesforce-leads')->assertStatus(403);

        // 4. Admin Role lockout protections
        $this->asUser($this->admin)->postJson("/api/admin/roles/{$this->adminRole->id}/permissions", [
            'permissions' => [],
        ])->assertStatus(403);

        // Last Admin cannot be demoted
        $this->asUser($this->admin)->postJson("/api/admin/users/{$this->admin->id}/assign-role", [
            'role' => 'Employee',
        ])->assertStatus(422);
    }
}
