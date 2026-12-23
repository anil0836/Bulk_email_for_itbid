<?php

use App\Http\Controllers\Admin\AdminRolePermissionController;
use App\Http\Controllers\Admin\SalesforceAccountAdminController;
use App\Http\Controllers\Admin\SalesforceContactAdminController;
use App\Http\Controllers\Admin\SalesforceLeadAdminController;
use App\Http\Controllers\Admin\EmailSuppressionAdminController;
use App\Http\Controllers\Admin\EmailSuppressionImportController;
use App\Http\Controllers\Admin\SalesforceSfUserAdminController;
use App\Http\Controllers\Admin\SalesforceUserAdminController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LeadContactUploadController;
use App\Http\Controllers\ManagerController;
use App\Http\Controllers\PublicAttachmentController;
use App\Http\Controllers\RepliesController;
use App\Http\Controllers\PabblyWebhookController;
use App\Http\Controllers\SignatureController;
use App\Http\Controllers\SimulatorController;
use App\Http\Controllers\TemplateSignatureController;
use App\Http\Controllers\TrackingController;
use Illuminate\Support\Facades\Route;

// --- PUBLIC AUTHENTICATION ROUTES ---
Route::get('/wa/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/wa/login', [AuthController::class, 'login'])->name('login.post');
Route::get('/logout', [AuthController::class, 'logout'])->name('logout');

// --- PUBLIC EMAIL TRACKING & WEBHOOK ROUTES ---
Route::get('/track/open/{token}', [TrackingController::class, 'trackOpen'])->name('track_open');
Route::get('/track/click/{token}', [TrackingController::class, 'trackClick'])->name('track_click');
Route::match(['get', 'post'], '/track/unsubscribe/{token}', [TrackingController::class, 'trackUnsubscribe'])->name('track_unsubscribe');
Route::post('/api/simulator/trigger-webhook', [SimulatorController::class, 'apiTriggerWebhook'])->name('provider_webhook');
Route::post('/api/webhooks/pabbly', [PabblyWebhookController::class, 'handleWebhook'])->name('pabbly.webhook');

// --- PUBLIC ATTACHMENT DOWNLOAD ROUTES (ACCESSIBLE WITHOUT AUTHENTICATION) ---
Route::middleware(['throttle:60,1'])->group(function () {
    Route::get('/attachments/download/{token}', [PublicAttachmentController::class, 'download'])
        ->name('attachments.public.download');

    // Legacy route kept outside auth for backward-compatibility with previously dispatched emails
    Route::get('/download/attachment/{campaign_id}/{filename}', [CampaignController::class, 'downloadAttachment'])
        ->name('download_attachment');
});

// --- AUTHENTICATED WEB UI ROUTES ---
Route::middleware(['app_auth'])->group(function () {
    // Dashboard (Strictly governed by dashboard.view)
    Route::middleware(['permission:dashboard.view'])->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard_view');
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    });

    // Create Campaign Routes (Strictly governed by independent campaign.create permission; no Bulk Email bypass)
    Route::middleware(['permission:campaign.create'])->group(function () {
        Route::get('/campaign/new', [CampaignController::class, 'createView'])->name('campaign_create_view');
        Route::get('/campaign/create', [CampaignController::class, 'createView']);
    });

    // Bulk Email Routes (Strictly governed by bulk-mail.view permission)
    Route::middleware(['permission:bulk-mail.view'])->group(function () {
        Route::get('/campaign/bulk', [CampaignController::class, 'bulkEmailView'])->name('campaign_bulk_view');
        Route::get('/campaign/sample-csv', [CampaignController::class, 'downloadSampleCsv'])->name('campaign.sample_csv');
    });

    // My Campaigns List & Detailed Reports
    Route::middleware(['permission:campaigns.view'])->group(function () {
        Route::get('/campaign/list', [CampaignController::class, 'listView'])->name('campaign_list_view');
    });
    Route::middleware(['permission:campaign.reports'])->group(function () {
        Route::get('/campaign/{campaign_id}', [CampaignController::class, 'detailView'])->name('campaign_detail_view');
    });

    // Upload Lead & Contact (CSV / Excel)
    Route::get('/upload-lead-contact', [LeadContactUploadController::class, 'index'])->name('leads_contacts.upload.index');
    Route::post('/upload-lead-contact', [LeadContactUploadController::class, 'upload'])->name('leads_contacts.upload.store');
    Route::get('/upload-lead-contact/template', [LeadContactUploadController::class, 'downloadTemplate'])->name('leads_contacts.upload.template');

    // Signatures UI & Management
    Route::middleware(['permission:signatures.manage'])->group(function () {
        Route::get('/signatures', [SignatureController::class, 'index'])->name('signatures.index');
        Route::post('/signatures', [SignatureController::class, 'store'])->name('signatures.store');
        Route::get('/signatures/{id}', [SignatureController::class, 'show'])->name('signatures.show');
        Route::put('/signatures/{id}', [SignatureController::class, 'update'])->name('signatures.update');
        Route::delete('/signatures/{id}', [SignatureController::class, 'destroy'])->name('signatures.destroy');
        Route::post('/signatures/{id}/default', [SignatureController::class, 'setDefault'])->name('signatures.default');
    });

    // Inbound Replies
    Route::middleware(['permission:inbound-replies.view'])->group(function () {
        Route::get('/replies', [RepliesController::class, 'index'])->name('replies_view');
    });

    // Developer & Testing Simulator
    Route::middleware(['permission:bulk-mail.manage|infrastructure.manage'])->group(function () {
        Route::get('/simulator', [SimulatorController::class, 'index'])->name('simulator_view');
    });

    // Team Management (Strictly permission-driven; no implicit role-name bypass)
    Route::middleware(['permission:team-campaigns.view'])->group(function () {
        Route::get('/manager/campaigns', [ManagerController::class, 'campaignsView'])->name('team_campaigns_view');
    });

    // Users & Limits
    Route::middleware(['permission:users.manage'])->group(function () {
        Route::get('/admin/users', [AdminController::class, 'usersView'])->name('admin_users_view');
    });

    // IPs & Domains Infrastructure
    Route::middleware(['permission:infrastructure.manage'])->group(function () {
        Route::get('/admin/infrastructure', [AdminController::class, 'infrastructureView'])->name('admin_infrastructure_view');
    });

    // Local Salesforce / CRM Records Directory (Read-Only)
    Route::middleware(['permission:crm-directory.view'])->group(function () {
        Route::get('/admin/salesforce-leads', [SalesforceLeadAdminController::class, 'index'])->name('admin.salesforce_leads.index');
        Route::get('/admin/salesforce-leads/sync-status', [SalesforceLeadAdminController::class, 'syncStatus'])->name('admin.salesforce_leads.status');
        Route::get('/admin/salesforce-leads/{lead}', [SalesforceLeadAdminController::class, 'show'])->name('admin.salesforce_leads.show');

        Route::get('/admin/salesforce-accounts', [SalesforceAccountAdminController::class, 'index'])->name('admin.salesforce_accounts.index');
        Route::get('/admin/salesforce-accounts/sync-status', [SalesforceAccountAdminController::class, 'syncStatus'])->name('admin.salesforce_accounts.status');

        Route::get('/admin/salesforce-contacts', [SalesforceContactAdminController::class, 'index'])->name('admin.salesforce_contacts.index');
        Route::get('/admin/salesforce-contacts/sync-status', [SalesforceContactAdminController::class, 'syncStatus'])->name('admin.salesforce_contacts.status');

        Route::get('/admin/salesforce-users', [SalesforceUserAdminController::class, 'index'])->name('admin.salesforce_users.index');
        Route::get('/admin/salesforce-users/sync-status', [SalesforceUserAdminController::class, 'syncStatus'])->name('admin.salesforce_users.status');

        Route::get('/admin/salesforce-sf-users', [SalesforceSfUserAdminController::class, 'index'])->name('admin.salesforce_sf_users.index');
        Route::get('/admin/salesforce-sf-users/sync-status', [SalesforceSfUserAdminController::class, 'syncStatus'])->name('admin.salesforce_sf_users.status');
    });

    // Role & Permission Management (Spatie)
    Route::middleware(['permission:roles.manage'])->group(function () {
        Route::get('/admin/roles-permissions', [AdminRolePermissionController::class, 'index'])->name('admin.roles.index');
        Route::get('/api/admin/roles-permissions', [AdminRolePermissionController::class, 'apiData'])->name('api.admin.roles_permissions');
        Route::post('/api/admin/roles/{role}/permissions', [AdminRolePermissionController::class, 'syncRolePermissions'])->name('api.admin.roles.sync_permissions');
        Route::post('/api/admin/roles', [AdminRolePermissionController::class, 'createRole'])->name('api.admin.roles.create');
        Route::post('/api/admin/permissions', [AdminRolePermissionController::class, 'createPermission'])->name('api.admin.permissions.create');
        Route::delete('/api/admin/permissions/{permission}', [AdminRolePermissionController::class, 'deletePermission'])->name('api.admin.permissions.delete');
        Route::post('/api/admin/users/{user}/assign-role', [AdminRolePermissionController::class, 'assignUserRole'])->name('api.admin.users.assign_role');
        Route::post('/api/admin/users/{user}/direct-permissions', [AdminRolePermissionController::class, 'syncUserDirectPermissions'])->name('api.admin.users.direct_permissions');
        Route::post('/api/admin/roles-permissions/reset-cache', [AdminRolePermissionController::class, 'resetCache'])->name('api.admin.roles.reset_cache');
    });

    // Global Email Suppression & Compliance Management (Independent view/create/import/resubscribe)
    Route::middleware(['permission:email-suppressions.view'])->group(function () {
        Route::get('/admin/email-suppressions', [EmailSuppressionAdminController::class, 'index'])->name('admin.suppressions.index');
        Route::get('/admin/email-suppressions/export', [EmailSuppressionAdminController::class, 'export'])->name('admin.suppressions.export');
        Route::get('/admin/email_suppressions', [EmailSuppressionAdminController::class, 'index']);
        Route::get('/admin/email_suppressions/export', [EmailSuppressionAdminController::class, 'export']);
    });
    Route::middleware(['permission:email-suppressions.create'])->group(function () {
        Route::post('/admin/email-suppressions', [EmailSuppressionAdminController::class, 'store'])->name('admin.suppressions.store');
        Route::post('/admin/email_suppressions', [EmailSuppressionAdminController::class, 'store']);
    });
    Route::middleware(['permission:email-suppressions.resubscribe'])->group(function () {
        Route::post('/admin/email-suppressions/{id}/resubscribe', [EmailSuppressionAdminController::class, 'resubscribe'])->name('admin.suppressions.resubscribe');
        Route::post('/admin/email_suppressions/{id}/resubscribe', [EmailSuppressionAdminController::class, 'resubscribe']);
    });
    Route::middleware(['permission:email-suppressions.import'])->group(function () {
        Route::get('/admin/email-suppressions/import', [EmailSuppressionImportController::class, 'showImportForm'])->name('admin.suppressions.import');
        Route::post('/admin/email-suppressions/import', [EmailSuppressionImportController::class, 'importCsv'])->name('admin.suppressions.import.post');
        Route::get('/admin/email-suppressions/sample-csv', [EmailSuppressionImportController::class, 'downloadSample'])->name('admin.suppressions.sample');
        Route::get('/admin/email_suppressions/import', [EmailSuppressionImportController::class, 'showImportForm']);
        Route::post('/admin/email_suppressions/import', [EmailSuppressionImportController::class, 'importCsv']);
        Route::get('/admin/email_suppressions/sample-csv', [EmailSuppressionImportController::class, 'downloadSample']);
    });

    // --- AUTHENTICATED JSON API ENDPOINTS ---
    // Dashboard APIs
    Route::middleware(['permission:dashboard.view'])->group(function () {
        Route::get('/api/dashboard/stats', [DashboardController::class, 'apiStats'])->name('api.dashboard.stats');
        Route::get('/api/dashboard/recipient-list', [DashboardController::class, 'apiRecipientList'])->name('api.dashboard.recipient_list');
        Route::post('/api/dashboard/sync-pabbly-bounces', [DashboardController::class, 'apiSyncPabblyBounces'])
            ->middleware('throttle:6,1')
            ->name('api.dashboard.sync_pabbly_bounces');
    });

    // CRM & Campaign Compose APIs (Strictly governed by campaign.create)
    Route::middleware(['permission:campaign.create'])->group(function () {
        Route::get('/api/salesforce/recipients', [CampaignController::class, 'apiRecipients'])->name('api.salesforce.recipients');
        Route::get('/api/salesforce/campaign-recipients', [CampaignController::class, 'apiRecipients'])->name('api.salesforce.campaign_recipients');
        Route::get('/api/salesforce/lead-picklists', [CampaignController::class, 'apiLeadPicklists'])->name('api.salesforce.lead_picklists');
        Route::get('/api/salesforce/contact-picklists', [CampaignController::class, 'apiContactPicklists'])->name('api.salesforce.contact_picklists');
    });

    // Bulk Email CSV Parse API (Strictly governed by bulk-mail.create)
    Route::middleware(['permission:bulk-mail.create'])->group(function () {
        Route::post('/api/campaign/parse-csv', [CampaignController::class, 'apiParseCsv'])->name('api.campaign.parse_csv');
    });

    // Validation & Sending (Route gate + strict payload-mode validation in CampaignController)
    Route::middleware(['permission:bulk-mail.create|campaign.create'])->group(function () {
        Route::post('/api/campaign/validate', [CampaignController::class, 'apiValidate'])->name('api.campaign.validate');
    });
    Route::middleware(['permission:bulk-mail.send|campaign.create'])->group(function () {
        Route::post('/api/campaign/send', [CampaignController::class, 'apiSend'])->name('api.campaign.send');
    });

    Route::middleware(['permission:campaign.reports'])->group(function () {
        Route::get('/api/campaign/{campaign_id}', [CampaignController::class, 'apiDetail'])->name('api.campaign.detail');
        Route::get('/api/campaign/{campaign_id}/preview', [CampaignController::class, 'apiRenderedPreview'])->name('api.campaign.preview_rendered');
    });

    Route::middleware(['permission:dashboard.view|campaigns.view|campaign.reports'])->group(function () {
        Route::get('/api/campaigns/dropdown', [CampaignController::class, 'apiDropdown'])->name('api.campaigns.dropdown');
    });

    Route::middleware(['permission:team-campaigns.approve'])->group(function () {
        Route::post('/api/campaign/approve', [CampaignController::class, 'apiApprove'])->name('api.campaign.approve');
    });

    Route::middleware(['permission:bulk-mail.send|campaign.create|team-campaigns.approve'])->group(function () {
        Route::post('/api/campaigns/process-due', [CampaignController::class, 'apiProcessDueQueue'])
            ->name('api.campaigns.process_due');
        Route::post('/api/campaign/{campaign_id}/process-queued', [CampaignController::class, 'apiProcessQueued'])
            ->name('api.campaign.process_queued');
        Route::post('/api/campaign/{campaign_id}/queue-runner/pause', [CampaignController::class, 'apiPauseQueueRunner'])
            ->name('api.campaign.pause_queue');
        Route::post('/api/campaign/{campaign_id}/queue-runner/release', [CampaignController::class, 'apiReleaseQueueRunner'])
            ->name('api.campaign.release_queue');
    });

    // Inbound Replies API
    Route::middleware(['permission:inbound-replies.view'])->group(function () {
        Route::get('/api/replies', [RepliesController::class, 'apiReplies'])->name('api.replies');
    });

    // Templates, Signatures, and Compose Support APIs
    Route::middleware(['permission:signatures.manage|bulk-mail.view|bulk-mail.create|bulk-mail.send|campaign.create'])->group(function () {
        Route::get('/api/signatures', [TemplateSignatureController::class, 'apiSignatures'])->name('api.signatures');
    });
    Route::middleware(['permission:signatures.manage'])->group(function () {
        Route::post('/api/signatures', [TemplateSignatureController::class, 'apiSignatures']);
        Route::delete('/api/signatures/{sig_id}', [TemplateSignatureController::class, 'apiDeleteSignature'])->name('api.signatures.delete');
    });

    Route::middleware(['permission:templates.manage|bulk-mail.view|bulk-mail.create|bulk-mail.send|campaign.create'])->group(function () {
        Route::get('/api/templates', [TemplateSignatureController::class, 'apiTemplates'])->name('api.templates');
        Route::get('/api/templates/{tmpl_id}', [TemplateSignatureController::class, 'apiGetTemplate'])->name('api.templates.show');
    });
    Route::middleware(['permission:templates.manage'])->group(function () {
        Route::post('/api/templates', [TemplateSignatureController::class, 'apiTemplates']);
        Route::put('/api/templates/{tmpl_id}', [TemplateSignatureController::class, 'apiUpdateTemplate'])->name('api.templates.update');
        Route::delete('/api/templates/{tmpl_id}', [TemplateSignatureController::class, 'apiDeleteTemplate'])->name('api.templates.delete');
    });

    Route::middleware(['permission:bulk-mail.view|bulk-mail.create|bulk-mail.send|campaign.create'])->group(function () {
        Route::get('/api/campaign/merge-fields', [TemplateSignatureController::class, 'apiMergeFields'])->name('api.campaign.merge_fields');
        Route::post('/api/campaign/preview', [TemplateSignatureController::class, 'apiPreview'])->name('api.campaign.preview');
        Route::get('/api/sending-domains', [TemplateSignatureController::class, 'apiSendingDomains'])->name('api.sending_domains');
        Route::get('/api/user/assigned-settings', [TemplateSignatureController::class, 'apiUserAssignedSettings'])->name('api.user.assigned_settings');
    });

    // Manager APIs (Strictly governed by team-campaigns.view)
    Route::middleware(['permission:team-campaigns.view'])->group(function () {
        Route::get('/api/manager/campaigns', [ManagerController::class, 'apiCampaigns'])->name('api.manager.campaigns');
        Route::get('/api/manager/team-members', [ManagerController::class, 'apiTeamMembers'])->name('api.manager.team_members');
    });

    // Users & Admin Infrastructure APIs
    Route::middleware(['permission:users.manage'])->group(function () {
        Route::match(['get', 'post', 'put', 'delete'], '/api/admin/users', [AdminController::class, 'apiUsers'])->name('api.admin.users');
        Route::get('/api/admin/managers', [AdminController::class, 'apiManagers'])->name('api.admin.managers');
    });
    Route::middleware(['permission:users.manage|roles.manage'])->group(function () {
        Route::get('/api/admin/audit-logs', [AdminController::class, 'apiAuditLogs'])->name('api.admin.audit_logs');
    });
    Route::middleware(['permission:infrastructure.manage|users.manage'])->group(function () {
        Route::get('/api/admin/servers', [AdminController::class, 'apiServers'])->name('api.admin.servers');
        Route::get('/api/admin/domains', [AdminController::class, 'apiDomains'])->name('api.admin.domains');
    });
    Route::middleware(['permission:infrastructure.manage'])->group(function () {
        Route::match(['post', 'put', 'delete'], '/api/admin/servers', [AdminController::class, 'apiServers']);
        Route::match(['post', 'put', 'delete'], '/api/admin/domains', [AdminController::class, 'apiDomains']);
        Route::match(['get', 'post'], '/api/admin/crm-settings', [AdminController::class, 'apiCrmSettings'])->name('api.admin.crm_settings');
    });

    // Simulator APIs
    Route::middleware(['permission:bulk-mail.manage|infrastructure.manage'])->group(function () {
        Route::match(['get', 'post'], '/api/simulator/salesforce-records', [SimulatorController::class, 'apiSalesforceRecords'])->name('api.simulator.salesforce_records');
        Route::post('/api/simulator/update-salesforce', [SimulatorController::class, 'apiUpdateSalesforce'])->name('api.simulator.update_salesforce');
        Route::post('/api/simulator/inbound-reply', [SimulatorController::class, 'apiInboundReply'])->name('api.simulator.inbound_reply');
        Route::post('/api/simulator/clear-cache', [SimulatorController::class, 'apiClearCache'])->name('api.simulator.clear_cache');
    });
});
