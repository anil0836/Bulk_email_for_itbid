<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\CampaignMember;
use App\Models\RecipientLog;
use App\Models\SalesforceAccount;
use App\Models\SalesforceContact;
use App\Models\SalesforceLead;
use App\Models\SendingDomain;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CampaignProcessingService;
use App\Services\SalesforceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CampaignController extends Controller
{
    /**
     * Per-instance schema column cache for recipient queries.
     *
     * @var array<string, array<string, int>>
     */
    protected array $tableColumnsCache = [];

    public function __construct(
        protected SalesforceService $sfService,
        protected AuditService $auditService,
        protected CampaignProcessingService $processingService
    ) {}

    /**
     * Show create campaign view.
     */
    public function createView(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->can('campaign.create')) {
            abort(403, 'Unauthorized. You do not have permission to create campaigns.');
        }

        $requestedMode = $request->query('mode', 'crm');
        $mode = ($requestedMode === 'paste' && $user->can('bulk-mail.create')) ? 'paste' : 'crm';
        $leadResult = $this->sfService->getLeadPicklists();
        $leadPicklists = $leadResult['success'] ? ($leadResult['fields'] ?? []) : [];
        $contactResult = $this->sfService->getContactPicklists();
        $contactPicklists = $contactResult['success'] ? ($contactResult['fields'] ?? []) : [];

        return view('campaigns.create', compact('mode', 'leadPicklists', 'contactPicklists'));
    }

    /**
     * Show bulk email view (paste raw list mode).
     */
    public function bulkEmailView(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->can('bulk-mail.view')) {
            abort(403, 'Unauthorized. You do not have permission to access the bulk email workspace.');
        }

        $mode = 'paste';
        $leadPicklists = [];
        $contactPicklists = [];

        return view('campaigns.create', compact('mode', 'leadPicklists', 'contactPicklists'));
    }

    /**
     * Show list of all sent and pending campaigns of the user account.
     */
    public function listView(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->can('campaigns.view')) {
            abort(403, 'Unauthorized. You do not have permission to view campaigns.');
        }

        $this->processingService->promoteDueScheduledCampaigns();

        // Fetch campaigns belonging to this user account
        $campaigns = Campaign::where('user_id', $user->id)
            ->with(['approver:id,username,name', 'currentApprover:id,username,name', 'rejecter:id,username,name'])
            ->orderByRaw("CASE WHEN status IN ('pending_approval', 'pending_line_manager', 'pending_manager') THEN 0 ELSE 1 END")
            ->orderBy('created_at', 'desc')
            ->get();

        return view('campaigns.list', [
            'campaigns' => $campaigns,
            'user' => $user,
        ]);
    }

    /**
     * Show campaign detail / audit view.
     */
    public function detailView(string $campaignId)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->can('campaign.reports')) {
            abort(403, 'Unauthorized. You do not have permission to view campaign reports.');
        }

        if (!Campaign::where('id', $campaignId)->exists()) {
            abort(404, 'Campaign not found.');
        }

        $campaign = Campaign::accessibleBy($user)->find($campaignId);
        if (!$campaign) {
            abort(403, 'Unauthorized access to campaign report.');
        }

        // Fetch accessible campaigns for the interactive sidebar
        $sidebarCampaigns = Campaign::accessibleBy($user)
            ->with('user:id,username,name')
            ->orderByRaw("CASE WHEN status IN ('pending_approval', 'pending_line_manager', 'pending_manager') THEN 0 ELSE 1 END")
            ->orderBy('created_at', 'desc')
            ->get();

        return view('campaigns.detail', [
            'campaign_id' => $campaignId,
            'campaignId' => $campaignId,
            'sidebarCampaigns' => $sidebarCampaigns,
        ]);
    }

    /**
     * Interactive Pre-Send Validation API.
     */
    public function apiValidate(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $recipientIds = $request->input('recipient_ids', []);
        $recipientEmails = $request->input('recipient_emails', []);
        $sourceMode = strtolower(trim((string) $request->input('source_mode', '')));
        $appUsername = $user->username ?: 'admin';

        if (!empty($recipientIds) && !$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required to validate CRM recipients.'], 403);
        }

        if (!empty($recipientEmails) && !$user->can('bulk-mail.create')) {
            return response()->json(['error' => 'Unauthorized. Bulk Email Compose permission required to validate bulk email recipients.'], 403);
        }

        if ($sourceMode === 'crm' && !$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required.'], 403);
        }

        if (in_array($sourceMode, ['bulk', 'paste', 'csv'], true) && !$user->can('bulk-mail.create')) {
            return response()->json(['error' => 'Unauthorized. Bulk Email Compose permission required.'], 403);
        }

        if (!$user->can('campaign.create') && !$user->can('bulk-mail.create')) {
            return response()->json(['error' => 'Unauthorized. You do not have permission to compose or validate recipients.'], 403);
        }

        if (empty($recipientIds) && empty($recipientEmails)) {
            return response()->json(['error' => 'No recipients selected or emails pasted.'], 400);
        }

        $approved = [];
        $blockedReasons = [
            'EMAIL_OPT_OUT' => [],
            'GLOBAL_SUPPRESSION' => [],
            'DIFFERENT_OWNER' => [],
            'INVALID_EMAIL' => [],
            'INACTIVE_RECORD' => [],
            'MISSING_CONSENT' => [],
        ];
        $duplicates = [];
        $seenEmails = [];

        // 1. Process explicitly selected IDs
        foreach ($recipientIds as $recId) {
            [$isEligible, $reason, $record] = $this->sfService->checkRecipientEligibility($recId, $appUsername);

            if (!$record) {
                $blockedReasons['INVALID_EMAIL'][] = [
                    'id' => $recId,
                    'name' => 'Unknown',
                    'email' => 'N/A',
                    'record_type' => 'Unknown',
                    'owner_verification_status' => 'unverified',
                ];
                continue;
            }

            $recEmail = trim((string) ($record['email'] ?? ''));
            $recName = !empty($record['name']) ? $record['name'] : trim(($record['first_name'] ?? '') . ' ' . ($record['last_name'] ?? ''));

            if ($recEmail !== '' && isset($seenEmails[$recEmail])) {
                $duplicates[] = [
                    'id' => $recId,
                    'name' => $recName,
                    'email' => $recEmail,
                    'record_type' => $record['object_type'] ?? 'Lead',
                    'owner_verification_status' => $record['owner_verification_status'] ?? 'verified',
                ];
                continue;
            }

            if ($recEmail !== '') {
                $seenEmails[$recEmail] = true;
            }

            $recordSummary = [
                'id' => $record['id'],
                'local_id' => $record['local_id'] ?? null,
                'name' => $recName,
                'email' => $recEmail,
                'company' => $record['company'] ?? '',
                'record_type' => $record['object_type'] ?? 'Lead',
                'owner_id' => $record['owner_id'] ?? '',
                'salesforce_owner_id' => $record['salesforce_owner_id'] ?? ($record['owner_id'] ?? null),
                'prime_owner_id' => $record['prime_owner_id'] ?? null,
                'owner_name' => $record['owner_name'] ?? '',
                'owner_email' => $record['owner_email'] ?? '',
                'owner_verification_status' => $record['owner_verification_status'] ?? 'verified',
                'last_owner_verified_at' => $record['last_owner_verified_at'] ?? null,
            ];

            if ($isEligible) {
                $approved[] = $recordSummary;
            } else {
                $blockedReasons[$reason][] = $recordSummary;
            }
        }

        // 2. Process pasted raw email list / CSV upload (Checks ONLY suppressed and duplicate, NO CRM verification)
        foreach ($recipientEmails as $rawEmail) {
            $email = trim($rawEmail);
            if (empty($email)) {
                continue;
            }

            $normalizedEmail = strtolower($email);

            if (isset($seenEmails[$normalizedEmail])) {
                $duplicates[] = [
                    'id' => 'N/A',
                    'name' => 'Duplicate Entry',
                    'email' => $email,
                    'record_type' => 'Raw',
                    'owner_verification_status' => 'verified',
                ];
                continue;
            }

            // Direct Global Suppression Check for CSV / raw entries
            if (\App\Models\GlobalSuppression::isSuppressed($normalizedEmail)) {
                $seenEmails[$normalizedEmail] = true;
                $blockedReasons['GLOBAL_SUPPRESSION'][] = [
                    'id' => 'N/A',
                    'name' => 'Suppressed Recipient',
                    'email' => $email,
                    'record_type' => 'Raw',
                    'owner_verification_status' => 'verified',
                ];
                continue;
            }

            // Basic email format check
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $seenEmails[$normalizedEmail] = true;
                $blockedReasons['INVALID_EMAIL'][] = [
                    'id' => 'N/A',
                    'name' => 'Invalid Email Address',
                    'email' => $email,
                    'record_type' => 'Raw',
                    'owner_verification_status' => 'unverified',
                ];
                continue;
            }

            $seenEmails[$normalizedEmail] = true;

            $recordSummary = [
                'id' => 'RAW_' . substr(md5($normalizedEmail), 0, 15),
                'local_id' => null,
                'name' => $email,
                'email' => $email,
                'company' => '',
                'record_type' => 'Raw',
                'owner_id' => $user->salesforce_id ?? $appUsername,
                'salesforce_owner_id' => $user->salesforce_id ?? null,
                'prime_owner_id' => null,
                'owner_name' => $user->name ?? $appUsername,
                'owner_email' => $user->email ?? '',
                'owner_verification_status' => 'verified',
                'last_owner_verified_at' => Carbon::now(),
            ];

            $approved[] = $recordSummary;
        }

        $totalBlocked = array_sum(array_map('count', $blockedReasons)) + count($duplicates);

        return response()->json([
            'total_selected' => count($recipientIds) + count($recipientEmails),
            'total_approved' => count($approved),
            'total_blocked' => $totalBlocked,
            'approved' => $approved,
            'blocked_by_reason' => $blockedReasons,
            'duplicates' => $duplicates,
        ]);
    }

    /**
     * Submit and Queue / Schedule Outbound Campaign API.
     */
    public function apiSend(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $recipientIds = $request->input('recipient_ids', []);
        $recipientEmails = $request->input('recipient_emails', []);
        $sourceMode = strtolower(trim((string) $request->input('source_mode', '')));

        if (!empty($recipientIds) && !$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required to launch CRM campaigns.'], 403);
        }

        if (!empty($recipientEmails) && !$user->can('bulk-mail.send')) {
            return response()->json(['error' => 'Unauthorized. Bulk Email Send permission required to send bulk emails.'], 403);
        }

        if ($sourceMode === 'crm' && !$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required.'], 403);
        }

        if (in_array($sourceMode, ['bulk', 'paste', 'csv'], true) && !$user->can('bulk-mail.send')) {
            return response()->json(['error' => 'Unauthorized. Bulk Email Send permission required.'], 403);
        }

        if (!$user->can('bulk-mail.send') && !$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. You do not have permission to send campaigns or bulk emails.'], 403);
        }

        $userId = $user->id;
        $appUsername = $user->username;
        $userRole = $user->effectiveRoleSlug();
        $userEmail = trim((string) ($user->email ?: session('email')));

        $subject = $request->input('subject');
        $body = $request->input('body');
        $sendingDomain = $request->input('sending_domain');
        $fromAddress = $request->input('from_address');
        $requestedReplyTo = trim((string) $request->input('reply_to'));

        // Dynamic Reply-To resolution:
        // For regular users, reply-to dynamically binds to current user's email ID (e.g. ben@b2bexportsllc.com).
        // Admins can optionally specify a custom reply-to if explicitly provided.
        if ($user->isAdminRole()) {
            $replyTo = !empty($requestedReplyTo) ? $requestedReplyTo : config('pabbly.reply_to', 'support@b2bexportsllc.com');
        } else {
            $replyTo = !empty($userEmail) ? $userEmail : (!empty($requestedReplyTo) ? $requestedReplyTo : config('pabbly.reply_to', 'support@b2bexportsllc.com'));
        }
        $attachments = $request->input('attachments', []);
        $scheduleTime = $request->input('scheduled_at');
        $templateId = $request->input('template_id');
        $signatureId = $request->input('signature_id');

        $signatureSnapshot = null;
        if ($signatureId) {
            $sig = \App\Models\UserSignature::where('id', $signatureId)->where('user_id', $userId)->first();
            if ($sig) {
                $signatureSnapshot = $sig->renderHtml();
            }
        }

        // 1. Daily limit validation check (rolling 24h)
        $dailyLimit = $user->daily_limit ?? 1000;
        $sentLast24h = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->where('campaigns.user_id', $userId)
            ->where('campaigns.created_at', '>=', Carbon::now()->subHours(24))
            ->where('recipient_logs.decision', 'approved')
            ->count();

        $newRecipientsCount = count($recipientIds) + count($recipientEmails);
        if ($sentLast24h + $newRecipientsCount > $dailyLimit) {
            return response()->json([
                'error' => "Daily sending limit exceeded. You have sent/queued {$sentLast24h} emails in the last 24 hours. Your limit is {$dailyLimit}. Sending this campaign with {$newRecipientsCount} recipients would exceed your daily cap.",
            ], 400);
        }

        // 2. Sending domain & from_address auto-assignment / fallbacks
        if (!$sendingDomain) {
            if ($user->assigned_domain_id) {
                $domainModel = SendingDomain::find($user->assigned_domain_id);
                if ($domainModel) {
                    $sendingDomain = $domainModel->domain_name;
                }
            }
            if (!$sendingDomain) {
                $defaultDomain = SendingDomain::where('is_default', true)->first();
                $sendingDomain = $defaultDomain ? $defaultDomain->domain_name : config('pabbly.sending_domain', 'mailer-b2bexportsllc.com');
            }
        }

        if (!$fromAddress || (!app()->environment('testing') && in_array($fromAddress, [
            "{$appUsername}@{$sendingDomain}",
            'user@proitbuyer.com',
            'admin@proitbuyer.com',
            'rma@proitbuyer.com',
            'user@mailer-b2bexportsllc.com',
            'admin@mailer-b2bexportsllc.com',
        ]))) {
            $fromAddress = config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com');
        }

        if (!$replyTo) {
            $replyTo = !empty($userEmail) ? $userEmail : config('pabbly.reply_to', 'support@b2bexportsllc.com');
        }

        // 3. Schedule time validation (respects explicit scheduled_timezone, defaulting to app timezone)
        $scheduledDt = null;
        if ($scheduleTime) {
            try {
                $scheduleTimezone = trim((string) $request->input('scheduled_timezone', ''));
                $appTimezone = (string) config('app.timezone', 'UTC');
                $hasExplicitOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', trim((string) $scheduleTime));

                if ($hasExplicitOffset) {
                    $scheduledDt = Carbon::parse($scheduleTime)->setTimezone($appTimezone);
                } elseif ($scheduleTimezone !== '' && in_array($scheduleTimezone, timezone_identifiers_list(), true)) {
                    $scheduledDt = Carbon::parse($scheduleTime, $scheduleTimezone)->setTimezone($appTimezone);
                } else {
                    $scheduledDt = Carbon::parse($scheduleTime, $appTimezone)->setTimezone($appTimezone);
                }

                $now = Carbon::now($appTimezone);

                if ($scheduledDt->lte($now)) {
                    return response()->json(['error' => 'Scheduled time must be in the future.'], 400);
                }

                if ($scheduledDt->gt($now->copy()->addHours(24))) {
                    return response()->json(['error' => 'Scheduled time must be within 24 hours from now.'], 400);
                }

                $scheduleTime = $scheduledDt->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return response()->json(['error' => 'Invalid scheduled date/time format.'], 400);
            }
        }

        if (!$subject || !$body || !$sendingDomain || !$fromAddress || !$replyTo) {
            return response()->json(['error' => 'Required fields missing.'], 400);
        }

        if (empty($recipientIds) && empty($recipientEmails)) {
            return response()->json(['error' => 'No recipients selected or emails pasted.'], 400);
        }

        // 4. Confirmation-time recipient validation
        $approvedRecords = [];
        $blockedRecords = [];
        $seenEmails = [];
        $allowUncachedNetworkGeo = (count($recipientIds) + count($recipientEmails)) <= 10;

        foreach ($recipientIds as $recId) {
            [$isEligible, $reason, $record] = $this->sfService->checkRecipientEligibility($recId, $appUsername);
            if (!$record) {
                $blockedRecords[] = [$recId, 'INVALID_EMAIL', 'Lead', 'unknown_owner', 'unknown@invalid.com', null, null];
                continue;
            }

            $recEmail = trim((string) ($record['email'] ?? ''));
            $recObj = $record['object_type'] ?? 'Lead';
            $recOwner = $record['owner_id'] ?? 'unknown_owner';

            if ($recEmail !== '' && isset($seenEmails[$recEmail])) {
                $blockedRecords[] = [$recId, 'COMPLIANCE_RULE', $recObj, $recOwner, $recEmail, $record, null];
                continue;
            }
            if ($recEmail !== '') {
                $seenEmails[$recEmail] = true;
            }

            if ($isEligible) {
                if (empty($record['country']) && $recEmail !== '') {
                    $inferredGeo = $this->sfService->inferLocationFromEmailDomain($recEmail, true, $allowUncachedNetworkGeo);
                    if (!empty($inferredGeo['country'])) {
                        $record['country'] = $inferredGeo['country'];
                        $record['region'] = $record['region'] ?: ($inferredGeo['region'] ?? '');
                        $record['city'] = $record['city'] ?: ($inferredGeo['city'] ?? '');
                    }
                }
                $approvedRecords[] = $record;
            } else {
                $blockedRecords[] = [$recId, $reason, $recObj, $recOwner, $recEmail, $record, null];
            }
        }

        foreach ($recipientEmails as $rawEmail) {
            $email = trim($rawEmail);
            if (empty($email)) {
                continue;
            }

            $normalizedEmail = strtolower($email);

            if (isset($seenEmails[$normalizedEmail])) {
                $blockedRecords[] = ['N/A', 'COMPLIANCE_RULE', 'Contact', $appUsername, $email, ['name' => 'Duplicate Entry', 'email' => $email], null];
                continue;
            }

            if (\App\Models\GlobalSuppression::isSuppressed($normalizedEmail)) {
                $seenEmails[$normalizedEmail] = true;
                $blockedRecords[] = ['N/A', 'GLOBAL_SUPPRESSION', 'Contact', $appUsername, $email, ['name' => 'Suppressed Recipient', 'email' => $email], null];
                continue;
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $seenEmails[$normalizedEmail] = true;
                $blockedRecords[] = ['N/A', 'INVALID_EMAIL', 'Contact', $appUsername, $email, ['name' => 'Invalid Email Address', 'email' => $email], null];
                continue;
            }

            $seenEmails[$normalizedEmail] = true;
            $rawId = 'RAW_' . substr(md5($normalizedEmail), 0, 15);
            $matchedCrm = $this->sfService->getSalesforceRecordByEmail($email);
            $geoFallback = !empty($matchedCrm['country']) ? $matchedCrm : ($this->sfService->inferLocationFromEmailDomain($email, true, $allowUncachedNetworkGeo) ?? []);
            $approvedRecords[] = [
                'id' => $rawId,
                'local_id' => null,
                'name' => $email,
                'email' => $email,
                'company' => $matchedCrm['company'] ?? '',
                'object_type' => 'Contact',
                'country' => $geoFallback['country'] ?? '',
                'region' => $geoFallback['region'] ?? '',
                'city' => $geoFallback['city'] ?? '',
                'owner_id' => $user->salesforce_id ?? $appUsername,
                'salesforce_owner_id' => $user->salesforce_id ?? null,
                'prime_owner_id' => null,
                'owner_name' => $user->name ?? $appUsername,
                'owner_email' => $user->email ?? '',
                'owner_verification_status' => 'verified',
                'last_owner_verified_at' => Carbon::now(),
            ];
        }

        $campaignId = (string) Str::uuid();

        // 5. Determine Campaign Status via CampaignApprovalService
        $approvalService = app(\App\Services\CampaignApprovalService::class);
        $approvalState = $approvalService->determineInitialApprovalState($user);

        if (!empty($approvalState['error'])) {
            return response()->json([
                'error' => $approvalState['error'],
            ], 422);
        }

        $status = $approvalState['status'];
        if ($status === 'approved') {
            $status = $scheduleTime ? 'scheduled' : 'queued';
        }

        $currentApproverId = $approvalState['current_approver_id'];
        $lineManagerId = $approvalState['line_manager_id'];
        $managerUserId = $approvalState['manager_id'];

        // Resolve Team and Manager via TeamService
        $teamService = app(\App\Services\TeamService::class);
        $team = $teamService->resolveUserTeam($user);
        $managerInfo = $teamService->resolveTeamManager($team);
        $managerSfId = $managerInfo['salesforce_id'] ?? null;
        if (!$managerUserId) {
            $managerUserId = $managerInfo['local_user_id'] ?? null;
        }

        // Store physical uploaded attachment files if provided
        $savedAttachmentNames = [];
        $uploadedFilesToStore = [];
        $attachmentService = app(\App\Services\AttachmentService::class);

        if ($request->hasFile('attachment_files')) {
            $files = $request->file('attachment_files');
            if (!is_array($files)) {
                $files = [$files];
            }
            foreach ($files as $file) {
                if ($file && $file->isValid()) {
                    $originalName = $file->getClientOriginalName();
                    // Store in legacy directory for backward compatibility
                    $file->storeAs("attachments/{$campaignId}", $originalName, 'local');
                    $uploadedFilesToStore[] = $file;
                    $savedAttachmentNames[] = $originalName;
                }
            }
        }

        // Include any additional attachment filenames passed in payload
        if (!empty($attachments)) {
            $parsed = is_string($attachments) ? json_decode($attachments, true) : $attachments;
            if (is_array($parsed)) {
                foreach ($parsed as $name) {
                    if (!in_array($name, $savedAttachmentNames)) {
                        $savedAttachmentNames[] = $name;
                    }
                }
            }
        }

        $campaign = Campaign::create([
            'id' => $campaignId,
            'subject' => $subject,
            'body' => $body,
            'sending_domain' => $sendingDomain,
            'from_address' => $fromAddress,
            'reply_to' => $replyTo,
            'user_id' => $userId,
            'template_id' => $templateId,
            'signature_id' => $signatureId,
            'signature_snapshot' => $signatureSnapshot,
            'team' => $team,
            'manager_salesforce_id' => $managerSfId,
            'manager_user_id' => $managerUserId,
            'line_manager_id' => $lineManagerId,
            'current_approver_id' => $currentApproverId,
            'total_requested' => count($recipientIds) + count($recipientEmails),
            'total_approved' => count($approvedRecords),
            'total_blocked' => count($blockedRecords),
            'status' => $status,
            'scheduled_at' => $scheduleTime,
            'attachments' => json_encode($savedAttachmentNames),
        ]);

        // Store in secure private attachment storage with unguessable tokens now that campaign exists
        foreach ($uploadedFilesToStore as $file) {
            $attachmentService->storeUploadedFile($file, $campaign->id, $userId);
        }

        // Ensure all campaign attachments have EmailAttachment records with tokens
        foreach ($savedAttachmentNames as $attName) {
            $attachmentService->getOrCreateForCampaignFile($campaign, $attName, $userId);
        }

        // Record submission in Campaign Approval History
        $approvalService->recordSubmission($campaign, $user);

        // 6. Insert Campaign Members & logs for approved recipients
        $validatedTimestamp = Carbon::now();
        foreach ($approvedRecords as $rec) {
            $member = CampaignMember::create([
                'campaign_id' => $campaignId,
                'record_type' => $rec['object_type'] ?? 'Lead',
                'local_record_id' => $rec['local_id'] ?? null,
                'salesforce_record_id' => $rec['id'],
                'email' => $rec['email'] ?? null,
                'name' => !empty($rec['name']) ? $rec['name'] : trim(($rec['first_name'] ?? '') . ' ' . ($rec['last_name'] ?? '')),
                'company' => $rec['company'] ?? null,
                'salesforce_owner_id' => $rec['salesforce_owner_id'] ?? ($rec['owner_id'] ?? null),
                'prime_owner_id' => $rec['prime_owner_id'] ?? null,
                'owner_name' => $rec['owner_name'] ?? null,
                'owner_email' => $rec['owner_email'] ?? null,
                'owner_verification_status' => $rec['owner_verification_status'] ?? 'verified',
                'last_owner_verified_at' => !empty($rec['last_owner_verified_at']) ? Carbon::parse($rec['last_owner_verified_at']) : $validatedTimestamp,
                'status' => $status,
            ]);

            RecipientLog::create([
                'campaign_id' => $campaignId,
                'campaign_member_id' => $member->id,
                'email' => $rec['email'],
                'salesforce_record_id' => $rec['id'],
                'salesforce_object' => $rec['object_type'] ?? 'Lead',
                'record_owner_id' => $rec['owner_id'] ?? 'admin',
                'owner_verification_status' => $member->owner_verification_status,
                'decision' => 'approved',
                'delivery_status' => $status,
                'country' => !empty($rec['country']) ? $rec['country'] : null,
                'region' => !empty($rec['region']) ? $rec['region'] : null,
                'city' => !empty($rec['city']) ? $rec['city'] : null,
                'validated_at' => $validatedTimestamp,
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        // 7. Insert Campaign Members & logs for blocked recipients
        foreach ($blockedRecords as [$recId, $reason, $recObj, $recOwner, $recEmail, $recordData]) {
            $member = CampaignMember::create([
                'campaign_id' => $campaignId,
                'record_type' => $recObj ?: 'Lead',
                'local_record_id' => $recordData['local_id'] ?? null,
                'salesforce_record_id' => $recId,
                'email' => $recEmail,
                'name' => $recordData['name'] ?? 'Blocked Recipient',
                'company' => $recordData['company'] ?? null,
                'salesforce_owner_id' => $recOwner,
                'prime_owner_id' => $recordData['prime_owner_id'] ?? null,
                'owner_name' => $recordData['owner_name'] ?? null,
                'owner_email' => $recordData['owner_email'] ?? null,
                'owner_verification_status' => $recordData['owner_verification_status'] ?? 'unverified',
                'last_owner_verified_at' => $validatedTimestamp,
                'status' => 'blocked',
            ]);

            RecipientLog::create([
                'campaign_id' => $campaignId,
                'campaign_member_id' => $member->id,
                'email' => $recEmail,
                'salesforce_record_id' => $recId,
                'salesforce_object' => $recObj,
                'record_owner_id' => $recOwner,
                'owner_verification_status' => $member->owner_verification_status,
                'decision' => 'blocked',
                'decision_reason' => $reason,
                'delivery_status' => 'blocked',
                'country' => !empty($recordData['country']) ? $recordData['country'] : null,
                'region' => !empty($recordData['region']) ? $recordData['region'] : null,
                'city' => !empty($recordData['city']) ? $recordData['city'] : null,
                'validated_at' => $validatedTimestamp,
                'tracking_token' => (string) Str::uuid(),
            ]);
        }

        $this->auditService->logActivity(
            $userId,
            'Send Campaign',
            "Created campaign '{$subject}' (ID: {$campaignId}), status: {$status} with " . count($approvedRecords) . ' approved and ' . count($blockedRecords) . ' blocked recipients',
            $request->ip()
        );

        // 8. Immediately process initial batch if not scheduled, testing is not active, and campaign is fully approved
        if ($status === 'queued' && !app()->environment('testing') && $campaign->isFullyApproved()) {
            try {
                @set_time_limit(180);
                $this->processingService->processQueuedEmails(maxEmails: 3, maxExecutionSeconds: 15);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("[CampaignController] Immediate processing error: " . $e->getMessage());
            }
        }

        $approverUser = $currentApproverId ? User::find($currentApproverId) : null;
        $approverName = $approverUser ? ($approverUser->name ?: $approverUser->username) : null;
        $approvalStage = $approvalState['approval_stage'] ?? null;

        $msg = match ($approvalStage ?: $status) {
            'pending_line_manager' => "Campaign submitted successfully. Awaiting Line Manager ({$approverName}) approval.",
            'pending_manager' => "Campaign submitted successfully. Awaiting Manager ({$approverName}) approval.",
            'pending_approval' => "Campaign submitted successfully. Awaiting approval.",
            'queued' => 'Campaign created and queued for immediate dispatch.',
            'scheduled' => 'Campaign scheduled successfully.',
            default => "Campaign created with status: {$status}."
        };

        return response()->json([
            'success' => true,
            'campaign_id' => $campaignId,
            'status' => $status,
            'scheduled_at' => $scheduledDt ? $scheduledDt->toIso8601String() : null,
            'approval_stage' => $approvalStage,
            'current_approver_id' => $currentApproverId,
            'approver_name' => $approverName,
            'message' => $msg,
        ]);
    }

    /**
     * Fetch Campaign Detail JSON API.
     */
    public function apiDetail(string $campaignId)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (!$user->can('campaign.reports')) {
            return response()->json(['error' => 'Unauthorized. View Campaign Reports permission required.'], 403);
        }

        $campaignExists = Campaign::where('id', $campaignId)->exists();
        if (!$campaignExists) {
            return response()->json(['error' => 'Campaign not found'], 404);
        }

        $accessible = Campaign::accessibleBy($user)->where('id', $campaignId)->exists();
        if (!$accessible) {
            return response()->json(['error' => 'Unauthorized access to campaign.'], 403);
        }

        // Automatically promote this scheduled campaign to 'queued' once its scheduled time arrives
        $this->processingService->promoteDueScheduledCampaigns($campaignId);

        $campaignRow = DB::table('campaigns')
            ->join('users', 'campaigns.user_id', '=', 'users.id')
            ->leftJoin('users as approvers', 'campaigns.approved_by', '=', 'approvers.id')
            ->leftJoin('users as cur_app', 'campaigns.current_approver_id', '=', 'cur_app.id')
            ->leftJoin('users as line_mgr', 'campaigns.line_manager_id', '=', 'line_mgr.id')
            ->leftJoin('users as rejecters', 'campaigns.rejected_by', '=', 'rejecters.id')
            ->leftJoin('salesforce_users as sf_mgr', 'campaigns.manager_salesforce_id', '=', 'sf_mgr.salesforce_id')
            ->leftJoin('users as local_mgr', 'campaigns.manager_user_id', '=', 'local_mgr.id')
            ->where('campaigns.id', $campaignId)
            ->select(
                'campaigns.*',
                'users.username as creator_username',
                'users.name as creator_name',
                'users.email as creator_email',
                'users.manager_id',
                'users.emp_id as creator_emp_id',
                'approvers.username as approver_username',
                'approvers.name as approver_name',
                'cur_app.username as current_approver_username',
                'cur_app.name as current_approver_name',
                'line_mgr.username as line_manager_username',
                'line_mgr.name as line_manager_name',
                'rejecters.username as rejecter_username',
                'rejecters.name as rejecter_name',
                'sf_mgr.name as manager_sf_name',
                'sf_mgr.email as manager_sf_email',
                'local_mgr.username as manager_local_username'
            )
            ->first();

        $logs = RecipientLog::where('campaign_id', $campaignId)->get();
        $members = CampaignMember::with(['owner', 'primeOwner'])->where('campaign_id', $campaignId)->get();
        $approvals = DB::table('campaign_approvals')
            ->join('users', 'campaign_approvals.approver_id', '=', 'users.id')
            ->where('campaign_approvals.campaign_id', $campaignId)
            ->select('campaign_approvals.*', 'users.username as approver_username', 'users.name as approver_name')
            ->orderBy('campaign_approvals.created_at', 'asc')
            ->get();

        $attachmentDetails = \App\Models\EmailAttachment::where('campaign_id', $campaignId)->get()->map(function ($att) {
            return [
                'id' => $att->id,
                'original_filename' => $att->original_filename,
                'download_url' => $att->getDownloadUrl(),
                'file_size' => $att->file_size,
                'formatted_size' => $att->formatted_file_size,
                'mime_type' => $att->mime_type,
                'download_count' => $att->download_count,
                'is_available' => $att->isAvailable(),
            ];
        });

        // Resolve rendered preview for selected recipient (or default first available)
        $campaignModel = Campaign::with(['user'])->find($campaignId);
        $renderer = app(\App\Services\EmailRendererService::class);

        $selectedRecipient = null;
        $requestedLogId = request('recipient_log_id');

        if ($requestedLogId) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)->where('id', $requestedLogId)->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)
                ->whereIn('delivery_status', ['sent', 'delivered', 'opened'])
                ->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)
                ->where('decision', 'approved')
                ->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = CampaignMember::where('campaign_id', $campaignId)->first();
        }

        $renderedPreview = $campaignModel ? $renderer->render(
            $campaignModel,
            $selectedRecipient,
            $campaignModel->user,
            false
        ) : null;

        $appTz = (string) config('app.timezone', 'UTC');
        $campaignData = (array) $campaignRow;
        $campaignData['created_at_iso'] = $this->formatIsoTimestamp($campaignData['created_at'] ?? null);
        $campaignData['scheduled_at_iso'] = $this->formatIsoTimestamp($campaignData['scheduled_at'] ?? null);
        $campaignData['approval_at_iso'] = $this->formatIsoTimestamp($campaignData['approval_at'] ?? null);

        $scheduledCarbon = !empty($campaignRow->scheduled_at)
            ? Carbon::parse($campaignRow->scheduled_at, $appTz)
            : null;
        $isScheduleDue = ($campaignRow->status === 'scheduled')
            && ($scheduledCarbon === null || !$scheduledCarbon->isFuture());

        return response()->json([
            'campaign' => $campaignData,
            'recipient_logs' => $logs,
            'members' => $members,
            'approvals' => $approvals,
            'attachments_list' => $attachmentDetails,
            'rendered_preview' => $renderedPreview,
            'queue_runner' => $this->processingService->getQueueRunnerState($campaignId),
            'schedule_info' => [
                'is_scheduled' => $campaignRow->status === 'scheduled',
                'scheduled_at' => $campaignData['scheduled_at_iso'],
                'is_due' => $isScheduleDue,
                'seconds_until_due' => $scheduledCarbon && $scheduledCarbon->isFuture()
                    ? max(0, (int) Carbon::now()->diffInSeconds($scheduledCarbon, false))
                    : 0,
                'remaining_queued' => $this->processingService->countRemainingQueued($campaignId),
                'scheduled_pending' => $this->processingService->countScheduledPending($campaignId),
            ],
            'cron_status' => $this->processingService->getCronHealthStatus(),
        ]);
    }

    /**
     * Dedicated Recipient Preview API for Campaign Audit & Telemetry.
     */
    public function apiRenderedPreview(string $campaignId, Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (!$user->can('campaign.reports')) {
            return response()->json(['error' => 'Unauthorized. View Campaign Reports permission required.'], 403);
        }

        $campaign = Campaign::accessibleBy($user)->with(['user'])->find($campaignId);
        if (!$campaign) {
            return response()->json(['error' => 'Campaign not found or unauthorized'], 404);
        }

        $recipientLogId = $request->query('recipient_log_id');
        $selectedRecipient = null;

        if ($recipientLogId) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)->find($recipientLogId);
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)
                ->whereIn('delivery_status', ['sent', 'delivered', 'opened'])
                ->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)
                ->where('decision', 'approved')
                ->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = RecipientLog::where('campaign_id', $campaignId)->first();
        }

        if (!$selectedRecipient) {
            $selectedRecipient = CampaignMember::where('campaign_id', $campaignId)->first();
        }

        $renderer = app(\App\Services\EmailRendererService::class);
        $preview = $renderer->render($campaign, $selectedRecipient, $campaign->user, false);

        return response()->json([
            'success' => true,
            'preview' => $preview,
        ]);
    }

    /**
     * Fetch CRM recipients for Campaign Compose list from real tables (Leads, Contacts, Accounts).
     *
     * Supports both legacy full-array output and scalable server-side pagination/filtering
     * (when `paginated=1` or `page` is supplied).
     */
    public function apiRecipients(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        if (!$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required to access CRM recipients.'], 403);
        }

        $role = $user->isAdminRole() ? 'admin' : $user->effectiveRoleSlug();
        $username = $user->username;

        $type = $request->input('type', 'all');
        $search = trim((string) $request->input('search', ''));
        $leadTypes = $this->parseFilterList($request->input('lead_types'));
        $countries = $this->parseFilterList($request->input('countries'));
        $idsFilter = $this->parseFilterList($request->input('ids'), false);

        $isPaginated = $request->boolean('paginated') || $request->has('page');
        $idsOnly = $isPaginated && $request->boolean('ids_only');

        $requestedLimit = $request->input('limit');
        $limit = ($requestedLimit !== null && $requestedLimit !== '' && (int) $requestedLimit > 0)
            ? (int) $requestedLimit
            : null;
        $accountLimit = $limit ?? 1000;

        $includeLeads = in_array($type, ['all', 'Lead', 'lead', 'leads'], true) && Schema::hasTable('salesforce_leads');
        $includeContacts = in_array($type, ['all', 'Contact', 'contact', 'contacts'], true) && Schema::hasTable('salesforce_contacts');
        $includeAccounts = in_array($type, ['all', 'Account', 'account', 'accounts'], true) && Schema::hasTable('salesforce_accounts');

        $filters = [
            'search' => $search,
            'lead_types' => $leadTypes,
            'countries' => $countries,
            'ids' => $idsFilter,
        ];

        $hasUsersTable = Schema::hasTable('salesforce_users');
        $hasSfUsersTable = Schema::hasTable('salesforce_sf_users');
        $hasAccountsTable = Schema::hasTable('salesforce_accounts');

        if ($isPaginated) {
            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min(500, (int) $request->input('per_page', 200)));

            $leadsQuery = $includeLeads ? $this->buildLeadsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable) : null;
            $contactsQuery = $includeContacts ? $this->buildContactsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable, $hasAccountsTable) : null;
            // Accounts have no lead_type field; skip them when filtering by Lead Type
            $accountsQuery = ($includeAccounts && empty($leadTypes))
                ? $this->buildAccountsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable, $role, $username, $user)
                : null;

            if ($idsOnly) {
                $ids = [];
                if ($leadsQuery) {
                    $lCols = $this->tableColumnsMap('salesforce_leads');
                    $lIdSel = isset($lCols['salesforce_id']) ? ['l.id', 'l.salesforce_id'] : ['l.id'];
                    foreach ((clone $leadsQuery)->select($lIdSel)->cursor() as $row) {
                        $ids[] = !empty($row->salesforce_id) ? $row->salesforce_id : (string) $row->id;
                    }
                }
                if ($contactsQuery) {
                    $cCols = $this->tableColumnsMap('salesforce_contacts');
                    $cIdSel = isset($cCols['salesforce_id']) ? ['c.id', 'c.salesforce_id'] : ['c.id'];
                    foreach ((clone $contactsQuery)->select($cIdSel)->cursor() as $row) {
                        $ids[] = !empty($row->salesforce_id) ? $row->salesforce_id : (string) $row->id;
                    }
                }
                if ($accountsQuery) {
                    $aCols = $this->tableColumnsMap('salesforce_accounts');
                    $aIdSel = isset($aCols['salesforce_id']) ? ['a.id', 'a.salesforce_id'] : ['a.id'];
                    $accRows = (clone $accountsQuery)->select($aIdSel)->limit($accountLimit)->get();
                    foreach ($accRows as $row) {
                        $ids[] = !empty($row->salesforce_id) ? $row->salesforce_id : (string) $row->id;
                    }
                }

                return response()->json([
                    'ids' => $ids,
                    'total' => count($ids),
                ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
            }

            $leadsTotal = $leadsQuery ? (clone $leadsQuery)->count() : 0;
            $contactsTotal = $contactsQuery ? (clone $contactsQuery)->count() : 0;
            $accountsTotal = $accountsQuery ? min($accountLimit, (clone $accountsQuery)->count()) : 0;
            $total = $leadsTotal + $contactsTotal + $accountsTotal;

            $offset = ($page - 1) * $perPage;
            $remaining = $perPage;
            $results = [];

            if ($leadsQuery && $remaining > 0 && $offset < $leadsTotal) {
                $take = min($remaining, $leadsTotal - $offset);
                $rows = $leadsQuery->offset($offset)->limit($take)->get();
                foreach ($rows as $row) {
                    $results[] = $this->formatLeadRecipientRow($row);
                }
                $remaining -= $rows->count();
                $offset = 0;
            } else {
                $offset = max(0, $offset - $leadsTotal);
            }

            if ($contactsQuery && $remaining > 0 && $offset < $contactsTotal) {
                $take = min($remaining, $contactsTotal - $offset);
                $rows = $contactsQuery->offset($offset)->limit($take)->get();
                foreach ($rows as $row) {
                    $results[] = $this->formatContactRecipientRow($row);
                }
                $remaining -= $rows->count();
                $offset = 0;
            } else {
                $offset = max(0, $offset - $contactsTotal);
            }

            if ($accountsQuery && $remaining > 0 && $offset < $accountsTotal) {
                $take = min($remaining, $accountsTotal - $offset);
                $rows = $accountsQuery->offset($offset)->limit($take)->get();
                foreach ($rows as $row) {
                    $results[] = $this->formatAccountRecipientRow($row);
                }
            }

            return response()->json([
                'data' => $results,
                'meta' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'has_more' => (($page - 1) * $perPage + count($results)) < $total,
                    'leads_total' => $leadsTotal,
                    'contacts_total' => $contactsTotal,
                    'accounts_total' => $accountsTotal,
                ],
            ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
        }

        // Legacy unpaginated array mode (streams rows with cursor to minimize memory footprint)
        $results = [];

        if ($includeLeads) {
            $leadsQuery = $this->buildLeadsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable);
            if ($limit !== null) {
                $leadsQuery->limit($limit);
            }
            foreach ($leadsQuery->cursor() as $row) {
                $results[] = $this->formatLeadRecipientRow($row);
            }
        }

        if ($includeContacts) {
            $contactsQuery = $this->buildContactsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable, $hasAccountsTable);
            if ($limit !== null) {
                $contactsQuery->limit($limit);
            }
            foreach ($contactsQuery->cursor() as $row) {
                $results[] = $this->formatContactRecipientRow($row);
            }
        }

        if ($includeAccounts && empty($leadTypes)) {
            $accountsQuery = $this->buildAccountsRecipientQuery($filters, $hasUsersTable, $hasSfUsersTable, $role, $username, $user)
                ->limit($accountLimit);
            foreach ($accountsQuery->cursor() as $row) {
                $results[] = $this->formatAccountRecipientRow($row);
            }
        }

        return response()->json($results, 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Parse array or comma-separated filter query parameters safely.
     *
     * @return string[]
     */
    protected function parseFilterList(mixed $value, bool $lowercase = true): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $items = is_array($value) ? $value : explode(',', (string) $value);
        $cleaned = [];
        foreach ($items as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed === '') {
                continue;
            }
            $cleaned[] = $lowercase ? strtolower($trimmed) : $trimmed;
        }

        return array_values(array_unique($cleaned));
    }

    /**
     * Cache per-request column listings for CRM tables so missing columns never cause SQL 42S22.
     *
     * @return array<string, int>
     */
    protected function tableColumnsMap(string $table): array
    {
        if (!isset($this->tableColumnsCache[$table])) {
            $this->tableColumnsCache[$table] = Schema::hasTable($table)
                ? array_flip(Schema::getColumnListing($table))
                : [];
        }

        return $this->tableColumnsCache[$table];
    }

    /**
     * Select a column if it exists on the table, or fall back to NULL alias.
     */
    protected function selectColOrNull(string $alias, array $cols, string $column): mixed
    {
        if (isset($cols[$column])) {
            return "{$alias}.{$column}";
        }

        return DB::raw("NULL as {$column}");
    }

    /**
     * Build schema-safe query builder for Salesforce Leads recipients.
     */
    protected function buildLeadsRecipientQuery(array $filters, bool $hasUsersTable, bool $hasSfUsersTable)
    {
        $cols = $this->tableColumnsMap('salesforce_leads');
        $query = DB::table('salesforce_leads as l');

        $selects = [
            $this->selectColOrNull('l', $cols, 'id'),
            $this->selectColOrNull('l', $cols, 'salesforce_id'),
            $this->selectColOrNull('l', $cols, 'first_name'),
            $this->selectColOrNull('l', $cols, 'last_name'),
            $this->selectColOrNull('l', $cols, 'name'),
            $this->selectColOrNull('l', $cols, 'email'),
            $this->selectColOrNull('l', $cols, 'company'),
            $this->selectColOrNull('l', $cols, 'phone'),
            $this->selectColOrNull('l', $cols, 'mobile_phone'),
            $this->selectColOrNull('l', $cols, 'owner_id'),
            $this->selectColOrNull('l', $cols, 'prime_owner_id'),
            $this->selectColOrNull('l', $cols, 'owner_name'),
            $this->selectColOrNull('l', $cols, 'owner_email'),
            $this->selectColOrNull('l', $cols, 'owner_verification_status'),
            $this->selectColOrNull('l', $cols, 'last_owner_verified_at'),
            $this->selectColOrNull('l', $cols, 'status'),
            $this->selectColOrNull('l', $cols, 'Deal_Category__c'),
            $this->selectColOrNull('l', $cols, 'lead_type'),
            $this->selectColOrNull('l', $cols, 'industry'),
            $this->selectColOrNull('l', $cols, 'state'),
            $this->selectColOrNull('l', $cols, 'country'),
            $this->selectColOrNull('l', $cols, 'custom_owner'),
            $this->selectColOrNull('l', $cols, 'Custom_Owner__c'),
            $this->selectColOrNull('l', $cols, 'raw_data'),
        ];

        $this->attachOwnerJoins($query, 'l', $cols, $hasUsersTable, $hasSfUsersTable, $selects);
        $query->select($selects);

        $this->applyRecipientFilters($query, 'l', $cols, $filters, 'Lead');

        if (isset($cols['salesforce_updated_at'])) {
            $query->orderBy('l.salesforce_updated_at', 'desc');
        }
        $query->orderBy('l.id', 'desc');

        return $query;
    }

    /**
     * Build schema-safe query builder for Salesforce Contacts recipients.
     */
    protected function buildContactsRecipientQuery(array $filters, bool $hasUsersTable, bool $hasSfUsersTable, bool $hasAccountsTable)
    {
        $cols = $this->tableColumnsMap('salesforce_contacts');
        $query = DB::table('salesforce_contacts as c');

        $selects = [
            $this->selectColOrNull('c', $cols, 'id'),
            $this->selectColOrNull('c', $cols, 'salesforce_id'),
            $this->selectColOrNull('c', $cols, 'first_name'),
            $this->selectColOrNull('c', $cols, 'last_name'),
            $this->selectColOrNull('c', $cols, 'name'),
            $this->selectColOrNull('c', $cols, 'email'),
            $this->selectColOrNull('c', $cols, 'phone'),
            $this->selectColOrNull('c', $cols, 'mobile_phone'),
            $this->selectColOrNull('c', $cols, 'department'),
            $this->selectColOrNull('c', $cols, 'Deal_Category__c'),
            $this->selectColOrNull('c', $cols, 'lead_type'),
            $this->selectColOrNull('c', $cols, 'Region_Acc__c'),
            $this->selectColOrNull('c', $cols, 'mailing_state'),
            $this->selectColOrNull('c', $cols, 'mailing_country'),
            $this->selectColOrNull('c', $cols, 'owner_id'),
            $this->selectColOrNull('c', $cols, 'prime_owner_id'),
            $this->selectColOrNull('c', $cols, 'owner_name'),
            $this->selectColOrNull('c', $cols, 'owner_email'),
            $this->selectColOrNull('c', $cols, 'owner_verification_status'),
            $this->selectColOrNull('c', $cols, 'last_owner_verified_at'),
            $this->selectColOrNull('c', $cols, 'Custom_Owner__c'),
            $this->selectColOrNull('c', $cols, 'raw_data'),
        ];

        $hasAccountJoin = false;
        if ($hasAccountsTable && isset($cols['account_id'])) {
            $accCols = $this->tableColumnsMap('salesforce_accounts');
            if (isset($accCols['salesforce_id'], $accCols['name'])) {
                $query->leftJoin('salesforce_accounts as acc', 'c.account_id', '=', 'acc.salesforce_id');
                $selects[] = 'acc.name as rel_account_name';
                $hasAccountJoin = true;
            }
        }
        if (!$hasAccountJoin) {
            $selects[] = DB::raw('NULL as rel_account_name');
        }

        $this->attachOwnerJoins($query, 'c', $cols, $hasUsersTable, $hasSfUsersTable, $selects);
        $query->select($selects);

        $this->applyRecipientFilters($query, 'c', $cols, $filters, 'Contact', $hasAccountJoin);

        if (isset($cols['salesforce_updated_at'])) {
            $query->orderBy('c.salesforce_updated_at', 'desc');
        }
        $query->orderBy('c.id', 'desc');

        return $query;
    }

    /**
     * Build schema-safe query builder for Salesforce Accounts recipients.
     */
    protected function buildAccountsRecipientQuery(
        array $filters,
        bool $hasUsersTable,
        bool $hasSfUsersTable,
        string $role,
        string $username,
        User $user
    ) {
        $cols = $this->tableColumnsMap('salesforce_accounts');
        $query = DB::table('salesforce_accounts as a');

        $selects = [
            $this->selectColOrNull('a', $cols, 'id'),
            $this->selectColOrNull('a', $cols, 'salesforce_id'),
            $this->selectColOrNull('a', $cols, 'name'),
            $this->selectColOrNull('a', $cols, 'phone'),
            $this->selectColOrNull('a', $cols, 'type'),
            $this->selectColOrNull('a', $cols, 'industry'),
            $this->selectColOrNull('a', $cols, 'billing_state'),
            $this->selectColOrNull('a', $cols, 'billing_country'),
            $this->selectColOrNull('a', $cols, 'owner_id'),
            $this->selectColOrNull('a', $cols, 'prime_owner_id'),
            $this->selectColOrNull('a', $cols, 'owner_name'),
            $this->selectColOrNull('a', $cols, 'owner_email'),
            $this->selectColOrNull('a', $cols, 'owner_verification_status'),
            $this->selectColOrNull('a', $cols, 'last_owner_verified_at'),
        ];

        $this->attachOwnerJoins($query, 'a', $cols, $hasUsersTable, $hasSfUsersTable, $selects, false);
        $query->select($selects);

        if ($role !== 'admin') {
            $userEmail = $user->email ?? $username;
            $query->where(function ($q) use ($cols, $hasUsersTable, $username, $userEmail) {
                $applied = false;
                if (isset($cols['owner_id'])) {
                    $q->where('a.owner_id', $username);
                    $applied = true;
                }
                if (isset($cols['owner_email'])) {
                    $applied ? $q->orWhere('a.owner_email', $userEmail) : $q->where('a.owner_email', $userEmail);
                    $applied = true;
                }
                if ($hasUsersTable) {
                    $userCols = $this->tableColumnsMap('salesforce_users');
                    if (isset($userCols['username'])) {
                        $applied ? $q->orWhere('u.username', $username) : $q->where('u.username', $username);
                        $applied = true;
                    }
                    if (isset($userCols['email'])) {
                        $applied ? $q->orWhere('u.email', $userEmail) : $q->where('u.email', $userEmail);
                        $applied = true;
                    }
                }
                if (!$applied) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        $this->applyRecipientFilters($query, 'a', $cols, $filters, 'Account');

        if (isset($cols['salesforce_updated_at'])) {
            $query->orderBy('a.salesforce_updated_at', 'desc');
        }
        $query->orderBy('a.id', 'desc');

        return $query;
    }

    /**
     * Attach optional owner/primeOwner/salesforceOwner joins when backing tables and FK columns exist.
     */
    protected function attachOwnerJoins(
        $query,
        string $alias,
        array $cols,
        bool $hasUsersTable,
        bool $hasSfUsersTable,
        array &$selects,
        bool $includeSalesforceOwner = true
    ): void {
        if ($hasUsersTable && isset($cols['owner_id'])) {
            $uCols = $this->tableColumnsMap('salesforce_users');
            if (isset($uCols['salesforce_id'])) {
                $query->leftJoin('salesforce_users as u', "{$alias}.owner_id", '=', 'u.salesforce_id');
                $selects[] = isset($uCols['name']) ? 'u.name as rel_owner_name' : DB::raw('NULL as rel_owner_name');
                $selects[] = isset($uCols['email']) ? 'u.email as rel_owner_email' : DB::raw('NULL as rel_owner_email');
            } else {
                $selects[] = DB::raw('NULL as rel_owner_name');
                $selects[] = DB::raw('NULL as rel_owner_email');
            }
        } else {
            $selects[] = DB::raw('NULL as rel_owner_name');
            $selects[] = DB::raw('NULL as rel_owner_email');
        }

        if ($hasSfUsersTable && isset($cols['prime_owner_id'])) {
            $sfCols = $this->tableColumnsMap('salesforce_sf_users');
            if (isset($sfCols['salesforce_id'])) {
                $query->leftJoin('salesforce_sf_users as po', "{$alias}.prime_owner_id", '=', 'po.salesforce_id');
                $selects[] = isset($sfCols['name']) ? 'po.name as rel_prime_name' : DB::raw('NULL as rel_prime_name');
                $selects[] = isset($sfCols['emp_email']) ? 'po.emp_email as rel_prime_email' : DB::raw('NULL as rel_prime_email');
            } else {
                $selects[] = DB::raw('NULL as rel_prime_name');
                $selects[] = DB::raw('NULL as rel_prime_email');
            }
        } else {
            $selects[] = DB::raw('NULL as rel_prime_name');
            $selects[] = DB::raw('NULL as rel_prime_email');
        }

        if ($includeSalesforceOwner && $hasSfUsersTable && isset($cols['salesforce_sf_user_id'])) {
            $sfCols = $this->tableColumnsMap('salesforce_sf_users');
            if (isset($sfCols['id'])) {
                $query->leftJoin('salesforce_sf_users as so', "{$alias}.salesforce_sf_user_id", '=', 'so.id');
                $selects[] = isset($sfCols['name']) ? 'so.name as rel_sf_name' : DB::raw('NULL as rel_sf_name');
                $selects[] = isset($sfCols['emp_email']) ? 'so.emp_email as rel_sf_email' : DB::raw('NULL as rel_sf_email');
            } else {
                $selects[] = DB::raw('NULL as rel_sf_name');
                $selects[] = DB::raw('NULL as rel_sf_email');
            }
        } elseif ($includeSalesforceOwner) {
            $selects[] = DB::raw('NULL as rel_sf_name');
            $selects[] = DB::raw('NULL as rel_sf_email');
        }
    }

    /**
     * Apply search, lead_type, country, and ID filters uniformly in SQL.
     */
    protected function applyRecipientFilters(
        $query,
        string $alias,
        array $cols,
        array $filters,
        string $objectType,
        bool $hasAccountJoin = false
    ): void {
        if (!empty($filters['ids'])) {
            $ids = $filters['ids'];
            $numericIds = array_values(array_map('intval', array_filter($ids, 'is_numeric')));
            $query->where(function ($q) use ($alias, $cols, $ids, $numericIds) {
                $applied = false;
                if (isset($cols['salesforce_id'])) {
                    $q->whereIn("{$alias}.salesforce_id", $ids);
                    $applied = true;
                }
                if (!empty($numericIds)) {
                    $applied ? $q->orWhereIn("{$alias}.id", $numericIds) : $q->whereIn("{$alias}.id", $numericIds);
                    $applied = true;
                }
                if (!$applied) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        if ($filters['search'] !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']);
            $term = '%' . $escaped . '%';
            $searchableCols = match ($objectType) {
                'Lead' => [
                    'name', 'first_name', 'last_name', 'company', 'email', 'phone', 'mobile_phone',
                    'owner_name', 'owner_email', 'secondary_owner', 'custom_owner', 'Custom_Owner__c',
                    'Deal_Category__c', 'lead_type', 'country', 'salesforce_id',
                ],
                'Contact' => [
                    'name', 'first_name', 'last_name', 'email', 'phone', 'mobile_phone', 'title',
                    'department', 'Deal_Category__c', 'lead_type', 'mailing_city', 'mailing_country',
                    'secondary_owner', 'Custom_Owner__c', 'owner_name', 'salesforce_id',
                ],
                default => [
                    'name', 'type', 'industry', 'phone', 'website', 'billing_city', 'billing_country',
                    'secondary_owner', 'custom_owner', 'salesforce_id',
                ],
            };

            $query->where(function ($q) use ($alias, $cols, $searchableCols, $term, $hasAccountJoin) {
                $first = true;
                foreach ($searchableCols as $col) {
                    if (!isset($cols[$col])) {
                        continue;
                    }
                    $first ? $q->where("{$alias}.{$col}", 'like', $term) : $q->orWhere("{$alias}.{$col}", 'like', $term);
                    $first = false;
                }
                if ($hasAccountJoin) {
                    $first ? $q->where('acc.name', 'like', $term) : $q->orWhere('acc.name', 'like', $term);
                }
            });
        }

        if (!empty($filters['lead_types']) && in_array($objectType, ['Lead', 'Contact'], true)) {
            $hasLeadTypeCol = isset($cols['lead_type']);
            $hasRawDataCol = isset($cols['raw_data']);

            $query->where(function ($q) use ($alias, $filters, $hasLeadTypeCol, $hasRawDataCol) {
                foreach ($filters['lead_types'] as $lt) {
                    $escapedLt = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $lt);
                    if ($hasLeadTypeCol) {
                        $q->orWhereRaw("LOWER(TRIM({$alias}.lead_type)) = ?", [$lt])
                          ->orWhereRaw("LOWER({$alias}.lead_type) LIKE ?", ['%;' . $escapedLt . '%'])
                          ->orWhereRaw("LOWER({$alias}.lead_type) LIKE ?", [$escapedLt . ';%'])
                          ->orWhereRaw("LOWER({$alias}.lead_type) LIKE ?", ['%,' . $escapedLt . '%'])
                          ->orWhereRaw("LOWER({$alias}.lead_type) LIKE ?", [$escapedLt . ',%']);
                    }

                    if ($hasRawDataCol) {
                        $q->orWhere(function ($rq) use ($alias, $escapedLt, $hasLeadTypeCol) {
                            if ($hasLeadTypeCol) {
                                $rq->where(function ($emptyCol) use ($alias) {
                                    $emptyCol->whereNull("{$alias}.lead_type")
                                             ->orWhere("{$alias}.lead_type", '');
                                });
                            }
                            $rq->where(function ($jsonMatch) use ($alias, $escapedLt) {
                                $jsonMatch->whereRaw("LOWER({$alias}.raw_data) LIKE ?", ['%"lead_type__c":"' . $escapedLt . '"%'])
                                          ->orWhereRaw("LOWER({$alias}.raw_data) LIKE ?", ['%"lead_type__c": "' . $escapedLt . '"%'])
                                          ->orWhereRaw("LOWER({$alias}.raw_data) LIKE ?", ['%"lead_type":"' . $escapedLt . '"%'])
                                          ->orWhereRaw("LOWER({$alias}.raw_data) LIKE ?", ['%"lead_type": "' . $escapedLt . '"%']);
                            });
                        });
                    }
                }
            });
        }

        if (!empty($filters['countries'])) {
            $countryCol = match ($objectType) {
                'Lead' => isset($cols['country']) ? 'country' : null,
                'Contact' => isset($cols['mailing_country']) ? 'mailing_country' : null,
                default => isset($cols['billing_country']) ? 'billing_country' : null,
            };
            $hasRawDataCol = isset($cols['raw_data']);
            $countries = $filters['countries'];

            $query->where(function ($q) use ($alias, $countryCol, $hasRawDataCol, $countries, $objectType) {
                $applied = false;
                if ($countryCol !== null) {
                    $placeholders = implode(',', array_fill(0, count($countries), '?'));
                    $q->whereRaw("LOWER(TRIM({$alias}.{$countryCol})) IN ({$placeholders})", $countries);
                    $applied = true;
                }

                if ($hasRawDataCol && in_array($objectType, ['Lead', 'Contact'], true)) {
                    $rawKeys = $objectType === 'Lead'
                        ? ['country_custom__c']
                        : ['mailingcountry', 'mailingcountrycode'];

                    foreach ($countries as $cty) {
                        $escapedCty = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cty);
                        $method = $applied ? 'orWhere' : 'where';
                        $q->{$method}(function ($rq) use ($alias, $countryCol, $rawKeys, $escapedCty) {
                            if ($countryCol !== null) {
                                $rq->where(function ($emptyCol) use ($alias, $countryCol) {
                                    $emptyCol->whereNull("{$alias}.{$countryCol}")
                                             ->orWhere("{$alias}.{$countryCol}", '');
                                });
                            }
                            $rq->where(function ($jsonMatch) use ($alias, $rawKeys, $escapedCty) {
                                foreach ($rawKeys as $idx => $rk) {
                                    $m1 = $idx === 0 ? 'whereRaw' : 'orWhereRaw';
                                    $jsonMatch->{$m1}("LOWER({$alias}.raw_data) LIKE ?", ['%"' . $rk . '":"' . $escapedCty . '"%'])
                                              ->orWhereRaw("LOWER({$alias}.raw_data) LIKE ?", ['%"' . $rk . '": "' . $escapedCty . '"%']);
                                }
                            });
                        });
                        $applied = true;
                    }
                }

                if (!$applied) {
                    $q->whereRaw('1 = 0');
                }
            });
        }
    }

    /**
     * Decode JSON raw_data column safely when present.
     */
    protected function decodeRawData(?string $rawData): array
    {
        if ($rawData === null || $rawData === '') {
            return [];
        }
        $decoded = json_decode($rawData, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Format a DB datetime string as ISO-8601 safely.
     */
    protected function formatIsoTimestamp(?string $timestamp): ?string
    {
        if ($timestamp === null || $timestamp === '' || str_starts_with($timestamp, '0000-00-00')) {
            return null;
        }
        try {
            return Carbon::parse($timestamp)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Format a Lead DB row into the API recipient payload.
     */
    protected function formatLeadRecipientRow(object $l): array
    {
        $raw = $this->decodeRawData($l->raw_data ?? null);
        $ownerName = $l->owner_name ?: ($l->rel_sf_name ?: ($l->rel_owner_name ?: ($l->rel_prime_name ?: '')));
        $ownerEmail = $l->owner_email ?: ($l->rel_sf_email ?: ($l->rel_owner_email ?: ($l->rel_prime_email ?: '')));
        $reg = $raw['Region__c'] ?? ($l->state ?: 'Global');
        $cty = $raw['Country_Custom__c'] ?? ($l->country ?: '');
        $cat = ($l->Deal_Category__c ?? '') ?: ($raw['Deal_Category__c'] ?? ($l->industry ?: 'General'));
        $leadType = trim((string) (($l->lead_type ?? '') ?: ($raw['Lead_Type__c'] ?? ($raw['lead_type'] ?? ''))));

        return [
            'id' => !empty($l->salesforce_id) ? $l->salesforce_id : (string) $l->id,
            'local_id' => $l->id,
            'object_type' => 'Lead',
            'first_name' => $l->first_name ?: '',
            'last_name' => $l->last_name ?: '',
            'name' => $l->name ?: trim(($l->first_name ?? '') . ' ' . ($l->last_name ?? '')) ?: 'Unnamed Lead',
            'email' => $l->email ?: '',
            'company' => $l->company ?: '',
            'phone' => $l->phone ?: $l->mobile_phone,
            'owner_id' => $l->owner_id ?: ($l->prime_owner_id ?: ''),
            'salesforce_owner_id' => $l->owner_id,
            'prime_owner_id' => $l->prime_owner_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'owner_verification_status' => $l->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $this->formatIsoTimestamp($l->last_owner_verified_at ?? null),
            'status' => $l->status ?: 'New',
            'opted_out' => 0,
            'consent_status' => 'valid',
            'deal_category' => $cat,
            'Deal_Category__c' => $cat,
            'lead_type' => $leadType,
            'Lead_Type__c' => $leadType,
            'region' => $reg,
            'Region__c' => $reg,
            'country' => $cty,
            'Country_Custom__c' => $cty,
            'custom_owner' => ($l->custom_owner ?? '') ?: (($l->Custom_Owner__c ?? '') ?: ''),
            'Custom_Owner__c' => ($l->Custom_Owner__c ?? '') ?: (($l->custom_owner ?? '') ?: ''),
        ];
    }

    /**
     * Format a Contact DB row into the API recipient payload.
     */
    protected function formatContactRecipientRow(object $c): array
    {
        $raw = $this->decodeRawData($c->raw_data ?? null);
        $ownerName = $c->owner_name ?: ($c->rel_sf_name ?: ($c->rel_owner_name ?: ($c->rel_prime_name ?: '')));
        $ownerEmail = $c->owner_email ?: ($c->rel_sf_email ?: ($c->rel_owner_email ?: ($c->rel_prime_email ?: '')));
        $company = $c->rel_account_name ?? '';
        $cat = ($c->Deal_Category__c ?? '') ?: ($raw['Deal_Category__c'] ?? ($c->department ?: ''));
        $reg = ($c->Region_Acc__c ?? '') ?: ($raw['Region_Acc__c'] ?? ($c->mailing_state ?: ''));
        $cty = $c->mailing_country ?: ($raw['MailingCountry'] ?? '');
        $leadType = trim((string) (($c->lead_type ?? '') ?: ($raw['Lead_Type__c'] ?? ($raw['lead_type'] ?? ''))));

        return [
            'id' => !empty($c->salesforce_id) ? $c->salesforce_id : (string) $c->id,
            'local_id' => $c->id,
            'object_type' => 'Contact',
            'first_name' => $c->first_name ?: '',
            'last_name' => $c->last_name ?: '',
            'name' => $c->name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')) ?: 'Unnamed Contact',
            'email' => $c->email ?: '',
            'company' => $company,
            'phone' => $c->phone ?: $c->mobile_phone,
            'owner_id' => $c->owner_id ?: ($c->prime_owner_id ?: ''),
            'salesforce_owner_id' => $c->owner_id,
            'prime_owner_id' => $c->prime_owner_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'owner_verification_status' => $c->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $this->formatIsoTimestamp($c->last_owner_verified_at ?? null),
            'status' => 'Active',
            'opted_out' => 0,
            'consent_status' => 'valid',
            'deal_category' => $cat,
            'Deal_Category__c' => $cat,
            'lead_type' => $leadType,
            'Lead_Type__c' => $leadType,
            'region' => $reg,
            'Region_Acc__c' => $reg,
            'Region__c' => $reg,
            'country' => $cty,
            'MailingCountry' => $cty,
            'Country_Custom__c' => $cty,
            'mailing_country_code' => $raw['MailingCountryCode'] ?? '',
            'custom_owner' => ($c->Custom_Owner__c ?? '') ?: '',
            'Custom_Owner__c' => ($c->Custom_Owner__c ?? '') ?: '',
        ];
    }

    /**
     * Format an Account DB row into the API recipient payload.
     */
    protected function formatAccountRecipientRow(object $a): array
    {
        $ownerName = $a->owner_name ?: ($a->rel_owner_name ?: ($a->rel_prime_name ?: ''));
        $ownerEmail = $a->owner_email ?: ($a->rel_owner_email ?: ($a->rel_prime_email ?: ''));

        return [
            'id' => !empty($a->salesforce_id) ? $a->salesforce_id : (string) $a->id,
            'local_id' => $a->id,
            'object_type' => 'Account',
            'first_name' => '',
            'last_name' => '',
            'name' => $a->name ?: 'Unnamed Account',
            'email' => '',
            'company' => $a->name ?: '',
            'phone' => $a->phone ?: '',
            'owner_id' => $a->owner_id ?: ($a->prime_owner_id ?: ''),
            'salesforce_owner_id' => $a->owner_id,
            'prime_owner_id' => $a->prime_owner_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'owner_verification_status' => $a->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $this->formatIsoTimestamp($a->last_owner_verified_at ?? null),
            'status' => $a->type ?: 'Active',
            'opted_out' => 0,
            'consent_status' => 'valid',
            'deal_category' => $a->industry ?: 'General',
            'region' => $a->billing_state ?: 'Global',
            'country' => $a->billing_country ?: '',
        ];
    }

    /**
     * Campaign list for dropdown filter API.
     */
    public function apiDropdown(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json([], 401);
        }

        if (!$user->can('dashboard.view') && !$user->can('campaigns.view') && !$user->can('campaign.reports')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $this->processingService->promoteDueScheduledCampaigns();

        $filterUserId = $request->input('user_id') ?: $request->input('team_member_id');
        $filterTeam = $request->input('team');

        $query = Campaign::accessibleBy($user)
            ->with('user:id,username,name')
            ->select('id', 'subject', 'team', 'status', 'user_id', 'total_requested', 'total_approved', 'approved_by', 'current_approver_id', 'created_at', 'scheduled_at')
            ->orderByRaw("CASE WHEN status IN ('pending_approval', 'pending_line_manager', 'pending_manager') THEN 0 ELSE 1 END")
            ->orderBy('created_at', 'desc');

        if ($filterUserId) {
            $query->where('user_id', $filterUserId);
        }
        if ($filterTeam) {
            $query->where('team', $filterTeam);
        }

        return response()->json($query->get());
    }

    /**
     * Manager / Line Manager / Admin campaign approval API.
     */
    public function apiApprove(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (!$user->can('team-campaigns.approve')) {
            return response()->json(['error' => 'Unauthorized. Approve Team Campaigns permission required.'], 403);
        }

        $campaignId = $request->input('campaign_id');
        $decision = $request->input('decision'); // 'approve' or 'reject'
        $remark = $request->input('remark', '');

        if (!$campaignId || !in_array($decision, ['approve', 'reject'])) {
            return response()->json(['error' => "campaign_id and decision ('approve' or 'reject') required."], 400);
        }

        $campaign = Campaign::with('user')->find($campaignId);
        if (!$campaign) {
            return response()->json(['error' => 'Campaign not found.'], 404);
        }

        $approvalService = app(\App\Services\CampaignApprovalService::class);

        if ($decision === 'approve') {
            $result = $approvalService->approve($campaign, $user, $remark);
        } else {
            $result = $approvalService->reject($campaign, $user, $remark);
        }

        if (!$result['success']) {
            $statusCode = str_contains($result['error'] ?? '', 'Unauthorized') ? 403 : 422;
            return response()->json(['error' => $result['error']], $statusCode);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'new_status' => $result['new_status'] ?? null,
        ]);
    }

    /**
     * Authenticate and authorize access to queue runner controls for a specific campaign.
     *
     * @return array{0: ?User, 1: ?Campaign, 2: ?\Illuminate\Http\JsonResponse}
     */
    protected function authorizeQueueRunnerRequest(string $campaignId): array
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return [null, null, response()->json(['error' => 'Unauthorized'], 401)];
        }

        if (
            !$user->can('bulk-mail.send')
            && !$user->can('campaign.create')
            && !$user->can('team-campaigns.approve')
        ) {
            return [null, null, response()->json(['error' => 'Unauthorized. Permission required to process queued campaign emails.'], 403)];
        }

        if (!Campaign::where('id', $campaignId)->exists()) {
            return [null, null, response()->json(['error' => 'Campaign not found.'], 404)];
        }

        $campaign = Campaign::accessibleBy($user)->find($campaignId);
        if (!$campaign) {
            return [null, null, response()->json(['error' => 'Unauthorized access to campaign.'], 403)];
        }

        return [$user, $campaign, null];
    }

    /**
     * Build a consistent queue runner JSON response payload without processing emails.
     */
    protected function queueRunnerControlResponse(
        Campaign $campaign,
        array $extra = []
    ): \Illuminate\Http\JsonResponse {
        return response()->json(array_merge([
            'success' => true,
            'campaign_id' => $campaign->id,
            'campaign_status' => $campaign->status,
            'processed' => 0,
            'remaining_queued' => $this->processingService->countRemainingQueued($campaign->id),
            'cooldown_seconds' => 0,
            'events' => [],
            'already_running' => false,
            'paused' => $this->processingService->isCampaignPaused($campaign->id),
            'queue_runner' => $this->processingService->getQueueRunnerState($campaign->id),
        ], $extra));
    }

    /**
     * Explicitly pause the queue runner for a campaign across refreshes, polling, and tabs.
     */
    public function apiPauseQueueRunner(string $campaignId, Request $request)
    {
        [$user, $campaign, $errorResponse] = $this->authorizeQueueRunnerRequest($campaignId);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $runnerId = trim((string) $request->input('runner_id', ''));
        $this->processingService->pauseCampaignQueue($campaign->id, (int) $user->id, $runnerId !== '' ? $runnerId : null);

        return $this->queueRunnerControlResponse($campaign, ['paused' => true]);
    }

    /**
     * Release the active UI runner lease when a tab stops or unloads.
     */
    public function apiReleaseQueueRunner(string $campaignId, Request $request)
    {
        [$user, $campaign, $errorResponse] = $this->authorizeQueueRunnerRequest($campaignId);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $runnerId = trim((string) $request->input('runner_id', ''));
        $released = $runnerId !== ''
            ? $this->processingService->releaseRunnerLease($campaign->id, $runnerId)
            : false;

        return response()->json([
            'success' => true,
            'campaign_id' => $campaign->id,
            'released' => $released,
            'queue_runner' => $this->processingService->getQueueRunnerState($campaign->id),
        ]);
    }

    /**
     * Process a batch of existing queued emails for ONE specific approved campaign with unique Pabbly campaign names.
     */
    public function apiProcessQueued(string $campaignId, Request $request)
    {
        [$user, $campaign, $errorResponse] = $this->authorizeQueueRunnerRequest($campaignId);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        if (!$campaign->isFullyApproved()) {
            return response()->json(['error' => "Campaign is not approved for sending (status: {$campaign->status})."], 422);
        }

        if ($campaign->status === 'scheduled' && $campaign->scheduled_at && $campaign->scheduled_at->isFuture()) {
            return response()->json(['error' => 'Campaign is scheduled for future dispatch.'], 422);
        }

        if ($campaign->status === 'scheduled') {
            $this->processingService->promoteDueScheduledCampaigns($campaign->id);
            $campaign->refresh();
        }

        $trigger = strtolower(trim((string) $request->input('trigger', 'manual')));
        $isAuto = ($trigger === 'auto');
        $isContinue = ($trigger === 'continue');
        $shouldResume = $request->boolean('resume') || (!$isAuto && !$isContinue);
        $runnerId = trim((string) $request->input('runner_id', ''));

        if ($isAuto) {
            $isEligibleAutoStatus = in_array($campaign->status, ['approved', 'queued', 'sending'], true)
                || ($campaign->status === 'scheduled' && $this->processingService->isCampaignScheduleDue($campaign));
            if (!$isEligibleAutoStatus) {
                return $this->queueRunnerControlResponse($campaign, [
                    'skipped' => true,
                    'reason' => 'ineligible_status',
                ]);
            }

            if ($this->processingService->isCampaignPaused($campaign->id)) {
                return $this->queueRunnerControlResponse($campaign, [
                    'skipped' => true,
                    'paused' => true,
                    'reason' => 'paused',
                ]);
            }

            if ($this->processingService->countRemainingQueued($campaign->id) === 0) {
                return $this->queueRunnerControlResponse($campaign, [
                    'skipped' => true,
                    'remaining_queued' => 0,
                    'reason' => 'no_pending_emails',
                ]);
            }
        } elseif ($isContinue && $this->processingService->isCampaignPaused($campaign->id)) {
            if ($runnerId !== '') {
                $this->processingService->releaseRunnerLease($campaign->id, $runnerId);
            }
            return $this->queueRunnerControlResponse($campaign, [
                'skipped' => true,
                'paused' => true,
                'reason' => 'paused',
            ]);
        }

        if ($shouldResume && $this->processingService->isCampaignPaused($campaign->id)) {
            $this->processingService->resumeCampaignQueue($campaign->id);
        }

        if (!$this->processingService->claimRunnerLease($campaign->id, $runnerId, (int) $user->id, 60)) {
            return $this->queueRunnerControlResponse($campaign, [
                'already_running' => true,
            ]);
        }

        try {
            $rateLimiter = app(\App\Services\PabblyRateLimiterService::class);
            $pabblyApiKey = (string) config('pabbly.api_key', '');
            if ($request->boolean('force') && !$isAuto) {
                $this->processingService->forcePrepareCampaignQueue($campaign->id, $pabblyApiKey);
            } elseif ($request->boolean('clear_cooldown') && $user->isAdminRole()) {
                $rateLimiter->clearState($pabblyApiKey);
            }

            $batchSize = max(1, min(10, (int) $request->input('batch_size', 3)));
            $events = [];
            $lockedByAnotherWorker = false;

            @set_time_limit(120);
            $processed = $this->processingService->processQueuedEmails(
                maxEmails: $batchSize,
                maxExecutionSeconds: 25,
                campaignId: $campaign->id,
                useUniqueCampaignName: true,
                onRecipientProcessed: function (array $event) use (&$events): void {
                    $events[] = $event;
                },
                lockedByAnotherWorker: $lockedByAnotherWorker
            );

            if ($lockedByAnotherWorker) {
                if ($runnerId !== '') {
                    $this->processingService->releaseRunnerLease($campaign->id, $runnerId);
                }
                return $this->queueRunnerControlResponse($campaign, [
                    'already_running' => true,
                ]);
            }

            $campaign->refresh();
            $remainingQueued = $this->processingService->countRemainingQueued($campaign->id);

            $waitSeconds = 0;
            if ($rateLimiter->isInCooldown($pabblyApiKey)) {
                $waitSeconds = max(1, $rateLimiter->getCooldownRemainingSeconds($pabblyApiKey));
            } else {
                $earliestRetry = $this->processingService->getEarliestRetryTimestamp($campaign->id);
                if ($earliestRetry && $earliestRetry->isFuture()) {
                    $waitSeconds = max(1, (int) Carbon::now()->diffInSeconds($earliestRetry, false));
                }
            }

            $isPausedNow = $this->processingService->isCampaignPaused($campaign->id);
            if ($runnerId !== '') {
                if ($remainingQueued === 0 || $isPausedNow) {
                    $this->processingService->releaseRunnerLease($campaign->id, $runnerId);
                } else {
                    $this->processingService->refreshRunnerLease($campaign->id, $runnerId, (int) $user->id, max(20, $waitSeconds + 15));
                }
            }

            if ($processed > 0) {
                $this->auditService->logActivity(
                    $user->id,
                    'Process Queued Campaign Batch',
                    "Dispatched {$processed} queued email(s) for campaign '{$campaign->subject}' (ID: {$campaign->id}); {$remainingQueued} remaining.",
                    $request->ip()
                );
            }

            return response()->json([
                'success' => true,
                'campaign_id' => $campaign->id,
                'campaign_status' => $campaign->status,
                'processed' => $processed,
                'remaining_queued' => $remainingQueued,
                'cooldown_seconds' => $waitSeconds,
                'events' => $events,
                'already_running' => false,
                'paused' => $isPausedNow,
                'queue_runner' => $this->processingService->getQueueRunnerState($campaign->id),
            ]);
        } catch (\Throwable $e) {
            if ($runnerId !== '') {
                $this->processingService->releaseRunnerLease($campaign->id, $runnerId);
            }
            throw $e;
        }
    }

    /**
     * Promote due scheduled campaigns and dispatch a small batch for the oldest eligible
     * unpaused campaign accessible to the user (fallback when OS cron is not active).
     */
    public function apiProcessDueQueue(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (
            !$user->can('bulk-mail.send')
            && !$user->can('campaign.create')
            && !$user->can('team-campaigns.approve')
        ) {
            return response()->json(['error' => 'Unauthorized. Permission required to process queued campaign emails.'], 403);
        }

        $promoted = $this->processingService->promoteDueScheduledCampaigns();

        $rateLimiter = app(\App\Services\PabblyRateLimiterService::class);
        $pabblyApiKey = (string) config('pabbly.api_key', '');
        if ($rateLimiter->isInCooldown($pabblyApiKey)) {
            return response()->json([
                'success' => true,
                'promoted' => $promoted,
                'processed' => 0,
                'cooldown_seconds' => $rateLimiter->getCooldownRemainingSeconds($pabblyApiKey),
                'skipped' => true,
                'reason' => 'cooldown',
            ]);
        }

        $pumpLock = \Illuminate\Support\Facades\Cache::lock('pabbly:web_due_pump', 25);
        if (!$pumpLock->get()) {
            return response()->json([
                'success' => true,
                'promoted' => $promoted,
                'processed' => 0,
                'skipped' => true,
                'reason' => 'pump_busy',
            ]);
        }

        try {
            $excludeCampaignId = trim((string) $request->input('exclude_campaign_id', ''));

            $candidates = Campaign::accessibleBy($user)
                ->whereIn('status', ['approved', 'queued', 'sending'])
                ->orderBy('created_at', 'asc')
                ->get();

            $targetCampaign = null;
            foreach ($candidates as $candidate) {
                if ($excludeCampaignId !== '' && $candidate->id === $excludeCampaignId) {
                    continue;
                }
                if (!$candidate->isFullyApproved()) {
                    continue;
                }
                if ($this->processingService->isCampaignPaused($candidate->id)) {
                    continue;
                }
                $runnerState = $this->processingService->getQueueRunnerState($candidate->id);
                if (!empty($runnerState['active'])) {
                    continue;
                }
                if ($this->processingService->getEligibleQueuedQuery($candidate->id, readyForRetryOnly: true, includeScheduled: true)->exists()) {
                    $targetCampaign = $candidate;
                    break;
                }
            }

            if (!$targetCampaign) {
                return response()->json([
                    'success' => true,
                    'promoted' => $promoted,
                    'processed' => 0,
                    'skipped' => true,
                    'reason' => 'no_eligible_campaigns',
                ]);
            }

            @set_time_limit(120);
            $processed = $this->processingService->processQueuedEmails(
                maxEmails: 3,
                maxExecutionSeconds: 15,
                campaignId: $targetCampaign->id,
                useUniqueCampaignName: true
            );

            $targetCampaign->refresh();
            $remainingQueued = $this->processingService->countRemainingQueued($targetCampaign->id);

            return response()->json([
                'success' => true,
                'promoted' => $promoted,
                'campaign_id' => $targetCampaign->id,
                'campaign_status' => $targetCampaign->status,
                'processed' => $processed,
                'remaining_queued' => $remainingQueued,
                'cooldown_seconds' => $rateLimiter->isInCooldown($pabblyApiKey)
                    ? $rateLimiter->getCooldownRemainingSeconds($pabblyApiKey)
                    : 0,
            ]);
        } finally {
            $pumpLock->release();
        }
    }

    /**
     * Legacy attachment download endpoint (backward compatible, now publicly accessible without auth).
     */
    public function downloadAttachment(string $campaignId, string $filename)
    {
        $decodedFilename = urldecode($filename);
        $safeFilename = basename($decodedFilename);

        // Prevent directory traversal
        if (str_contains($decodedFilename, '..') || str_contains($decodedFilename, "\0")) {
            abort(404, 'Invalid attachment path');
        }

        $campaign = Campaign::find($campaignId);
        if (!$campaign) {
            abort(404, 'Campaign not found');
        }

        // Check if an EmailAttachment record exists
        $emailAttachment = \App\Models\EmailAttachment::where('campaign_id', $campaignId)
            ->where('original_filename', $safeFilename)
            ->first();

        if ($emailAttachment) {
            if ($emailAttachment->isRevoked()) {
                abort(403, 'This attachment download link has been revoked.');
            }
            if ($emailAttachment->isExpired()) {
                abort(410, 'This attachment download link has expired.');
            }
            $disk = Storage::disk($emailAttachment->disk ?: 'local');
            if ($disk->exists($emailAttachment->storage_path)) {
                $emailAttachment->recordDownload();
                return $disk->download($emailAttachment->storage_path, $safeFilename);
            }
        }

        // 1. Check local storage disk (default Laravel private storage)
        $relativePath = "email-attachments/{$campaignId}/{$safeFilename}";
        if (Storage::disk('local')->exists($relativePath)) {
            return Storage::disk('local')->download($relativePath, $safeFilename);
        }

        $legacyPath = "attachments/{$campaignId}/{$safeFilename}";
        if (Storage::disk('local')->exists($legacyPath)) {
            return Storage::disk('local')->download($legacyPath, $safeFilename);
        }

        // 2. Check public storage disk if configured
        if (Storage::disk('public')->exists($legacyPath)) {
            return Storage::disk('public')->download($legacyPath, $safeFilename);
        }

        // 3. Fallback for mock/simulated legacy attachments
        $mockContent = "==================================================\n" .
            "B2B BULK MAIL - CAMPAIGN ATTACHMENT DOWNLOAD\n" .
            "==================================================\n" .
            "Campaign Reference ID: {$campaignId}\n" .
            "Simulated File Name:  {$safeFilename}\n" .
            "Audit Timestamp:      " . Carbon::now()->format('Y-m-d H:i:s') . "\n\n" .
            "This is a mock-generated attachment download to verify system file extraction\n" .
            "and secure tracking audit protocols.\n" .
            "==================================================";

        return response($mockContent, 200, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => "attachment; filename=\"{$safeFilename}\"",
        ]);
    }

    /**
     * Download sample CSV template for bulk recipient import.
     */
    public function downloadSampleCsv()
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }
        if (!$user->can('bulk-mail.view')) {
            abort(403, 'Unauthorized. Bulk Email View permission required.');
        }

        $csvContent = "Email,First Name,Last Name,Company,Title\n" .
            "john.doe@example.com,John,Doe,Acme Corporation,Procurement Manager\n" .
            "jane.smith@example.com,Jane,Smith,Global Logistics,Director of Operations\n" .
            "michael.brown@example.com,Michael,Brown,Apex Technologies,VP Sales\n" .
            "sarah.connor@example.com,Sarah,Connor,Cyberdyne Systems,Head of IT\n" .
            "david.clark@example.com,David,Clark,Summit Partners,Senior Buyer\n";

        return response($csvContent, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="bulk_recipients_sample.csv"',
        ]);
    }

    /**
     * Parse an uploaded CSV / TXT file for valid email addresses.
     */
    public function apiParseCsv(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!$user->can('bulk-mail.create')) {
            return response()->json(['error' => 'Unauthorized. Bulk Email Compose permission required.'], 403);
        }

        $request->validate([
            'file' => 'required|file|max:10240', // Max 10MB
        ]);

        $file = $request->file('file');
        $filePath = $file->getRealPath();
        $filename = $file->getClientOriginalName();

        $emails = [];
        $seen = [];
        $totalRows = 0;

        if (($handle = fopen($filePath, 'r')) !== false) {
            $firstRow = fgetcsv($handle);
            $emailColIndex = null;

            if ($firstRow !== false) {
                $totalRows++;
                foreach ($firstRow as $idx => $cell) {
                    $cleanedHeader = strtolower(trim((string)$cell));
                    if (in_array($cleanedHeader, ['email', 'e-mail', 'mail', 'email address', 'email_address', 'recipient', 'contact email', 'contact_email', 'work email'])) {
                        $emailColIndex = $idx;
                        break;
                    }
                }

                if ($emailColIndex === null) {
                    foreach ($firstRow as $cell) {
                        $trimmed = trim((string)$cell);
                        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                            $norm = strtolower($trimmed);
                            if (!isset($seen[$norm])) {
                                $seen[$norm] = true;
                                $emails[] = $norm;
                            }
                        }
                    }
                }
            }

            while (($row = fgetcsv($handle)) !== false) {
                $totalRows++;
                if ($emailColIndex !== null && isset($row[$emailColIndex])) {
                    $val = trim((string)$row[$emailColIndex]);
                    if (filter_var($val, FILTER_VALIDATE_EMAIL)) {
                        $norm = strtolower($val);
                        if (!isset($seen[$norm])) {
                            $seen[$norm] = true;
                            $emails[] = $norm;
                        }
                    }
                } else {
                    foreach ($row as $cell) {
                        $val = trim((string)$cell);
                        if (filter_var($val, FILTER_VALIDATE_EMAIL)) {
                            $norm = strtolower($val);
                            if (!isset($seen[$norm])) {
                                $seen[$norm] = true;
                                $emails[] = $norm;
                            }
                        } elseif (preg_match_all('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $val, $matches)) {
                            foreach ($matches[0] as $match) {
                                $norm = strtolower(trim($match));
                                if (!isset($seen[$norm])) {
                                    $seen[$norm] = true;
                                    $emails[] = $norm;
                                }
                            }
                        }
                    }
                }
            }
            fclose($handle);
        }

        return response()->json([
            'success' => true,
            'filename' => $filename,
            'total_rows' => $totalRows,
            'detected_count' => count($emails),
            'emails' => $emails,
        ]);
    }

    /**
     * Fetch active Lead picklist values for Deal Category, Region, and Country from local CRM data.
     */
    public function apiLeadPicklists(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required.'], 403);
        }

        $forceRefresh = $request->boolean('refresh', false);
        $result = $this->sfService->getLeadPicklists($forceRefresh);

        return response()->json($result);
    }

    /**
     * Fetch active Contact dropdown values for Deal Category, Region, and Country from local CRM data.
     */
    public function apiContactPicklists(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!$user->can('campaign.create')) {
            return response()->json(['error' => 'Unauthorized. Create Campaign permission required.'], 403);
        }

        $forceRefresh = $request->boolean('refresh', false);
        $result = $this->sfService->getContactPicklists($forceRefresh);

        return response()->json($result);
    }
}
