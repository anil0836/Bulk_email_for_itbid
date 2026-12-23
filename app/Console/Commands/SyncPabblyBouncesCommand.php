<?php

namespace App\Console\Commands;

use App\Services\PabblyBounceSyncService;
use Illuminate\Console\Command;

class SyncPabblyBouncesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'pabbly:sync-bounces
                            {--campaign= : Restrict sync to a specific local campaign UUID}
                            {--max-pages=50 : Maximum paginated bounced-subscriber pages to fetch (100 per page)}
                            {--check-campaigns=25 : Maximum individual Pabbly campaign IDs to query for exact reasons and soft bounces}
                            {--force-recheck : Ignore per-log 6h check cache during campaign detail inspection}
                            {--dry-run : Report what would be updated without modifying database records}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize hard bounce and soft bounce statuses from Pabbly Email Marketing API v2';

    /**
     * Execute the console command.
     */
    public function handle(PabblyBounceSyncService $syncService): int
    {
        $campaignId = $this->option('campaign') ? trim((string) $this->option('campaign')) : null;
        $maxPages = max(1, (int) $this->option('max-pages'));
        $checkCampaigns = max(0, (int) $this->option('check-campaigns'));
        $forceRecheck = (bool) $this->option('force-recheck');
        $dryRun = (bool) $this->option('dry-run');

        $this->info('Starting Pabbly bounce sync' . ($dryRun ? ' (DRY RUN)' : '') . '...');

        $result = $syncService->sync(
            campaignId: $campaignId,
            maxPages: $maxPages,
            checkCampaigns: $checkCampaigns,
            dryRun: $dryRun,
            forceCampaignRecheck: $forceRecheck
        );

        if (empty($result['success'])) {
            $this->error($result['error'] ?? 'Pabbly bounce sync failed.');
            return Command::FAILURE;
        }

        $this->table(['Metric', 'Value'], [
            ['Pabbly Total Bounced (/subscribers/stats)', $result['pabbly_stats_bounced']],
            ['Pabbly Bounced Fetched', $result['pabbly_fetched_bounced']],
            ['Pabbly Hard Bounce Count', $result['pabbly_hard_bounced']],
            ['Pabbly Soft Bounce Count', $result['pabbly_soft_bounced']],
            ['Pages Fetched', $result['pages_fetched'] . ($result['fetch_complete'] ? ' (complete)' : ' (partial)')],
            ['Matched Local Emails', $result['matched_emails']],
            ['Local Logs Updated', $result['logs_updated']],
            ['  - Hard Bounces Updated', $result['hard_logs_updated']],
            ['  - Soft Bounces Updated', $result['soft_logs_updated']],
            ['Individual Pabbly Campaigns Checked', $result['campaigns_checked']],
            ['Campaign-Level Bounces Found', $result['campaign_bounces_found']],
            ['Global Suppressions Added', $result['suppressions_added']],
        ]);

        return Command::SUCCESS;
    }
}
