<?php

namespace App\Console\Commands;

use App\Services\ReportingResetService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ResetHistoricalEmailDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'email:reset-historical-data
                            {--execute : Execute the transactional cleanup (without this flag, only a safe dry-run report runs)}
                            {--force : Skip interactive confirmation prompt when --execute is specified}
                            {--backup-verified : Confirm a complete database backup exists before deleting historical data}
                            {--reset-at= : Optional Asia/Kolkata reset timestamp (defaults to current time in Asia/Kolkata)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Safely dry-run or execute a one-time transactional reset of historical email campaign reporting data while preserving users, CRM records, templates, settings, and suppression lists.';

    /**
     * Execute the console command.
     */
    public function handle(ReportingResetService $resetService): int
    {
        $summary = $resetService->collectAuditSummary();

        $this->newLine();
        $this->info('=== Historical Email Data Reset Audit Report ===');
        $this->line(sprintf('Environment : %s', $summary['environment']));
        $this->line(sprintf('Connection  : %s (%s / %s)', $summary['driver'], $summary['host'], $summary['database']));
        $this->newLine();

        $this->comment('Current Dashboard Metrics:');
        $metricRows = [];
        foreach ($summary['current_metrics'] as $key => $val) {
            $metricRows[] = [$key, is_float($val) ? number_format($val, 2) . '%' : number_format((int) $val)];
        }
        $this->table(['Metric', 'Current Value'], $metricRows);

        $this->comment('Records Scheduled for Deletion:');
        $delRows = [];
        foreach ($summary['to_delete'] as $table => $count) {
            $delRows[] = [$table, number_format((int) $count)];
        }
        $this->table(['Table / Scope', 'Rows to Remove'], $delRows);

        $this->comment('Essential Business Data Preserved (Untouched):');
        $presRows = [];
        foreach ($summary['preserved'] as $table => $count) {
            $presRows[] = [$table, number_format((int) $count)];
        }
        $this->table(['Table / Scope', 'Rows Preserved'], $presRows);

        $this->line('Pending historical campaigns to cancel/remove : ' . $summary['pending_campaigns_to_cancel']);
        $this->line('Unsubscribed/spam logs missing suppression  : ' . $summary['unsynced_suppression_emails']);
        $this->newLine();

        if (!$this->option('execute')) {
            $this->info('DRY-RUN COMPLETE: No database records were modified.');
            $this->line('To execute permanent transactional cleanup after taking a verified DB backup, run:');
            $this->line('  php artisan email:reset-historical-data --execute --backup-verified');
            return self::SUCCESS;
        }

        if (!app()->environment('testing') && !$this->option('backup-verified')) {
            $this->error('Aborted: Pass --backup-verified only after creating and verifying a complete database backup.');
            return self::FAILURE;
        }

        if (!$this->option('force')) {
            $confirmed = $this->confirm(
                "PERMANENTLY delete historical email reporting rows in [{$summary['database']}] ({$summary['environment']}) while preserving users, CRM data, templates, settings, and global_suppression?"
            );
            if (!$confirmed) {
                $this->warn('Operation cancelled by operator. No records were modified.');
                return self::INVALID;
            }
        }

        $istTime = $this->option('reset-at')
            ? Carbon::parse((string) $this->option('reset-at'), 'Asia/Kolkata')
            : Carbon::now('Asia/Kolkata');

        $result = $resetService->executeReset($istTime);

        $this->newLine();
        $this->info('=== Reset Completed Successfully ===');
        $this->line('Reset Timestamp (Asia/Kolkata) : ' . $result['reset_timestamp']['reset_at_ist']);
        $this->line('Equivalent UTC Timestamp       : ' . $result['reset_timestamp']['reset_at_utc']);

        $deletedRows = [];
        foreach ($result['deleted'] as $item => $cnt) {
            $deletedRows[] = [$item, number_format((int) $cnt)];
        }
        $this->table(['Cleanup Step', 'Rows Affected'], $deletedRows);

        $afterRows = [];
        foreach ($result['after']['current_metrics'] as $key => $val) {
            $afterRows[] = [$key, is_float($val) ? number_format($val, 2) . '%' : number_format((int) $val)];
        }
        $this->table(['Post-Reset Dashboard Metric', 'Verified Value'], $afterRows);

        return self::SUCCESS;
    }
}
