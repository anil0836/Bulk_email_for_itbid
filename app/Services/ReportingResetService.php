<?php

namespace App\Services;

use App\Models\GlobalSuppression;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

class ReportingResetService
{
    public function __construct(
        protected EmailSuppressionService $suppressionService
    ) {}

    /**
     * Load the persisted reporting reset timestamps (Asia/Kolkata and UTC).
     */
    public function getResetState(): ?array
    {
        $cfgUtc = config('reporting.reset_at_utc');
        $cfgIst = config('reporting.reset_at_ist');

        if (!empty($cfgUtc)) {
            $utc = Carbon::parse($cfgUtc, 'UTC');
            $ist = !empty($cfgIst)
                ? Carbon::parse($cfgIst, config('reporting.display_timezone', 'Asia/Kolkata'))
                : $utc->copy()->setTimezone(config('reporting.display_timezone', 'Asia/Kolkata'));

            return [
                'reset_at_ist' => $ist->format('Y-m-d H:i:s T'),
                'reset_at_ist_iso' => $ist->toIso8601String(),
                'reset_at_utc' => $utc->format('Y-m-d H:i:s'),
                'reset_at_utc_iso' => $utc->toIso8601String(),
            ];
        }

        $stateFile = (string) config('reporting.state_file', storage_path('app/reporting_reset.json'));
        $defaultFile = storage_path('app/reporting_reset.json');

        // Ignore the live state file in testing unless explicitly redirected to an isolated test path.
        if (app()->environment('testing') && $stateFile === $defaultFile) {
            return null;
        }

        if ($stateFile !== '' && File::exists($stateFile)) {
            $decoded = json_decode((string) File::get($stateFile), true);
            if (is_array($decoded) && !empty($decoded['reset_at_utc'])) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Get the reporting reset cutoff timestamp in UTC, if established.
     */
    public function getResetTimestampUtc(): ?Carbon
    {
        $state = $this->getResetState();
        if (!$state || empty($state['reset_at_utc'])) {
            return null;
        }

        return Carbon::parse($state['reset_at_utc'], 'UTC');
    }

    /**
     * Determine whether an event timestamp precedes the reporting reset boundary.
     */
    public function isHistoricalTimestamp(Carbon|string|null $timestamp): bool
    {
        if (empty($timestamp)) {
            return false;
        }

        $resetUtc = $this->getResetTimestampUtc();
        if (!$resetUtc) {
            return false;
        }

        try {
            $parsedUtc = ($timestamp instanceof Carbon ? $timestamp->copy() : Carbon::parse((string) $timestamp))
                ->setTimezone('UTC');

            return $parsedUtc->lt($resetUtc);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Persist the permanent Asia/Kolkata and equivalent UTC reset timestamps.
     */
    public function recordResetTimestamp(?Carbon $istTimestamp = null): array
    {
        $tz = (string) config('reporting.display_timezone', 'Asia/Kolkata');
        $ist = ($istTimestamp ? $istTimestamp->copy() : Carbon::now($tz))->setTimezone($tz);
        $utc = $ist->copy()->setTimezone('UTC');

        $payload = [
            'timezone' => $tz,
            'reset_at_ist' => $ist->format('Y-m-d H:i:s T'),
            'reset_at_ist_iso' => $ist->toIso8601String(),
            'reset_at_utc' => $utc->format('Y-m-d H:i:s'),
            'reset_at_utc_iso' => $utc->toIso8601String(),
            'environment' => app()->environment(),
            'database' => config('database.connections.' . config('database.default') . '.database'),
            'recorded_at_utc' => Carbon::now('UTC')->toIso8601String(),
        ];

        $stateFile = (string) config('reporting.state_file', storage_path('app/reporting_reset.json'));
        File::ensureDirectoryExists(dirname($stateFile));
        File::put($stateFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);

        return $payload;
    }

    /**
     * Collect current dashboard summary counters directly from transactional tables.
     */
    public function getCurrentDashboardMetrics(): array
    {
        if (!Schema::hasTable('recipient_logs') || !Schema::hasTable('campaigns')) {
            return $this->zeroMetrics();
        }

        $sentStatuses = ['sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint'];
        $hasBounceType = Schema::hasColumn('recipient_logs', 'bounce_type');
        $hardBouncedExpr = $hasBounceType
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' AND recipient_logs.bounce_type = 'hard_bounce' THEN 1 END)"
            : '0';
        $softBouncedExpr = $hasBounceType
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' AND recipient_logs.bounce_type = 'soft_bounce' THEN 1 END)"
            : '0';

        $countsRow = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->selectRaw("
                COUNT(CASE WHEN recipient_logs.delivery_status IN ('sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint', 'failed') THEN 1 END) as total_triggered,
                COUNT(CASE WHEN recipient_logs.delivery_status IN ('queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager') THEN 1 END) as queued,
                COUNT(CASE WHEN recipient_logs.delivery_status IN ('" . implode("','", $sentStatuses) . "') THEN 1 END) as total_sent,
                COUNT(CASE WHEN recipient_logs.delivery_status = 'spam_complaint' THEN 1 END) as spam_marked,
                COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' THEN 1 END) as bounced,
                {$hardBouncedExpr} as hard_bounced,
                {$softBouncedExpr} as soft_bounced,
                COUNT(CASE WHEN recipient_logs.delivery_status = 'failed' THEN 1 END) as undelivered,
                COUNT(CASE WHEN recipient_logs.delivery_status = 'unsubscribed' THEN 1 END) as unsubscribed
            ")
            ->first();

        $totalTriggered = (int) ($countsRow->total_triggered ?? 0);
        $queued = (int) ($countsRow->queued ?? 0);
        $totalSent = (int) ($countsRow->total_sent ?? 0);
        $spamMarked = (int) ($countsRow->spam_marked ?? 0);
        $bounced = (int) ($countsRow->bounced ?? 0);
        $hardBounced = (int) ($countsRow->hard_bounced ?? 0);
        $softBounced = (int) ($countsRow->soft_bounced ?? 0);
        $undelivered = (int) ($countsRow->undelivered ?? 0);
        $unsubscribed = (int) ($countsRow->unsubscribed ?? 0);
        $delivered = max(0, $totalSent - $undelivered - $bounced);

        $uniqueOpens = 0;
        if (Schema::hasTable('recipient_opens')) {
            $uniqueOpens = DB::table('recipient_logs')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
                ->where(function ($q) {
                    $q->where('recipient_logs.delivery_status', 'opened')
                        ->orWhereExists(function ($sub) {
                            $sub->select(DB::raw(1))
                                ->from('recipient_opens')
                                ->whereColumn('recipient_opens.recipient_log_id', 'recipient_logs.id');
                        });
                })
                ->count();
        }

        $uniqueClicks = 0;
        if (Schema::hasTable('recipient_clicks')) {
            $uniqueClicks = DB::table('recipient_logs')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
                ->join('recipient_clicks', 'recipient_clicks.recipient_log_id', '=', 'recipient_logs.id')
                ->distinct()
                ->count('recipient_logs.id');
        }

        $openRate = $delivered > 0 ? round(($uniqueOpens / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueOpens / $totalSent) * 100, 2) : 0.0);
        $clickRate = $delivered > 0 ? round(($uniqueClicks / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueClicks / $totalSent) * 100, 2) : 0.0);
        $unsubRate = $totalSent > 0 ? round(($unsubscribed / $totalSent) * 100, 2) : 0.0;

        return [
            'total_triggered' => $totalTriggered,
            'queued' => $queued,
            'total_sent' => $totalSent,
            'delivered' => $delivered,
            'opened' => $uniqueOpens,
            'unique_clicks' => $uniqueClicks,
            'bounced' => $bounced,
            'hard_bounced' => $hardBounced,
            'soft_bounced' => $softBounced,
            'undelivered' => $undelivered,
            'spam_marked' => $spamMarked,
            'unsubscribed' => $unsubscribed,
            'open_rate' => $openRate,
            'click_rate' => $clickRate,
            'unsubscribe_rate' => $unsubRate,
        ];
    }

    /**
     * Build a complete dry-run audit report of tables to delete and tables to preserve.
     */
    public function collectAuditSummary(): array
    {
        $connName = (string) config('database.default');
        $connCfg = config("database.connections.{$connName}", []);

        $historicalCampaignIds = Schema::hasTable('campaigns')
            ? DB::table('campaigns')->where('status', '!=', 'draft')->pluck('id')->all()
            : [];

        $draftCampaignCount = Schema::hasTable('campaigns')
            ? DB::table('campaigns')->where('status', 'draft')->count()
            : 0;

        $targetLogIds = (!empty($historicalCampaignIds) && Schema::hasTable('recipient_logs'))
            ? DB::table('recipient_logs')->whereIn('campaign_id', $historicalCampaignIds)->pluck('id')->all()
            : [];

        $missingSuppressions = $this->findUnsyncedUnsubscribeOrSpamEmails();

        $toDelete = [
            'recipient_opens' => !empty($targetLogIds) && Schema::hasTable('recipient_opens')
                ? DB::table('recipient_opens')->whereIn('recipient_log_id', $targetLogIds)->count()
                : 0,
            'recipient_clicks' => !empty($targetLogIds) && Schema::hasTable('recipient_clicks')
                ? DB::table('recipient_clicks')->whereIn('recipient_log_id', $targetLogIds)->count()
                : 0,
            'recipient_logs' => count($targetLogIds),
            'campaign_members' => !empty($historicalCampaignIds) && Schema::hasTable('campaign_members')
                ? DB::table('campaign_members')->whereIn('campaign_id', $historicalCampaignIds)->count()
                : 0,
            'campaign_approvals' => !empty($historicalCampaignIds) && Schema::hasTable('campaign_approvals')
                ? DB::table('campaign_approvals')->whereIn('campaign_id', $historicalCampaignIds)->count()
                : 0,
            'email_attachments' => !empty($historicalCampaignIds) && Schema::hasTable('email_attachments')
                ? DB::table('email_attachments')->whereIn('campaign_id', $historicalCampaignIds)->count()
                : 0,
            'inbound_replies' => !empty($historicalCampaignIds) && Schema::hasTable('inbound_replies')
                ? DB::table('inbound_replies')->whereIn('campaign_id', $historicalCampaignIds)->count()
                : 0,
            'campaigns (non-draft)' => count($historicalCampaignIds),
            'audit_logs (campaign execution)' => Schema::hasTable('audit_logs')
                ? DB::table('audit_logs')->whereIn('action', ['Send Campaign', 'Approve Campaign', 'Reject Campaign'])->count()
                : 0,
            'jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'job_batches' => Schema::hasTable('job_batches') ? DB::table('job_batches')->count() : 0,
            'cache (rate-limit/app)' => Schema::hasTable('cache') ? DB::table('cache')->count() : 0,
        ];

        $preservedTables = [
            'users',
            'roles',
            'permissions',
            'model_has_roles',
            'role_has_permissions',
            'global_suppression',
            'campaign_templates',
            'user_signatures',
            'sending_domains',
            'servers',
            'crm_settings',
            'salesforce_leads',
            'salesforce_contacts',
            'salesforce_accounts',
            'salesforce_users',
            'salesforce_sf_users',
            'salesforce_mock_records',
        ];

        $preserved = [
            'campaigns (drafts)' => $draftCampaignCount,
            'audit_logs (auth & admin)' => Schema::hasTable('audit_logs')
                ? DB::table('audit_logs')->whereNotIn('action', ['Send Campaign', 'Approve Campaign', 'Reject Campaign'])->count()
                : 0,
        ];

        foreach ($preservedTables as $table) {
            if (Schema::hasTable($table)) {
                $preserved[$table] = DB::table($table)->count();
            }
        }

        $pendingCampaigns = Schema::hasTable('campaigns')
            ? DB::table('campaigns')
                ->whereIn('status', ['pending_approval', 'pending_line_manager', 'pending_manager', 'queued', 'sending', 'scheduled'])
                ->count()
            : 0;

        return [
            'environment' => app()->environment(),
            'driver' => $connCfg['driver'] ?? $connName,
            'host' => $connCfg['host'] ?? 'local',
            'database' => $connCfg['database'] ?? 'unknown',
            'current_metrics' => $this->getCurrentDashboardMetrics(),
            'pending_campaigns_to_cancel' => $pendingCampaigns,
            'unsynced_suppression_emails' => count($missingSuppressions),
            'to_delete' => $toDelete,
            'preserved' => $preserved,
        ];
    }

    /**
     * Find any emails marked unsubscribed or spam_complaint in recipient_logs missing from global_suppression.
     */
    protected function findUnsyncedUnsubscribeOrSpamEmails(): array
    {
        if (!Schema::hasTable('recipient_logs') || !Schema::hasTable('global_suppression')) {
            return [];
        }

        $logs = DB::table('recipient_logs')
            ->whereIn('delivery_status', ['unsubscribed', 'spam_complaint'])
            ->select('email', 'delivery_status', 'provider_message_id')
            ->get();

        if ($logs->isEmpty()) {
            return [];
        }

        $existingNormalized = DB::table('global_suppression')
            ->pluck('normalized_email')
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->flip()
            ->all();

        $missing = [];
        foreach ($logs as $row) {
            $norm = strtolower(trim((string) $row->email));
            if ($norm !== '' && !isset($existingNormalized[$norm]) && !isset($missing[$norm])) {
                $missing[$norm] = [
                    'email' => trim((string) $row->email),
                    'status' => $row->delivery_status,
                    'provider_message_id' => $row->provider_message_id,
                ];
            }
        }

        return array_values($missing);
    }

    /**
     * Execute the full FK-safe transactional reset and record the permanent reset timestamp.
     */
    public function executeReset(?Carbon $istTimestamp = null): array
    {
        $before = $this->collectAuditSummary();
        $unsynced = $this->findUnsyncedUnsubscribeOrSpamEmails();

        $deletedCounts = DB::transaction(function () use ($unsynced) {
            // 1. Preserve any historical unsubscribes/spam complaints into global_suppression before log cleanup.
            $syncedCount = 0;
            foreach ($unsynced as $item) {
                $reason = $item['status'] === 'spam_complaint'
                    ? 'Preserved Spam Complaint (Pre-Reset Sync)'
                    : 'Preserved Unsubscribe (Pre-Reset Sync)';

                $this->suppressionService->suppress(
                    email: $item['email'],
                    reason: $reason,
                    source: 'pabbly_webhook',
                    campaignId: null,
                    messageId: $item['provider_message_id']
                );
                $syncedCount++;
            }

            // Detach any global_suppression.campaign_id references to deleted campaigns.
            if (Schema::hasTable('global_suppression')) {
                DB::table('global_suppression')
                    ->whereNotNull('campaign_id')
                    ->update(['campaign_id' => null]);
            }

            $counts = ['suppressions_synced' => $syncedCount];

            $historicalCampaignIds = Schema::hasTable('campaigns')
                ? DB::table('campaigns')->where('status', '!=', 'draft')->pluck('id')->all()
                : [];

            $targetLogIds = (!empty($historicalCampaignIds) && Schema::hasTable('recipient_logs'))
                ? DB::table('recipient_logs')->whereIn('campaign_id', $historicalCampaignIds)->pluck('id')->all()
                : [];

            // 2. Delete child tracking & transaction rows in FK dependency order.
            $counts['recipient_opens'] = $this->deleteInChunks('recipient_opens', 'recipient_log_id', $targetLogIds);
            $counts['recipient_clicks'] = $this->deleteInChunks('recipient_clicks', 'recipient_log_id', $targetLogIds);

            $counts['recipient_logs'] = $this->deleteInChunks('recipient_logs', 'campaign_id', $historicalCampaignIds);
            $counts['campaign_members'] = $this->deleteInChunks('campaign_members', 'campaign_id', $historicalCampaignIds);
            $counts['campaign_approvals'] = $this->deleteInChunks('campaign_approvals', 'campaign_id', $historicalCampaignIds);
            $counts['email_attachments'] = $this->deleteInChunks('email_attachments', 'campaign_id', $historicalCampaignIds);
            $counts['inbound_replies'] = $this->deleteInChunks('inbound_replies', 'campaign_id', $historicalCampaignIds);
            $counts['campaigns'] = $this->deleteInChunks('campaigns', 'id', $historicalCampaignIds);

            $counts['audit_logs'] = Schema::hasTable('audit_logs')
                ? DB::table('audit_logs')->whereIn('action', ['Send Campaign', 'Approve Campaign', 'Reject Campaign'])->delete()
                : 0;

            $counts['jobs'] = Schema::hasTable('jobs') ? DB::table('jobs')->delete() : 0;
            $counts['failed_jobs'] = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->delete() : 0;
            $counts['job_batches'] = Schema::hasTable('job_batches') ? DB::table('job_batches')->delete() : 0;

            return $counts;
        });

        // 3. Clear runtime caches after commit and refresh Spatie permissions cache.
        if (Schema::hasTable('cache')) {
            DB::table('cache')->where('key', 'like', '%pabbly%')->delete();
        }

        if (!app()->environment('testing')) {
            try {
                Artisan::call('cache:clear');
            } catch (\Throwable $e) {
                Log::warning('[ReportingReset] cache:clear failed: ' . $e->getMessage());
            }
        }

        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable) {
        }

        // 4. Record permanent Asia/Kolkata and equivalent UTC reporting reset timestamp.
        $timestampInfo = $this->recordResetTimestamp($istTimestamp);
        $after = $this->collectAuditSummary();

        Log::info('[ReportingReset] Completed historical email data reset.', [
            'deleted' => $deletedCounts,
            'timestamp' => $timestampInfo,
        ]);

        return [
            'before' => $before,
            'deleted' => $deletedCounts,
            'reset_timestamp' => $timestampInfo,
            'after' => $after,
        ];
    }

    /**
     * Delete rows in safe chunks so large IN lists never hit MySQL max_allowed_packet limits.
     */
    protected function deleteInChunks(string $table, string $column, array $ids): int
    {
        if (empty($ids) || !Schema::hasTable($table)) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $total += DB::table($table)->whereIn($column, $chunk)->delete();
        }

        return $total;
    }

    protected function zeroMetrics(): array
    {
        return [
            'total_triggered' => 0,
            'queued' => 0,
            'total_sent' => 0,
            'delivered' => 0,
            'opened' => 0,
            'unique_clicks' => 0,
            'bounced' => 0,
            'hard_bounced' => 0,
            'soft_bounced' => 0,
            'undelivered' => 0,
            'spam_marked' => 0,
            'unsubscribed' => 0,
            'open_rate' => 0.0,
            'click_rate' => 0.0,
            'unsubscribe_rate' => 0.0,
        ];
    }
}
