<?php

namespace App\Console\Commands;

use App\Models\Campaign;
use App\Models\RecipientLog;
use App\Services\CampaignProcessingService;
use App\Services\PabblyRateLimiterService;
use App\Services\PabblyService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ProcessSpecificCampaignQueueCommand extends Command
{
    public const DEFAULT_CAMPAIGN_SUBJECT = 'List Your IT Inventory- Connect with Verified IT Buyers';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'email:process-campaign
                            {--campaign= : Specific Campaign UUID to process}
                            {--subject=' . self::DEFAULT_CAMPAIGN_SUBJECT . ' : Exact campaign subject to target when --campaign is not provided}
                            {--limit= : Maximum number of queued emails to dispatch in this run}
                            {--timeout=0 : Maximum execution seconds (0 = run until all queued emails for this campaign finish)}
                            {--clear-cooldown : Clear any active Pabbly rate-limit cooldown before starting}
                            {--force : Forcefully clear active Pabbly cooldown and reset pending retry delays for this campaign before dispatching}
                            {--no-wait-cooldown : Stop immediately if Pabbly enters rate-limit cooldown instead of waiting}
                            {--dry-run : Inspect matching campaign and queued recipients without sending any emails}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process existing queued emails for a single specific campaign on live server with guaranteed unique Pabbly campaign names';

    /**
     * Execute the console command.
     */
    public function handle(
        CampaignProcessingService $processingService,
        PabblyRateLimiterService $rateLimiter,
        PabblyService $pabblyService
    ): int {
        $campaignOption = trim((string) ($this->option('campaign') ?? ''));
        $subjectOption = trim((string) ($this->option('subject') ?? ''));

        $resolution = $this->resolveTargetCampaign($campaignOption, $subjectOption, $processingService);
        if ($resolution['error'] !== null) {
            $this->error($resolution['error']);
            if (!empty($resolution['candidates'])) {
                $this->table(
                    ['Campaign ID', 'Status', 'Created At', 'Remaining Queued'],
                    $resolution['candidates']
                );
                $this->line('Pass --campaign=<UUID> to target one campaign unambiguously.');
            }
            return self::FAILURE;
        }

        /** @var Campaign $campaign */
        $campaign = $resolution['campaign'];

        if (!$campaign->isFullyApproved()) {
            $this->error("Campaign {$campaign->id} ('{$campaign->subject}') is not approved (status: {$campaign->status}). Aborting.");
            return self::FAILURE;
        }

        if ($campaign->status === 'scheduled' && $campaign->scheduled_at && $campaign->scheduled_at->isFuture()) {
            $this->error("Campaign {$campaign->id} is scheduled for future dispatch ({$campaign->scheduled_at->toDateTimeString()}). Aborting.");
            return self::FAILURE;
        }

        $stats = $this->collectCampaignStats($campaign->id, $processingService);

        $this->newLine();
        $this->info('=== Targeted Campaign Queue Runner ===');
        $this->table(
            ['Field', 'Value'],
            [
                ['Campaign ID', $campaign->id],
                ['Subject', $campaign->subject],
                ['Status', $campaign->status],
                ['From Address', $campaign->from_address],
                ['Reply-To', $campaign->reply_to],
                ['Sending Domain', $campaign->sending_domain],
                ['Total Requested', (string) $campaign->total_requested],
                ['Already Sent / Delivered / Opened', (string) $stats['dispatched']],
                ['Blocked', (string) $stats['blocked']],
                ['Failed', (string) $stats['failed']],
                ['Remaining Queued (Eligible)', (string) $stats['queued']],
            ]
        );

        if ($this->option('dry-run')) {
            $includeScheduled = $campaign->status === 'scheduled' && $processingService->isCampaignScheduleDue($campaign);
            $sampleLogs = $processingService->getEligibleQueuedQuery($campaign->id, readyForRetryOnly: false, includeScheduled: $includeScheduled)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->limit(5)
                ->get(['id', 'email', 'delivery_status']);

            if ($sampleLogs->isNotEmpty()) {
                $this->comment('Dry-run preview (first up to 5 queued recipients and unique Pabbly campaign names):');
                $rows = $sampleLogs->map(fn (RecipientLog $log) => [
                    $log->id,
                    $log->email,
                    $log->delivery_status,
                    $pabblyService->buildGuaranteedUniqueCampaignName($campaign->subject, $log->id),
                ])->all();
                $this->table(['Log ID', 'Recipient Email', 'Current Status', 'Generated Unique Pabbly Campaign Name'], $rows);
            }

            $this->info('DRY-RUN COMPLETE: No emails were sent and no database records were modified.');
            return self::SUCCESS;
        }

        if ($stats['queued'] === 0) {
            if (in_array($campaign->status, ['queued', 'sending'], true)) {
                $campaign->update(['status' => 'completed']);
            }
            $this->info('No remaining queued recipients found for this campaign.');
            return self::SUCCESS;
        }

        $pabblyApiKey = (string) config('pabbly.api_key', '');
        if ($this->option('force')) {
            $resetCount = $processingService->forcePrepareCampaignQueue($campaign->id, $pabblyApiKey);
            $this->comment("Force mode active: cleared Pabbly cooldown state and reset retry delay on {$resetCount} queued recipient(s).");
        } elseif ($this->option('clear-cooldown')) {
            $rateLimiter->clearState($pabblyApiKey);
            $this->comment('Cleared existing Pabbly rate-limit cooldown state.');
        }

        $limit = $this->option('limit') !== null && $this->option('limit') !== ''
            ? max(1, (int) $this->option('limit'))
            : null;
        $timeout = $this->option('timeout') !== null && $this->option('timeout') !== ''
            ? max(0, (int) $this->option('timeout'))
            : 0;
        $waitOnCooldown = !$this->option('no-wait-cooldown');

        $startTime = microtime(true);
        $totalDispatched = 0;
        $runningSentCount = 0;
        $totalBlocked = 0;
        $totalFailed = 0;
        $initialQueued = $stats['queued'];

        $this->info(sprintf(
            'Starting targeted dispatch for %d queued email(s) (limit: %s, timeout: %s)...',
            $initialQueued,
            $limit !== null ? (string) $limit : 'unlimited',
            $timeout > 0 ? "{$timeout}s" : 'unlimited'
        ));

        while (true) {
            $remainingLimit = $limit !== null ? max(0, $limit - $totalDispatched) : null;
            if ($remainingLimit === 0) {
                $this->comment("Reached configured --limit ({$limit}). Stopping.");
                break;
            }

            $remainingTimeout = null;
            if ($timeout > 0) {
                $elapsed = (int) floor(microtime(true) - $startTime);
                $remainingTimeout = $timeout - $elapsed;
                if ($remainingTimeout <= 0) {
                    $this->comment("Reached configured --timeout ({$timeout}s). Stopping cleanly.");
                    break;
                }
            }

            $passEvents = 0;
            $passDispatched = $processingService->processQueuedEmails(
                maxEmails: $remainingLimit,
                maxExecutionSeconds: $remainingTimeout,
                campaignId: $campaign->id,
                useUniqueCampaignName: true,
                onRecipientProcessed: function (array $event) use (
                    &$passEvents,
                    &$totalBlocked,
                    &$totalFailed,
                    &$runningSentCount,
                    $initialQueued
                ): void {
                    $passEvents++;
                    $status = strtoupper((string) ($event['status'] ?? 'UNKNOWN'));
                    $email = (string) ($event['email'] ?? '');

                    if ($status === 'SENT') {
                        $runningSentCount++;
                        $msgId = $event['pabbly_campaign_id'] ?? 'N/A';
                        $pName = $event['pabbly_campaign_name'] ?? '';
                        $this->line("[{$runningSentCount}/{$initialQueued}] SENT -> {$email} | Pabbly ID: {$msgId} | Name: {$pName}");
                    } elseif ($status === 'BLOCKED') {
                        $totalBlocked++;
                        $reason = $event['reason'] ?? 'BLOCKED';
                        $this->warn("BLOCKED -> {$email} ({$reason})");
                    } elseif ($status === 'RETRYING') {
                        $err = $event['error'] ?? 'Rate limit / temporary error';
                        $this->warn("RETRYING -> {$email} ({$err})");
                    } elseif ($status === 'FAILED') {
                        $totalFailed++;
                        $err = $event['error'] ?? 'Unknown failure';
                        $this->error("FAILED -> {$email} ({$err})");
                    }
                }
            );

            $totalDispatched += $passDispatched;
            $remainingQueued = $processingService->countRemainingQueued($campaign->id);

            if ($remainingQueued === 0) {
                break;
            }

            if ($limit !== null && $totalDispatched >= $limit) {
                break;
            }

            $waitSeconds = 0;
            if ($rateLimiter->isInCooldown($pabblyApiKey)) {
                $waitSeconds = max(1, $rateLimiter->getCooldownRemainingSeconds($pabblyApiKey));
            } else {
                $earliestRetry = $processingService->getEarliestRetryTimestamp($campaign->id);
                if ($earliestRetry && $earliestRetry->isFuture()) {
                    $waitSeconds = max(1, (int) Carbon::now()->diffInSeconds($earliestRetry, false));
                }
            }

            if ($waitSeconds > 0) {
                if (!$waitOnCooldown) {
                    $this->warn("Pabbly cooldown/retry wait active ({$waitSeconds}s). Exiting due to --no-wait-cooldown.");
                    break;
                }

                if ($timeout > 0) {
                    $elapsed = (int) floor(microtime(true) - $startTime);
                    $remainingTimeout = $timeout - $elapsed;
                    if ($remainingTimeout <= $waitSeconds) {
                        $this->warn("Cooldown ({$waitSeconds}s) exceeds remaining timeout ({$remainingTimeout}s). Stopping cleanly.");
                        break;
                    }
                }

                $this->warn("Waiting {$waitSeconds}s for Pabbly cooldown/retry window before resuming ({$remainingQueued} queued remaining)...");
                sleep($waitSeconds + 1);
                continue;
            }

            // Guard against zero-progress loop (e.g., if all remaining recipients are locked elsewhere)
            if ($passDispatched === 0 && $passEvents === 0) {
                $this->warn("No progress made in current pass ({$remainingQueued} queued remaining, possibly locked by another worker). Stopping.");
                break;
            }
        }

        $campaign->refresh();
        $finalRemaining = $processingService->countRemainingQueued($campaign->id);

        $this->newLine();
        $this->info('=== Targeted Campaign Run Summary ===');
        $this->table(
            ['Metric', 'Count'],
            [
                ['Dispatched in This Run', (string) $totalDispatched],
                ['Blocked at Send-Time', (string) $totalBlocked],
                ['Failed Permanently', (string) $totalFailed],
                ['Remaining Queued', (string) $finalRemaining],
                ['Campaign Status', $campaign->status],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * Resolve exactly one target campaign by --campaign UUID or exact --subject.
     *
     * @return array{campaign: ?Campaign, error: ?string, candidates: array<int, array<int, string>>}
     */
    protected function resolveTargetCampaign(
        string $campaignId,
        string $subject,
        CampaignProcessingService $processingService
    ): array {
        if ($campaignId !== '') {
            $campaign = Campaign::find($campaignId);
            if (!$campaign) {
                return [
                    'campaign' => null,
                    'error' => "Campaign not found with ID: {$campaignId}",
                    'candidates' => [],
                ];
            }

            return ['campaign' => $campaign, 'error' => null, 'candidates' => []];
        }

        if ($subject === '') {
            return [
                'campaign' => null,
                'error' => 'Please provide --campaign=<UUID> or --subject="<exact subject>".',
                'candidates' => [],
            ];
        }

        $matches = Campaign::where('subject', $subject)
            ->orderByDesc('created_at')
            ->get();

        if ($matches->isEmpty()) {
            return [
                'campaign' => null,
                'error' => "No campaign found with exact subject: '{$subject}'",
                'candidates' => [],
            ];
        }

        if ($matches->count() === 1) {
            return ['campaign' => $matches->first(), 'error' => null, 'candidates' => []];
        }

        $withQueued = $matches->filter(
            fn (Campaign $c) => $processingService->countRemainingQueued($c->id) > 0
        )->values();

        if ($withQueued->count() === 1) {
            return ['campaign' => $withQueued->first(), 'error' => null, 'candidates' => []];
        }

        if ($withQueued->isEmpty()) {
            return ['campaign' => $matches->first(), 'error' => null, 'candidates' => []];
        }

        $candidates = $withQueued->map(fn (Campaign $c) => [
            $c->id,
            $c->status,
            $c->created_at ? $c->created_at->toDateTimeString() : 'N/A',
            (string) $processingService->countRemainingQueued($c->id),
        ])->all();

        return [
            'campaign' => null,
            'error' => "Multiple campaigns with queued emails matched subject '{$subject}'.",
            'candidates' => $candidates,
        ];
    }

    /**
     * Collect delivery summary counts for a campaign.
     *
     * @return array{dispatched: int, blocked: int, failed: int, queued: int}
     */
    protected function collectCampaignStats(string $campaignId, CampaignProcessingService $processingService): array
    {
        return [
            'dispatched' => RecipientLog::where('campaign_id', $campaignId)
                ->whereIn('delivery_status', ['sent', 'delivered', 'opened', 'unsubscribed'])
                ->count(),
            'blocked' => RecipientLog::where('campaign_id', $campaignId)
                ->where('decision', 'blocked')
                ->count(),
            'failed' => RecipientLog::where('campaign_id', $campaignId)
                ->where('delivery_status', 'failed')
                ->count(),
            'queued' => $processingService->countRemainingQueued($campaignId),
        ];
    }
}
