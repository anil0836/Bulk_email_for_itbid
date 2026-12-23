<?php

namespace App\Services;

use App\Models\RecipientLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PabblyBounceSyncService
{
    public const SUMMARY_CACHE_KEY = 'pabbly:bounce_sync:summary';

    protected ?bool $hasBounceTypeCol = null;
    protected ?bool $hasBouncedAtCol = null;

    public function __construct(
        protected PabblyService $pabblyService,
        protected EmailSuppressionService $suppressionService,
        protected ?ReportingResetService $resetService = null
    ) {}

    protected function resetService(): ReportingResetService
    {
        return $this->resetService ?: ($this->resetService = app(ReportingResetService::class));
    }

    protected function hasBounceTypeColumn(): bool
    {
        if ($this->hasBounceTypeCol === null) {
            try {
                $this->hasBounceTypeCol = Schema::hasColumn('recipient_logs', 'bounce_type');
            } catch (\Throwable) {
                $this->hasBounceTypeCol = false;
            }
        }
        return $this->hasBounceTypeCol;
    }

    protected function hasBouncedAtColumn(): bool
    {
        if ($this->hasBouncedAtCol === null) {
            try {
                $this->hasBouncedAtCol = Schema::hasColumn('recipient_logs', 'bounced_at');
            } catch (\Throwable) {
                $this->hasBouncedAtCol = false;
            }
        }
        return $this->hasBouncedAtCol;
    }

    /**
     * Get cached metadata from the most recent Pabbly bounce API synchronization.
     */
    public function getLastSyncSummary(): ?array
    {
        $summary = Cache::get(self::SUMMARY_CACHE_KEY);
        return is_array($summary) ? $summary : null;
    }

    /**
     * Synchronize hard and soft bounce statuses from Pabbly API v2 into recipient_logs
     * and global_suppression (hard bounces only).
     *
     * Strategy:
     * 1. Bulk subscriber pass: GET /subscribers?status=bounced&limit=100 (fast; ~15 calls for ~1,400 bounces).
     * 2. Targeted campaign pass: GET /campaigns/{provider_message_id} (optional; captures exact bounceReasonStats
     *    and any softBounced counts not reflected in subscriber list).
     */
    public function sync(
        ?string $campaignId = null,
        int $maxPages = 50,
        int $checkCampaigns = 25,
        bool $dryRun = false,
        bool $forceCampaignRecheck = false
    ): array {
        $apiKey = trim((string) config('pabbly.api_key', ''));
        if ($apiKey === '') {
            return [
                'success' => false,
                'error' => 'PABBLY_API_KEY is not configured.',
            ];
        }

        $lock = Cache::lock('pabbly:bounce_sync_lock', 120);
        if (!$lock->get()) {
            return [
                'success' => false,
                'locked' => true,
                'error' => 'A Pabbly bounce sync is already running. Please try again in a moment.',
            ];
        }

        try {
            $resetUtc = $this->resetService()->getResetTimestampUtc();
            $hasBounceType = $this->hasBounceTypeColumn();
            $hasBouncedAt = $this->hasBouncedAtColumn();

            $statsResp = $this->pabblyService->getSubscriberOverviewStats();
            $statusAnalytics = $statsResp['data']['statusAnalytics'] ?? [];

            $bulk = $this->pabblyService->getAllBouncedSubscribers($maxPages, 100);
            $bouncedByEmail = $bulk['subscribers'];

            $result = [
                'success' => true,
                'dry_run' => $dryRun,
                'campaign_id' => $campaignId,
                'synced_at' => Carbon::now('UTC')->toIso8601String(),
                'pabbly_stats_bounced' => isset($statusAnalytics['bounced']) ? (int) $statusAnalytics['bounced'] : $bulk['total_items'],
                'pabbly_fetched_bounced' => count($bouncedByEmail),
                'pabbly_hard_bounced' => $bulk['hard_count'],
                'pabbly_soft_bounced' => $bulk['soft_count'],
                'pabbly_unknown_bounced' => $bulk['unknown_count'],
                'pages_fetched' => $bulk['pages_fetched'],
                'fetch_complete' => $bulk['complete'],
                'matched_emails' => 0,
                'logs_updated' => 0,
                'hard_logs_updated' => 0,
                'soft_logs_updated' => 0,
                'unknown_logs_updated' => 0,
                'suppressions_added' => 0,
                'historical_suppressions_only' => 0,
                'campaigns_checked' => 0,
                'campaign_bounces_found' => 0,
            ];

            $existingSuppressedSet = array_flip(
                \App\Models\GlobalSuppression::query()
                    ->where('status', 'suppressed')
                    ->pluck('normalized_email')
                    ->map(fn ($e) => strtolower(trim((string) $e)))
                    ->all()
            );

            // 1. Bulk subscriber bounce matching against local recipient_logs
            if (!empty($bouncedByEmail)) {
                $emails = array_keys($bouncedByEmail);
                $driver = DB::connection()->getDriverName();
                $isCaseInsensitive = in_array($driver, ['mysql', 'mariadb'], true);

                foreach (array_chunk($emails, 400) as $emailChunk) {
                    $query = RecipientLog::query()
                        ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
                        ->select('recipient_logs.*');

                    if ($resetUtc) {
                        $query->where('campaigns.created_at', '>=', $resetUtc->format('Y-m-d H:i:s'));
                    }
                    if (!empty($campaignId)) {
                        $query->where('recipient_logs.campaign_id', $campaignId);
                    }

                    if ($isCaseInsensitive) {
                        $query->whereIn('recipient_logs.email', $emailChunk);
                    } else {
                        $placeholders = implode(',', array_fill(0, count($emailChunk), '?'));
                        $query->whereRaw("LOWER(recipient_logs.email) IN ({$placeholders})", $emailChunk);
                    }

                    $logsByEmail = $query
                        ->orderByRaw('COALESCE(recipient_logs.sent_at, recipient_logs.created_at) DESC')
                        ->orderByDesc('recipient_logs.id')
                        ->get()
                        ->groupBy(fn (RecipientLog $log) => strtolower(trim((string) $log->email)));

                    foreach ($emailChunk as $email) {
                        $sub = $bouncedByEmail[$email] ?? null;
                        if (!$sub) {
                            continue;
                        }

                        $bounceType = $sub['bounce_type']; // 'hard_bounce' | 'soft_bounce' | null
                        $bounceTime = $this->parseTimestamp($sub['updated_at'] ?? null);
                        $isHistoricalBounce = $bounceTime !== null && $this->resetService()->isHistoricalTimestamp($bounceTime);

                        /** @var \Illuminate\Support\Collection<int, RecipientLog>|null $matchingLogs */
                        $matchingLogs = $logsByEmail->get($email);
                        if (!$matchingLogs || $matchingLogs->isEmpty()) {
                            // Still suppress hard bounces (and historical bounced addresses) globally so future sends are blocked.
                            if (!$dryRun && $bounceType === 'hard_bounce') {
                                if ($this->ensureHardBounceSuppressed($email, 'Hard Bounce via Pabbly API', null, null, $sub, $existingSuppressedSet)) {
                                    $result['suppressions_added']++;
                                }
                                if ($isHistoricalBounce) {
                                    $result['historical_suppressions_only']++;
                                }
                            }
                            continue;
                        }

                        if ($isHistoricalBounce) {
                            if (!$dryRun && $bounceType === 'hard_bounce') {
                                if ($this->ensureHardBounceSuppressed($email, 'Hard Bounce via Pabbly API (Historical)', null, null, $sub, $existingSuppressedSet)) {
                                    $result['suppressions_added']++;
                                }
                                $result['historical_suppressions_only']++;
                            }
                            continue;
                        }

                        $targetLog = $this->selectTargetLogForBounce($matchingLogs, $bounceTime, $sub);
                        if (!$targetLog) {
                            // Keep local log untouched (e.g. pre-dispatch failure or confirmed open),
                            // while still honoring hard-bounce global suppression from Pabbly.
                            if (!$dryRun && $bounceType === 'hard_bounce') {
                                if ($this->ensureHardBounceSuppressed($email, 'Hard Bounce via Pabbly API', null, null, $sub, $existingSuppressedSet)) {
                                    $result['suppressions_added']++;
                                }
                            }
                            continue;
                        }

                        $result['matched_emails']++;

                        $needsStatusUpdate = $targetLog->delivery_status !== 'bounce';
                        $needsTypeUpdate = $hasBounceType && $bounceType !== null && (
                            $targetLog->bounce_type === null
                            || ($targetLog->bounce_type === 'soft_bounce' && $bounceType === 'hard_bounce')
                        );
                        $needsBouncedAt = $hasBouncedAt && $bounceTime !== null && $targetLog->bounced_at === null;

                        $defaultReason = match ($bounceType) {
                            'hard_bounce' => 'Hard Bounce (Pabbly API)',
                            'soft_bounce' => 'Soft Bounce (Pabbly API)',
                            default => 'Bounced (Pabbly API)',
                        };
                        $needsReason = empty(trim((string) $targetLog->error_message));

                        if ($needsStatusUpdate || $needsTypeUpdate || $needsBouncedAt || $needsReason) {
                            if (!$dryRun) {
                                $updates = ['delivery_status' => 'bounce'];
                                if ($hasBounceType && ($needsTypeUpdate || ($needsStatusUpdate && $bounceType !== null))) {
                                    $updates['bounce_type'] = $bounceType;
                                }
                                if ($hasBouncedAt && $targetLog->bounced_at === null) {
                                    $updates['bounced_at'] = $bounceTime ?: Carbon::now('UTC');
                                }
                                if ($needsReason) {
                                    $updates['error_message'] = $defaultReason;
                                }
                                $targetLog->update($updates);

                                if ($targetLog->campaign_member_id) {
                                    \App\Models\CampaignMember::where('id', $targetLog->campaign_member_id)
                                        ->whereNotIn('status', ['unsubscribed', 'spam_complaint'])
                                        ->update(['status' => 'bounce']);
                                }
                            }

                            $result['logs_updated']++;
                            if ($bounceType === 'hard_bounce') {
                                $result['hard_logs_updated']++;
                            } elseif ($bounceType === 'soft_bounce') {
                                $result['soft_logs_updated']++;
                            } else {
                                $result['unknown_logs_updated']++;
                            }
                        }

                        // Globally suppress hard bounces (soft bounces are tracked without permanent global suppression).
                        if (!$dryRun && $bounceType === 'hard_bounce') {
                            if ($this->ensureHardBounceSuppressed(
                                $email,
                                $defaultReason,
                                $targetLog->campaign_id,
                                $targetLog->provider_message_id,
                                $sub,
                                $existingSuppressedSet
                            )) {
                                $result['suppressions_added']++;
                            }
                        }
                    }
                }
            }

            // 2. Targeted per-campaign detail pass (catches softBounced not listed as status=bounced and enriches bounceReasonStats)
            if ($checkCampaigns > 0) {
                $campaignStats = $this->syncIndividualCampaignStats(
                    campaignId: $campaignId,
                    limit: $checkCampaigns,
                    dryRun: $dryRun,
                    forceRecheck: $forceCampaignRecheck,
                    existingSuppressedSet: $existingSuppressedSet
                );
                $result['campaigns_checked'] = $campaignStats['checked'];
                $result['campaign_bounces_found'] = $campaignStats['bounces_found'];
                $result['logs_updated'] += $campaignStats['logs_updated'];
                $result['hard_logs_updated'] += $campaignStats['hard_logs_updated'];
                $result['soft_logs_updated'] += $campaignStats['soft_logs_updated'];
                $result['suppressions_added'] += $campaignStats['suppressions_added'];
            }

            if (!$dryRun && empty($campaignId)) {
                Cache::put(self::SUMMARY_CACHE_KEY, [
                    'synced_at' => $result['synced_at'],
                    'pabbly_total_bounced' => $result['pabbly_stats_bounced'],
                    'pabbly_hard_bounced' => $result['pabbly_hard_bounced'],
                    'pabbly_soft_bounced' => $result['pabbly_soft_bounced'],
                    'pabbly_unknown_bounced' => $result['pabbly_unknown_bounced'],
                    'fetch_complete' => $result['fetch_complete'],
                    'logs_updated' => $result['logs_updated'],
                    'campaigns_checked' => $result['campaigns_checked'],
                ], now()->addDays(7));
            }

            Log::info('[PabblyBounceSync] Completed sync.', $result);

            return $result;
        } catch (\Throwable $e) {
            Log::error('[PabblyBounceSync] Sync failed: ' . $e->getMessage(), [
                'campaign_id' => $campaignId,
            ]);

            return [
                'success' => false,
                'error' => 'Pabbly bounce sync failed: ' . $e->getMessage(),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Query GET /campaigns/{provider_message_id} for a capped batch of local RecipientLog rows
     * to capture Pabbly totalStats.hardBounced / softBounced and bounceReasonStats.
     */
    protected function syncIndividualCampaignStats(
        ?string $campaignId,
        int $limit,
        bool $dryRun,
        bool $forceRecheck,
        array &$existingSuppressedSet
    ): array {
        $stats = [
            'checked' => 0,
            'bounces_found' => 0,
            'logs_updated' => 0,
            'hard_logs_updated' => 0,
            'soft_logs_updated' => 0,
            'suppressions_added' => 0,
        ];

        $hasBounceType = $this->hasBounceTypeColumn();
        $hasBouncedAt = $this->hasBouncedAtColumn();
        $resetUtc = $this->resetService()->getResetTimestampUtc();

        $query = RecipientLog::query()
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->select('recipient_logs.*')
            ->whereNotNull('recipient_logs.provider_message_id')
            ->where('recipient_logs.provider_message_id', '!=', '')
            ->whereIn('recipient_logs.delivery_status', ['sent', 'delivered', 'bounce']);

        if ($resetUtc) {
            $query->where('campaigns.created_at', '>=', $resetUtc->format('Y-m-d H:i:s'));
        }
        if (!empty($campaignId)) {
            $query->where('recipient_logs.campaign_id', $campaignId);
        }

        // Prioritize bounce rows needing reason/type enrichment first, then sent, then delivered.
        $candidates = $query
            ->orderByRaw("CASE WHEN recipient_logs.delivery_status = 'bounce' THEN 0 WHEN recipient_logs.delivery_status = 'sent' THEN 1 ELSE 2 END ASC")
            ->orderByDesc('recipient_logs.id')
            ->limit(max($limit * 4, 100))
            ->get();

        foreach ($candidates as $log) {
            if ($stats['checked'] >= $limit) {
                break;
            }

            if (!$this->pabblyService->isRealPabblyCampaignId($log->provider_message_id)) {
                continue;
            }

            // Skip already-enriched bounce rows when not forcing recheck.
            $isAlreadyEnrichedBounce = $log->delivery_status === 'bounce'
                && (!$hasBounceType || !empty($log->bounce_type))
                && !empty($log->error_message)
                && !str_contains($log->error_message, '(Pabbly API)');

            if (!$forceRecheck && $isAlreadyEnrichedBounce) {
                continue;
            }

            $checkCacheKey = 'pabbly:bounce_check:log:' . $log->id;
            if (!$forceRecheck && !$dryRun && Cache::has($checkCacheKey)) {
                continue;
            }

            $response = $this->pabblyService->getCampaignDetails((string) $log->provider_message_id);
            $stats['checked']++;

            if (!$dryRun) {
                Cache::put($checkCacheKey, time(), now()->addHours(6));
            }

            $info = $this->pabblyService->extractCampaignBounceInfo($response);
            if (!$info || !$info['is_bounced']) {
                continue;
            }

            $stats['bounces_found']++;
            $bounceType = $info['bounce_type'];
            $label = match ($bounceType) {
                'hard_bounce' => 'Hard Bounce',
                'soft_bounce' => 'Soft Bounce',
                default => 'Bounced',
            };
            $reasonText = !empty($info['reason'])
                ? "{$label}: {$info['reason']}"
                : "{$label} (Pabbly API)";

            $needsUpdate = $log->delivery_status !== 'bounce'
                || ($hasBounceType && $bounceType !== null && $log->bounce_type !== $bounceType && !($log->bounce_type === 'hard_bounce' && $bounceType === 'soft_bounce'))
                || (!empty($info['reason']) && (empty($log->error_message) || str_contains((string) $log->error_message, '(Pabbly API)')));

            if ($needsUpdate) {
                if (!$dryRun) {
                    $updates = ['delivery_status' => 'bounce'];
                    if ($hasBounceType && $bounceType !== null && !($log->bounce_type === 'hard_bounce' && $bounceType === 'soft_bounce')) {
                        $updates['bounce_type'] = $bounceType;
                    }
                    if ($hasBouncedAt && $log->bounced_at === null) {
                        $updates['bounced_at'] = $this->parseTimestamp($info['updated_at'] ?? null) ?: Carbon::now('UTC');
                    }
                    if (!empty($info['reason']) || empty($log->error_message)) {
                        $updates['error_message'] = $reasonText;
                    }
                    $log->update($updates);

                    if ($log->campaign_member_id) {
                        \App\Models\CampaignMember::where('id', $log->campaign_member_id)
                            ->whereNotIn('status', ['unsubscribed', 'spam_complaint'])
                            ->update(['status' => 'bounce']);
                    }
                }

                $stats['logs_updated']++;
                if ($bounceType === 'hard_bounce') {
                    $stats['hard_logs_updated']++;
                } elseif ($bounceType === 'soft_bounce') {
                    $stats['soft_logs_updated']++;
                }
            }

            if (!$dryRun && $bounceType === 'hard_bounce' && !empty($log->email)) {
                if ($this->ensureHardBounceSuppressed(
                    (string) $log->email,
                    $reasonText,
                    $log->campaign_id,
                    $log->provider_message_id,
                    ['campaign_bounce_info' => $info],
                    $existingSuppressedSet
                )) {
                    $stats['suppressions_added']++;
                }
            }
        }

        return $stats;
    }

    /**
     * Pick the single best matching post-reset RecipientLog row for a bounced subscriber email.
     * Never overwrites unsubscribed/spam_complaint rows, and never converts local pre-dispatch
     * failures (without a real Pabbly campaign ID) into bounces.
     */
    protected function selectTargetLogForBounce($matchingLogs, ?Carbon $bounceTime, array $sub): ?RecipientLog
    {
        $eligible = $matchingLogs->filter(function (RecipientLog $log) use ($bounceTime, $sub) {
            if (in_array($log->delivery_status, ['unsubscribed', 'spam_complaint', 'blocked', 'queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager'], true)) {
                return false;
            }

            // Do not turn a local API/pre-dispatch failure (no real Pabbly ID) into a bounce.
            if ($log->delivery_status === 'failed' && !$this->pabblyService->isRealPabblyCampaignId($log->provider_message_id)) {
                return false;
            }

            // Avoid falsely attributing a bounce to a confirmed open if the subscriber shows opens.
            if ($log->delivery_status === 'opened' && (int) ($sub['total_opens'] ?? 0) > 0) {
                return false;
            }

            if ($bounceTime !== null && $log->sent_at !== null) {
                // Allow a 2-minute buffer for clock skew between our server and Pabbly.
                return $log->sent_at->copy()->setTimezone('UTC')->lte($bounceTime->copy()->addMinutes(2));
            }

            return true;
        });

        if ($eligible->isEmpty()) {
            return null;
        }

        // Prefer already-bounced rows (to backfill bounce_type), otherwise most recently sent eligible row.
        $existingBounce = $eligible->first(fn (RecipientLog $log) => $log->delivery_status === 'bounce');
        return $existingBounce ?: $eligible->first();
    }

    protected function ensureHardBounceSuppressed(
        string $email,
        string $reason,
        ?string $campaignId,
        ?string $messageId,
        array $metadata,
        array &$existingSuppressedSet
    ): bool {
        $normalized = strtolower(trim($email));
        if ($normalized === '' || isset($existingSuppressedSet[$normalized])) {
            return false;
        }

        $this->suppressionService->suppress(
            email: $email,
            reason: $reason,
            source: 'pabbly_api',
            campaignId: $campaignId,
            messageId: $messageId,
            metadata: $metadata
        );

        $existingSuppressedSet[$normalized] = true;
        return true;
    }

    protected function parseTimestamp(?string $raw): ?Carbon
    {
        if (empty($raw)) {
            return null;
        }

        try {
            return Carbon::parse($raw)->setTimezone('UTC');
        } catch (\Throwable) {
            return null;
        }
    }
}
