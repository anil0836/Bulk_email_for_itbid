<?php

namespace App\Services;

use App\Exceptions\PabblyApiException;
use App\Exceptions\PabblyRateLimitException;
use App\Models\Campaign;
use App\Models\RecipientLog;
use App\Models\SendingDomain;
use App\Models\Server;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class CampaignProcessingService
{
    protected ?PabblyRateLimiterService $rateLimiter = null;
    protected static ?bool $hasRetryColumns = null;

    public function __construct(
        protected SalesforceService $sfService,
        protected PabblyService $pabblyService,
        protected CampaignMergeFieldService $mergeFieldService,
        ?EmailRendererService $emailRenderer = null,
        ?PabblyRateLimiterService $rateLimiter = null
    ) {
        $this->emailRenderer = $emailRenderer ?: app(EmailRendererService::class);
        $this->rateLimiter = $rateLimiter ?: app(PabblyRateLimiterService::class);
    }

    /**
     * Defensive check whether the retry_count and next_retry_at columns exist on recipient_logs.
     */
    protected function hasRetryColumns(): bool
    {
        if (static::$hasRetryColumns === null) {
            try {
                static::$hasRetryColumns = Schema::hasColumn('recipient_logs', 'next_retry_at');
            } catch (Throwable) {
                static::$hasRetryColumns = false;
            }
        }
        return static::$hasRetryColumns;
    }

    /**
     * Determine whether a scheduled campaign's dispatch time has arrived.
     */
    public function isCampaignScheduleDue(Campaign $campaign): bool
    {
        if ($campaign->status !== 'scheduled') {
            return false;
        }

        return $campaign->scheduled_at === null || !$campaign->scheduled_at->isFuture();
    }

    /**
     * Promote due scheduled campaigns (and their scheduled recipient/member rows) to queued.
     */
    public function promoteDueScheduledCampaigns(?string $campaignId = null, ?string $campaignSubject = null): int
    {
        $now = Carbon::now();
        $query = Campaign::where('status', 'scheduled')
            ->where(function ($q) use ($now) {
                $q->whereNull('scheduled_at')
                  ->orWhere('scheduled_at', '<=', $now);
            });

        if ($campaignId !== null && trim($campaignId) !== '') {
            $query->where('id', trim($campaignId));
        }

        if ($campaignSubject !== null && trim($campaignSubject) !== '') {
            $query->where('subject', trim($campaignSubject));
        }

        $dueCampaigns = $query->orderBy('scheduled_at', 'asc')->get();
        if ($dueCampaigns->isEmpty()) {
            return 0;
        }

        $promoted = 0;

        foreach ($dueCampaigns as $campaign) {
            if (!$campaign->isFullyApproved()) {
                continue;
            }

            $lock = Cache::lock($this->campaignLockKey($campaign->id), 15);
            if (!$lock->get()) {
                continue;
            }

            try {
                $campaign->refresh();
                if ($campaign->status !== 'scheduled' || !$this->isCampaignScheduleDue($campaign) || !$campaign->isFullyApproved()) {
                    continue;
                }

                DB::transaction(function () use ($campaign): void {
                    $campaign->update(['status' => 'queued']);

                    RecipientLog::where('campaign_id', $campaign->id)
                        ->where('delivery_status', 'scheduled')
                        ->update(['delivery_status' => 'queued']);

                    \App\Models\CampaignMember::where('campaign_id', $campaign->id)
                        ->where('status', 'scheduled')
                        ->update(['status' => 'queued']);
                });

                $promoted++;
                Log::info("[CampaignProcessing] Promoted due scheduled campaign {$campaign->id} ('{$campaign->subject}') to queued.");
            } finally {
                $lock->release();
            }
        }

        return $promoted;
    }

    /**
     * Record scheduler heartbeat timestamp when CLI queue processor executes.
     */
    public function recordCronHeartbeat(): void
    {
        Cache::put('email_queue:last_cron_at', time(), now()->addDays(7));
    }

    /**
     * Inspect whether the background CLI cron scheduler has checked in recently.
     *
     * @return array{last_cron_at: ?int, last_cron_iso: ?string, cron_active: bool}
     */
    public function getCronHealthStatus(): array
    {
        $lastCronAt = Cache::get('email_queue:last_cron_at');
        $ts = is_numeric($lastCronAt) ? (int) $lastCronAt : null;
        $isActive = $ts !== null && (time() - $ts) <= 180;

        return [
            'last_cron_at' => $ts,
            'last_cron_iso' => $ts !== null ? Carbon::createFromTimestampUTC($ts)->toIso8601String() : null,
            'cron_active' => $isActive,
        ];
    }

    /**
     * Build the base query for eligible queued, approved, unsent recipients of a campaign.
     */
    public function getEligibleQueuedQuery(string $campaignId, bool $readyForRetryOnly = true, bool $includeScheduled = false)
    {
        $statuses = $includeScheduled ? ['queued', 'scheduled'] : ['queued'];
        $query = RecipientLog::where('campaign_id', $campaignId)
            ->whereIn('delivery_status', $statuses)
            ->where('decision', 'approved')
            ->whereNull('sent_at');

        if ($readyForRetryOnly && $this->hasRetryColumns()) {
            $now = Carbon::now();
            $query->where(function ($q) use ($now) {
                $q->whereNull('next_retry_at')
                  ->orWhere('next_retry_at', '<=', $now);
            });
        }

        return $query;
    }

    /**
     * Count approved unsent recipients still waiting in scheduled status.
     */
    public function countScheduledPending(string $campaignId): int
    {
        return RecipientLog::where('campaign_id', $campaignId)
            ->where('delivery_status', 'scheduled')
            ->where('decision', 'approved')
            ->whereNull('sent_at')
            ->count();
    }

    /**
     * Count all remaining queued, approved, unsent recipients for a specific campaign.
     * When $includeDueScheduled is true, also counts scheduled recipients once their schedule time is due.
     */
    public function countRemainingQueued(string $campaignId, bool $includeDueScheduled = true): int
    {
        $queuedCount = $this->getEligibleQueuedQuery($campaignId, readyForRetryOnly: false, includeScheduled: false)->count();
        if (!$includeDueScheduled) {
            return $queuedCount;
        }

        $campaign = Campaign::find($campaignId);
        if (!$campaign || !$campaign->isFullyApproved()) {
            return $queuedCount;
        }

        if ($campaign->status === 'scheduled' && !$this->isCampaignScheduleDue($campaign)) {
            return $queuedCount;
        }

        if (in_array($campaign->status, ['approved', 'queued', 'sending', 'scheduled'], true)) {
            return $this->getEligibleQueuedQuery($campaignId, readyForRetryOnly: false, includeScheduled: true)->count();
        }

        return $queuedCount;
    }

    /**
     * Return the earliest future retry timestamp among queued recipients of a campaign, if any.
     */
    public function getEarliestRetryTimestamp(string $campaignId): ?Carbon
    {
        if (!$this->hasRetryColumns()) {
            return null;
        }

        $nextRetry = RecipientLog::where('campaign_id', $campaignId)
            ->where('delivery_status', 'queued')
            ->where('decision', 'approved')
            ->whereNull('sent_at')
            ->where('next_retry_at', '>', Carbon::now())
            ->min('next_retry_at');

        return $nextRetry ? Carbon::parse($nextRetry) : null;
    }

    /**
     * Forcefully clear Pabbly rate-limit cooldown state and any pending retry delays
     * on existing queued unsent recipients of a single campaign so dispatch can resume immediately.
     */
    public function forcePrepareCampaignQueue(string $campaignId, ?string $apiKey = null): int
    {
        $resolvedKey = $apiKey !== null ? $apiKey : (string) config('pabbly.api_key', '');
        $this->rateLimiter->clearState($resolvedKey);

        $campaign = Campaign::find($campaignId);
        if ($campaign && $campaign->status === 'scheduled' && $this->isCampaignScheduleDue($campaign) && $campaign->isFullyApproved()) {
            $this->promoteDueScheduledCampaigns($campaignId);
        }

        if (!$this->hasRetryColumns()) {
            return 0;
        }

        return RecipientLog::where('campaign_id', $campaignId)
            ->where('delivery_status', 'queued')
            ->where('decision', 'approved')
            ->whereNull('sent_at')
            ->whereNotNull('next_retry_at')
            ->update(['next_retry_at' => null]);
    }

    protected function campaignLockKey(string $campaignId): string
    {
        return "pabbly:campaign_lock:{$campaignId}";
    }

    protected function campaignProcessingMarkerKey(string $campaignId): string
    {
        return "pabbly:campaign_processing:{$campaignId}";
    }

    protected function campaignRunnerLeaseKey(string $campaignId): string
    {
        return "pabbly:campaign_runner_lease:{$campaignId}";
    }

    protected function campaignRunnerLeaseMutexKey(string $campaignId): string
    {
        return "pabbly:campaign_lease_lock:{$campaignId}";
    }

    protected function campaignPausedKey(string $campaignId): string
    {
        return "pabbly:campaign_paused:{$campaignId}";
    }

    /**
     * Determine whether a campaign queue has been explicitly paused by an authorized user.
     */
    public function isCampaignPaused(string $campaignId): bool
    {
        $state = Cache::get($this->campaignPausedKey($campaignId));
        return is_array($state) && !empty($state['paused']);
    }

    /**
     * Mark a campaign queue as explicitly paused and clear any active UI runner lease.
     */
    public function pauseCampaignQueue(string $campaignId, ?int $userId = null, ?string $runnerId = null): void
    {
        Cache::put($this->campaignPausedKey($campaignId), [
            'paused' => true,
            'paused_at' => time(),
            'paused_by' => $userId,
        ], now()->addDays(30));

        try {
            $mutex = Cache::lock($this->campaignRunnerLeaseMutexKey($campaignId), 5);
            $mutex->block(5, function () use ($campaignId) {
                Cache::forget($this->campaignRunnerLeaseKey($campaignId));
            });
        } catch (Throwable) {
            Cache::forget($this->campaignRunnerLeaseKey($campaignId));
        }
    }

    /**
     * Clear explicit pause state so an authorized user can resume queue execution.
     */
    public function resumeCampaignQueue(string $campaignId): void
    {
        Cache::forget($this->campaignPausedKey($campaignId));
    }

    /**
     * Clear transient queue control flags when a campaign completes.
     */
    public function clearCampaignQueueControlState(string $campaignId): void
    {
        Cache::forget($this->campaignPausedKey($campaignId));
        Cache::forget($this->campaignRunnerLeaseKey($campaignId));
    }

    /**
     * Check whether a server worker is currently inside active dispatch processing for this campaign.
     */
    public function isCampaignProcessing(string $campaignId): bool
    {
        $marker = Cache::get($this->campaignProcessingMarkerKey($campaignId));
        if (!is_array($marker)) {
            return false;
        }

        return ((int) ($marker['expires_at'] ?? 0)) > time();
    }

    /**
     * Return the active runner session lease metadata if present and unexpired.
     */
    public function getActiveRunnerLease(string $campaignId): ?array
    {
        $lease = Cache::get($this->campaignRunnerLeaseKey($campaignId));
        if (!is_array($lease)) {
            return null;
        }

        if (((int) ($lease['expires_at'] ?? 0)) <= time()) {
            return null;
        }

        return $lease;
    }

    /**
     * Atomically claim or verify exclusive runner ownership for a campaign batch.
     */
    public function claimRunnerLease(string $campaignId, string $runnerId, int $userId, int $ttlSeconds = 60): bool
    {
        try {
            $mutex = Cache::lock($this->campaignRunnerLeaseMutexKey($campaignId), 5);
            return (bool) $mutex->block(5, function () use ($campaignId, $runnerId, $userId, $ttlSeconds) {
                if ($this->isCampaignProcessing($campaignId)) {
                    return false;
                }

                $existing = $this->getActiveRunnerLease($campaignId);
                if ($existing !== null) {
                    if ($runnerId === '' || ($existing['runner_id'] ?? '') !== $runnerId) {
                        return false;
                    }
                }

                if ($runnerId !== '') {
                    $ttl = max(15, $ttlSeconds);
                    Cache::put($this->campaignRunnerLeaseKey($campaignId), [
                        'runner_id' => $runnerId,
                        'user_id' => $userId,
                        'expires_at' => time() + $ttl,
                    ], $ttl);
                }

                return true;
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Extend an existing runner lease only if still owned by the same runner and not paused.
     */
    public function refreshRunnerLease(string $campaignId, string $runnerId, int $userId, int $ttlSeconds): void
    {
        if ($runnerId === '' || $this->isCampaignPaused($campaignId)) {
            return;
        }

        try {
            $mutex = Cache::lock($this->campaignRunnerLeaseMutexKey($campaignId), 5);
            $mutex->block(5, function () use ($campaignId, $runnerId, $userId, $ttlSeconds) {
                if ($this->isCampaignPaused($campaignId)) {
                    Cache::forget($this->campaignRunnerLeaseKey($campaignId));
                    return;
                }

                $existing = $this->getActiveRunnerLease($campaignId);
                if ($existing !== null && ($existing['runner_id'] ?? '') !== $runnerId) {
                    return;
                }

                $ttl = max(15, $ttlSeconds);
                Cache::put($this->campaignRunnerLeaseKey($campaignId), [
                    'runner_id' => $runnerId,
                    'user_id' => $userId,
                    'expires_at' => time() + $ttl,
                ], $ttl);
            });
        } catch (Throwable) {
            // Non-fatal; lease naturally expires if not refreshed
        }
    }

    /**
     * Release the runner lease if owned by the specified runner ID.
     */
    public function releaseRunnerLease(string $campaignId, string $runnerId): bool
    {
        if ($runnerId === '') {
            return false;
        }

        try {
            $mutex = Cache::lock($this->campaignRunnerLeaseMutexKey($campaignId), 5);
            return (bool) $mutex->block(5, function () use ($campaignId, $runnerId) {
                $existing = $this->getActiveRunnerLease($campaignId);
                if ($existing !== null && ($existing['runner_id'] ?? '') === $runnerId) {
                    Cache::forget($this->campaignRunnerLeaseKey($campaignId));
                    return true;
                }
                return false;
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Inspect current queue runner state for a campaign.
     *
     * @return array{active: bool, processing: bool, lease_active: bool, runner_id: ?string, paused: bool}
     */
    public function getQueueRunnerState(string $campaignId): array
    {
        $processing = $this->isCampaignProcessing($campaignId);
        $lease = $this->getActiveRunnerLease($campaignId);
        $leaseActive = $lease !== null;
        $paused = $this->isCampaignPaused($campaignId);

        return [
            'active' => $processing || $leaseActive,
            'processing' => $processing,
            'lease_active' => $leaseActive,
            'runner_id' => $lease['runner_id'] ?? null,
            'paused' => $paused,
        ];
    }

    /**
     * Invoke an optional recipient progress callback cleanly.
     */
    protected function notifyProgress(?callable $callback, array $payload): void
    {
        if ($callback !== null) {
            $callback($payload);
        }
    }

    /**
     * Processes queued and scheduled campaigns.
     * Enforces rate limiting, concurrency protection, and intelligent retries.
     *
     * @param int|null $maxEmails Maximum emails to process in this run
     * @param int|null $maxExecutionSeconds Maximum run time in seconds
     * @param string|null $campaignId Optional specific Campaign UUID to restrict processing to
     * @param string|null $campaignSubject Optional exact campaign subject to restrict processing to
     * @param bool $useUniqueCampaignName Trigger each recipient with an explicitly generated unique Pabbly campaign name
     * @param callable|null $onRecipientProcessed Optional callback invoked after each recipient outcome
     * @return int Count of dispatched emails
     */
    public function processQueuedEmails(
        ?int $maxEmails = null,
        ?int $maxExecutionSeconds = null,
        ?string $campaignId = null,
        ?string $campaignSubject = null,
        bool $useUniqueCampaignName = false,
        ?callable $onRecipientProcessed = null,
        bool &$lockedByAnotherWorker = false
    ): int {
        $startTime = microtime(true);
        $now = Carbon::now();
        $processedCount = 0;
        $lockedByAnotherWorker = false;

        $pabblyApiKey = (string) config('pabbly.api_key', '');

        $targetCampaignId = $campaignId !== null ? trim($campaignId) : null;
        $targetSubject = $campaignSubject !== null ? trim($campaignSubject) : null;
        $isTargeted = ($targetCampaignId !== null && $targetCampaignId !== '')
            || ($targetSubject !== null && $targetSubject !== '');

        // Promote any due scheduled campaigns to 'queued' before rate-limit check so status stays accurate
        $this->promoteDueScheduledCampaigns($targetCampaignId, $targetSubject);

        // Global Rate-Limit Cooldown Check: avoid hammering provider if active cooldown
        if ($this->rateLimiter->isInCooldown($pabblyApiKey)) {
            $rem = $this->rateLimiter->getCooldownRemainingSeconds($pabblyApiKey);
            Log::info("[CampaignProcessing] Global Pabbly rate-limit cooldown active ({$rem}s remaining). Skipping queue run.");
            return 0;
        }

        // Find campaigns in 'queued', 'sending', or 'scheduled' (whose time has arrived),
        // or approved/completed when explicitly targeting a campaign with remaining queued rows.
        $campaignsQuery = Campaign::with('user');

        if ($targetCampaignId !== null && $targetCampaignId !== '') {
            $campaignsQuery->where('id', $targetCampaignId);
        }
        if ($targetSubject !== null && $targetSubject !== '') {
            $campaignsQuery->where('subject', $targetSubject);
        }

        $campaigns = $campaignsQuery
            ->where(function ($query) use ($now, $isTargeted) {
                $statuses = $isTargeted ? ['approved', 'queued', 'sending', 'completed'] : ['queued', 'sending'];
                $query->whereIn('status', $statuses)
                      ->orWhere(function ($q) use ($now) {
                          $q->where('status', 'scheduled')
                            ->where(function ($sq) use ($now) {
                                $sq->whereNull('scheduled_at')
                                   ->orWhere('scheduled_at', '<=', $now);
                            });
                      });
            })
            ->orderBy('created_at', 'asc')
            ->get();

        foreach ($campaigns as $campaign) {
            // Execution limit checks
            if ($maxEmails !== null && $processedCount >= $maxEmails) {
                break;
            }
            if ($maxExecutionSeconds !== null && (microtime(true) - $startTime) >= $maxExecutionSeconds) {
                break;
            }

            // Check if Pabbly entered cooldown during loop
            if ($this->rateLimiter->isInCooldown($pabblyApiKey)) {
                break;
            }

            // STRICT SEND-TIME APPROVAL SHIELD: Must be fully approved to send emails
            if (!$campaign->isFullyApproved()) {
                Log::warning("[CampaignProcessing] Campaign {$campaign->id} is not fully approved. Status: {$campaign->status}. Skipping sending.");
                continue;
            }

            $currentCampaignId = $campaign->id;
            if ($this->isCampaignPaused($currentCampaignId)) {
                Log::info("[CampaignProcessing] Campaign {$currentCampaignId} queue is manually paused. Skipping.");
                continue;
            }

            $lockTtl = $maxExecutionSeconds !== null
                ? max(120, $maxExecutionSeconds + 60)
                : 3600;
            $campaignLock = Cache::lock($this->campaignLockKey($currentCampaignId), $lockTtl);
            if (!$campaignLock->get()) {
                Log::info("[CampaignProcessing] Campaign {$currentCampaignId} is currently locked by another worker. Skipping.");
                if ($isTargeted) {
                    $lockedByAnotherWorker = true;
                }
                continue;
            }

            try {
                Cache::put($this->campaignProcessingMarkerKey($currentCampaignId), [
                    'started_at' => time(),
                    'expires_at' => time() + $lockTtl,
                ], $lockTtl);
                $lastLockRefresh = microtime(true);

                $campaignId = $currentCampaignId;
                $appUsername = $campaign->user ? $campaign->user->username : 'admin';

                // Transition status to 'sending' if 'approved', 'queued', or 'scheduled'
                if (in_array($campaign->status, ['approved', 'queued', 'scheduled'], true)) {
                    $campaign->update(['status' => 'sending']);
                }
                if (in_array($campaign->status, ['approved', 'queued', 'sending', 'scheduled'], true)) {
                    RecipientLog::where('campaign_id', $campaignId)
                        ->where('delivery_status', 'scheduled')
                        ->update(['delivery_status' => 'queued']);
                    \App\Models\CampaignMember::where('campaign_id', $campaignId)
                        ->where('status', 'scheduled')
                        ->update(['status' => 'queued']);
                }

                // Find all queued approved unsent recipients eligible for dispatch (not in retry delay)
                $recipients = $this->getEligibleQueuedQuery($campaignId, readyForRetryOnly: true)
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                if ($recipients->isEmpty()) {
                    $waitingRetry = $this->getEarliestRetryTimestamp($campaignId) !== null;

                    if (!$waitingRetry) {
                        // No more queued recipients and none waiting for retry, mark completed
                        $campaign->update(['status' => 'completed']);
                        $this->clearCampaignQueueControlState($campaignId);
                    }
                    continue;
                }

                $fromEmail = $campaign->from_address ?: config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com');
                if ($fromEmail === 'rma@proitbuyer.com' || str_ends_with($fromEmail, '@proitbuyer.com')) {
                    $fromEmail = config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com');
                }
                $fromName = config('pabbly.from_name', 'anil patel');
                $deliveryServerId = config('pabbly.delivery_server_id', 'send-with-us');

                $campaignHaltedDueToCooldown = false;
                $campaignHaltedDueToPause = false;

                foreach ($recipients as $recipient) {
                    // Check execution limits
                    if ($maxEmails !== null && $processedCount >= $maxEmails) {
                        break 2;
                    }
                    if ($maxExecutionSeconds !== null && (microtime(true) - $startTime) >= $maxExecutionSeconds) {
                        break 2;
                    }

                    if ($this->isCampaignPaused($campaignId)) {
                        Log::info("[CampaignProcessing] Campaign {$campaignId} was paused mid-batch. Halting cleanly.");
                        $campaignHaltedDueToPause = true;
                        break;
                    }

                    if ((microtime(true) - $lastLockRefresh) >= 30) {
                        $campaignLock->refresh($lockTtl);
                        Cache::put($this->campaignProcessingMarkerKey($campaignId), [
                            'started_at' => time(),
                            'expires_at' => time() + $lockTtl,
                        ], $lockTtl);
                        $lastLockRefresh = microtime(true);
                    }

                // Check Pabbly cooldown before each recipient
                if ($this->rateLimiter->isInCooldown($pabblyApiKey)) {
                    $campaignHaltedDueToCooldown = true;
                    break;
                }

                // CONCURRENCY & DUPLICATE DISPATCH SHIELD
                // Acquire an atomic lock on this recipient record (expires in 60s)
                $recipientLock = Cache::lock("pabbly:recipient_lock:{$recipient->id}", 60);
                if (!$recipientLock->get()) {
                    // Another concurrent worker/process is actively processing this recipient
                    continue;
                }

                try {
                    // Fresh database check: Ensure recipient was not already sent or modified
                    $recipient->refresh();
                    if ($recipient->delivery_status !== 'queued') {
                        continue;
                    }
                    if ($recipient->sent_at !== null) {
                        continue;
                    }
                    if ($this->hasRetryColumns() && $recipient->next_retry_at && $recipient->next_retry_at->isFuture()) {
                        continue;
                    }

                    $recLogId = $recipient->id;
                    $recordId = $recipient->salesforce_record_id;
                    $email = $recipient->email;

                    // MANDATORY DIRECT SUPPRESSION CHECK (RACE-CONDITION SHIELD)
                    if (app(EmailSuppressionService::class)->isSuppressed($email)) {
                        Log::warning("[CampaignProcessing] Immediate send-time suppression caught: {$email} is suppressed.");

                        $recipient->update([
                            'decision' => 'blocked',
                            'decision_reason' => 'GLOBAL_SUPPRESSION',
                            'delivery_status' => 'blocked',
                            'validated_at' => Carbon::now(),
                        ]);

                        if ($recipient->campaign_member_id) {
                            \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                                'status' => 'blocked',
                            ]);
                        }

                        $campaign->decrement('total_approved');
                        $campaign->increment('total_blocked');
                        $this->notifyProgress($onRecipientProcessed, [
                            'status' => 'blocked',
                            'reason' => 'GLOBAL_SUPPRESSION',
                            'email' => $email,
                            'recipient_log_id' => $recLogId,
                        ]);
                        continue;
                    }

                    // MANDATORY FINAL SEND-TIME REVALIDATION AGAINST SALESFORCE CRM
                    $isRawRecipient = str_starts_with($recordId ?? '', 'RAW_') || $recordId === 'N/A' || ($recipient->salesforce_object ?? '') === 'Raw';

                    if ($isRawRecipient) {
                        $isEligible = true;
                        $reason = null;
                        $sfRecord = [
                            'id' => $recordId,
                            'name' => $email,
                            'email' => $email,
                            'first_name' => '',
                            'last_name' => '',
                            'company' => '',
                            'object_type' => 'Contact',
                        ];
                    } elseif ($recordId && !str_starts_with($recordId, '003SF0000000_')) {
                        [$isEligible, $reason, $sfRecord] = $this->sfService->checkRecipientEligibility($recordId, $appUsername);
                    } else {
                        [$isEligible, $reason, $sfRecord] = $this->sfService->checkRecipientEligibilityByEmail($email, $appUsername);
                    }

                    if (!$isEligible) {
                        Log::info("[CampaignProcessing] Recipient {$email} blocked at send-time: {$reason}");

                        $recipient->update([
                            'decision' => 'blocked',
                            'decision_reason' => $reason,
                            'delivery_status' => 'blocked',
                            'validated_at' => Carbon::now(),
                        ]);

                        if ($recipient->campaign_member_id) {
                            \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                                'status' => 'blocked',
                            ]);
                        }

                        $campaign->decrement('total_approved');
                        $campaign->increment('total_blocked');
                        $this->notifyProgress($onRecipientProcessed, [
                            'status' => 'blocked',
                            'reason' => $reason,
                            'email' => $email,
                            'recipient_log_id' => $recLogId,
                        ]);
                        continue;
                    }

                    // Render complete delivered email (subject, body, signature, attachments, unsubscribe footer, pixel)
                    $rendered = $this->emailRenderer->render(
                        $campaign,
                        $sfRecord ?: $recipient,
                        $campaign->user,
                        includeTrackingPixel: true,
                        overrideTrackingToken: $recipient->tracking_token
                    );

                    $personalizedSubject = $rendered['subject'];
                    $finalBody = $rendered['html'];
                    $recipientName = $rendered['recipient_name'];

                    $providerMsgId = 'msg-' . Str::random(16);
                    $sentAt = Carbon::now();

                    // Send via Pabbly if configured, or simulate if testing
                    $usePabbly = !empty($pabblyApiKey) && (!app()->environment('testing') || config('pabbly.force_pabbly_in_testing', false));

                    $uniquePabblyCampaignName = $useUniqueCampaignName
                        ? $this->pabblyService->buildGuaranteedUniqueCampaignName(
                            $personalizedSubject ?: $campaign->subject,
                            $recLogId
                        )
                        : null;

                    if ($usePabbly) {
                        $existingPabblyId = $recipient->provider_message_id;
                        if ($existingPabblyId && str_starts_with($existingPabblyId, 'msg-')) {
                            $existingPabblyId = null;
                        }

                        try {
                            $replyToEmail = trim((string) ($campaign->reply_to ?: ($campaign->user?->email ?: config('pabbly.reply_to', 'support@b2bexportsllc.com'))));
                            $pabblyResult = $this->pabblyService->sendEmail(
                                $email,
                                $recipientName,
                                $personalizedSubject,
                                $finalBody,
                                $fromEmail,
                                $fromName,
                                $deliveryServerId,
                                $replyToEmail,
                                campaignName: $uniquePabblyCampaignName,
                                existingPabblyCampaignId: $existingPabblyId,
                                exactCampaignName: $useUniqueCampaignName
                            );

                            $providerMsgId = $pabblyResult['pabbly_campaign_id'] ?? $providerMsgId;

                            $sentPayload = $this->enrichPayloadWithLocation([
                                'delivery_status' => 'sent',
                                'provider_message_id' => $providerMsgId,
                                'error_message' => null,
                                'sent_at' => $sentAt,
                                'validated_at' => $sentAt,
                            ], $recipient, $sfRecord);
                            if ($this->hasRetryColumns()) {
                                $sentPayload['next_retry_at'] = null;
                            }
                            $recipient->update($sentPayload);

                            if ($recipient->campaign_member_id) {
                                \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                                    'status' => 'sent',
                                ]);
                            }

                            $processedCount++;
                            $this->notifyProgress($onRecipientProcessed, [
                                'status' => 'sent',
                                'email' => $email,
                                'recipient_log_id' => $recLogId,
                                'pabbly_campaign_id' => $providerMsgId,
                                'pabbly_campaign_name' => $pabblyResult['pabbly_campaign_name'] ?? $uniquePabblyCampaignName,
                            ]);
                        } catch (PabblyRateLimitException $e) {
                            $this->handleRateLimitFailure($recipient, $e, $campaignId, $pabblyApiKey);
                            $this->notifyProgress($onRecipientProcessed, [
                                'status' => 'retrying',
                                'email' => $email,
                                'recipient_log_id' => $recLogId,
                                'error' => $e->getMessage(),
                            ]);
                            $campaignHaltedDueToCooldown = true;
                            break;
                        } catch (PabblyApiException $e) {
                            if ($e->isRetryable()) {
                                $this->handleRetryableFailure($recipient, $e, $campaignId, $pabblyApiKey);
                                $this->notifyProgress($onRecipientProcessed, [
                                    'status' => 'retrying',
                                    'email' => $email,
                                    'recipient_log_id' => $recLogId,
                                    'error' => $e->getMessage(),
                                ]);
                                $campaignHaltedDueToCooldown = true;
                                break;
                            } else {
                                $this->handlePermanentFailure($recipient, $e);
                                $this->notifyProgress($onRecipientProcessed, [
                                    'status' => 'failed',
                                    'email' => $email,
                                    'recipient_log_id' => $recLogId,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        } catch (Throwable $e) {
                            if (stripos($e->getMessage(), 'Too many requests') !== false || stripos($e->getMessage(), 'rate limit') !== false) {
                                $rateLimitEx = new PabblyRateLimitException($e->getMessage(), 429);
                                $this->handleRateLimitFailure($recipient, $rateLimitEx, $campaignId, $pabblyApiKey);
                                $this->notifyProgress($onRecipientProcessed, [
                                    'status' => 'retrying',
                                    'email' => $email,
                                    'recipient_log_id' => $recLogId,
                                    'error' => $e->getMessage(),
                                ]);
                                $campaignHaltedDueToCooldown = true;
                                break;
                            } else {
                                $this->handlePermanentFailure($recipient, $e);
                                $this->notifyProgress($onRecipientProcessed, [
                                    'status' => 'failed',
                                    'email' => $email,
                                    'recipient_log_id' => $recLogId,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                    } else {
                        // Simulated dispatch (for testing environment)
                        $simPayload = $this->enrichPayloadWithLocation([
                            'delivery_status' => 'sent',
                            'provider_message_id' => $providerMsgId,
                            'sent_at' => $sentAt,
                            'validated_at' => $sentAt,
                            'error_message' => null,
                        ], $recipient, $sfRecord);
                        if ($this->hasRetryColumns()) {
                            $simPayload['next_retry_at'] = null;
                        }
                        $recipient->update($simPayload);

                        if ($recipient->campaign_member_id) {
                            \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                                'status' => 'sent',
                            ]);
                        }

                        $processedCount++;
                        $this->notifyProgress($onRecipientProcessed, [
                            'status' => 'sent',
                            'email' => $email,
                            'recipient_log_id' => $recLogId,
                            'pabbly_campaign_id' => $providerMsgId,
                            'pabbly_campaign_name' => $uniquePabblyCampaignName,
                        ]);
                    }
                } finally {
                    $recipientLock->release();
                }
            }

                // Check if all queued recipients for this campaign have finished (unless paused due to cooldown or manual pause)
                if (!$campaignHaltedDueToCooldown && !$campaignHaltedDueToPause) {
                    $remaining = $this->countRemainingQueued($campaignId);

                    if ($remaining === 0) {
                        $campaign->update(['status' => 'completed']);
                        $this->clearCampaignQueueControlState($campaignId);
                    }
                }
            } finally {
                Cache::forget($this->campaignProcessingMarkerKey($currentCampaignId));
                $campaignLock->release();
            }
        }

        return $processedCount;
    }

    /**
     * Handle temporary rate-limiting (429) failures with exponential backoff and retry scheduling.
     */
    protected function handleRateLimitFailure(
        RecipientLog $recipient,
        PabblyRateLimitException $e,
        string $campaignId,
        string $apiKey
    ): void {
        $maxRetries = (int) config('pabbly.max_retry_attempts', 5);
        $currentRetries = (int) $recipient->retry_count;
        $pabblyCampaignId = $e->getPabblyCampaignId() ?: $recipient->provider_message_id;

        $delay = $this->rateLimiter->calculateBackoffDelay($currentRetries + 1, $e->getRetryAfter());
        $nextRetryAt = Carbon::now()->addSeconds($delay);

        if ($currentRetries < $maxRetries) {
            $newRetries = $currentRetries + 1;
            $msg = "Rate limit hit (HTTP 429). Attempt {$newRetries}/{$maxRetries} scheduled for retry at {$nextRetryAt->format('Y-m-d H:i:s')} (cooldown {$delay}s). Provider: {$e->getMessage()}";

            $updateData = [
                'delivery_status' => 'queued',
                'error_message' => $msg,
                'validated_at' => Carbon::now(),
            ];
            if ($this->hasRetryColumns()) {
                $updateData['retry_count'] = $newRetries;
                $updateData['next_retry_at'] = $nextRetryAt;
            }
            if ($pabblyCampaignId) {
                $updateData['provider_message_id'] = $pabblyCampaignId;
            }

            $recipient->update($updateData);

            if ($recipient->campaign_member_id) {
                \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                    'status' => 'queued',
                ]);
            }

            $this->rateLimiter->setCooldown($apiKey, $delay, "Rate limit hit on {$recipient->email} (attempt {$newRetries}/{$maxRetries})");

            Log::warning("[CampaignProcessing] Recipient {$recipient->email} (campaign {$campaignId}) rate-limited. Retry {$newRetries}/{$maxRetries} scheduled at {$nextRetryAt->format('Y-m-d H:i:s')}.");
        } else {
            $msg = "Pabbly dispatch failed: Rate limit retry attempts exhausted ({$maxRetries}/{$maxRetries}). {$e->getMessage()}";
            $updateData = [
                'delivery_status' => 'failed',
                'error_message' => $msg,
                'validated_at' => Carbon::now(),
            ];
            if ($pabblyCampaignId) {
                $updateData['provider_message_id'] = $pabblyCampaignId;
            }

            $recipient->update($updateData);

            if ($recipient->campaign_member_id) {
                \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                    'status' => 'failed',
                ]);
            }

            Log::error("[CampaignProcessing] Recipient {$recipient->email} (campaign {$campaignId}) permanently failed after {$maxRetries} rate limit retries.");
        }
    }

    /**
     * Handle temporary 5xx server or connection failures with exponential backoff.
     */
    protected function handleRetryableFailure(
        RecipientLog $recipient,
        PabblyApiException $e,
        string $campaignId,
        string $apiKey
    ): void {
        $maxRetries = (int) config('pabbly.max_retry_attempts', 5);
        $currentRetries = (int) $recipient->retry_count;
        $delay = $this->rateLimiter->calculateBackoffDelay($currentRetries + 1, $e->getRetryAfter());
        $nextRetryAt = Carbon::now()->addSeconds($delay);

        if ($currentRetries < $maxRetries) {
            $newRetries = $currentRetries + 1;
            $msg = "Temporary provider error ({$e->getStatusCode()}). Attempt {$newRetries}/{$maxRetries} scheduled for retry at {$nextRetryAt->format('Y-m-d H:i:s')}. Provider: {$e->getMessage()}";

            $updateData = [
                'delivery_status' => 'queued',
                'error_message' => $msg,
                'validated_at' => Carbon::now(),
            ];
            if ($this->hasRetryColumns()) {
                $updateData['retry_count'] = $newRetries;
                $updateData['next_retry_at'] = $nextRetryAt;
            }

            $recipient->update($updateData);

            if ($recipient->campaign_member_id) {
                \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                    'status' => 'queued',
                ]);
            }

            $this->rateLimiter->setCooldown($apiKey, min(30, $delay), "Temporary 5xx provider error on {$recipient->email}");
            Log::warning("[CampaignProcessing] Temporary provider error for {$recipient->email} (status {$e->getStatusCode()}). Retry {$newRetries}/{$maxRetries} scheduled at {$nextRetryAt->format('Y-m-d H:i:s')}.");
        } else {
            $this->handlePermanentFailure($recipient, $e);
        }
    }

    /**
     * Backfill empty geolocation fields on a recipient update payload from CRM data.
     */
    protected function enrichPayloadWithLocation(array $payload, RecipientLog $recipient, ?array $sfRecord): array
    {
        if (!empty($recipient->country)) {
            return $payload;
        }

        $record = $sfRecord;
        if (empty($record['country']) && !empty($recipient->email)) {
            $record = $this->sfService->getSalesforceRecordByEmail($recipient->email);
        }
        if (empty($record['country']) && !empty($recipient->email)) {
            $record = $this->sfService->inferLocationFromEmailDomain($recipient->email);
        }

        if (!empty($record['country'])) {
            $payload['country'] = $record['country'];
            if (empty($recipient->region) && !empty($record['region'])) {
                $payload['region'] = $record['region'];
            }
            if (empty($recipient->city) && !empty($record['city'])) {
                $payload['city'] = $record['city'];
            }
        }

        return $payload;
    }

    /**
     * Handle permanent non-retryable provider failure (e.g. 400 Bad Request, 401 Unauthorized, 403, 404, 422).
     */
    protected function handlePermanentFailure(RecipientLog $recipient, Throwable $e): void
    {
        $errorMsg = $e->getMessage();
        Log::error("[CampaignProcessing] Failed to send email to {$recipient->email} via Pabbly: " . $errorMsg);

        $failPayload = $this->enrichPayloadWithLocation([
            'delivery_status' => 'failed',
            'error_message' => $errorMsg,
            'validated_at' => Carbon::now(),
        ], $recipient, null);
        $recipient->update($failPayload);

        if ($recipient->campaign_member_id) {
            \App\Models\CampaignMember::where('id', $recipient->campaign_member_id)->update([
                'status' => 'failed',
            ]);
        }
    }
}
