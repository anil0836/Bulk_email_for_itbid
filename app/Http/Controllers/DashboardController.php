<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\RecipientClick;
use App\Models\RecipientLog;
use App\Models\RecipientOpen;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    /**
     * Per-request cache of Schema::hasTable() checks.
     *
     * @var array<string, bool>
     */
    protected array $tableExistsCache = [];
    protected array $columnExistsCache = [];

    /**
     * Check whether a table exists, memoized on this controller instance.
     */
    protected function hasTable(string $table): bool
    {
        if (!array_key_exists($table, $this->tableExistsCache)) {
            $this->tableExistsCache[$table] = Schema::hasTable($table);
        }

        return $this->tableExistsCache[$table];
    }

    /**
     * Check whether a column exists on a table, memoized on this controller instance.
     */
    protected function hasColumn(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";
        if (!array_key_exists($key, $this->columnExistsCache)) {
            $this->columnExistsCache[$key] = $this->hasTable($table) && Schema::hasColumn($table, $column);
        }

        return $this->columnExistsCache[$key];
    }

    /**
     * Precompute subordinate user IDs once per request for manager/line-manager filters.
     *
     * @return array<int>
     */
    protected function resolveSubordinateIds(int $userId, string $role): array
    {
        $subordinateIds = User::where('manager_id', $userId)->pluck('id')->toArray();
        if ($role === 'manager' && !empty($subordinateIds)) {
            $subLineManagerIds = User::whereIn('id', $subordinateIds)
                ->where('role', 'line_manager')
                ->pluck('id')
                ->toArray();
            if (!empty($subLineManagerIds)) {
                $subUserIds = User::whereIn('manager_id', $subLineManagerIds)->pluck('id')->toArray();
                $subordinateIds = array_unique(array_merge($subordinateIds, $subUserIds));
            }
        }
        $subordinateIds[] = $userId;

        return array_values(array_unique($subordinateIds));
    }

    /**
     * Show dashboard view.
     */
    public function index()
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return redirect()->route('login');
        }
        if (!$user->can('dashboard.view')) {
            abort(403, 'Unauthorized. View Dashboard permission required.');
        }

        return view('dashboard');
    }

    /**
     * Aggregated Dashboard Statistics API.
     */
    public function apiStats(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!$user->can('dashboard.view')) {
            return response()->json(['error' => 'Unauthorized. View Dashboard permission required.'], 403);
        }

        app(\App\Services\CampaignProcessingService::class)->promoteDueScheduledCampaigns();

        $userId = $user->id;
        $role = $user->isAdminRole() ? 'admin' : $user->effectiveRoleSlug();

        $teamService = app(\App\Services\TeamService::class);
        $managedTeams = $teamService->getManagedTeamsForUser($user);
        $isMgr = in_array($role, ['admin', 'manager', 'line_manager']) || count($managedTeams) > 0;

        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $campaignId = $request->input('campaign_id');
        $teamMemberId = $request->input('team_member_id') ?: $request->input('user_id');
        $includeCharts = $request->boolean('include_charts', true);

        $resetUtc = app(\App\Services\ReportingResetService::class)->getResetTimestampUtc();
        $subordinateIds = ($role !== 'admin' && $isMgr && !$teamMemberId)
            ? $this->resolveSubordinateIds($userId, $role)
            : [];

        // Apply filters helper
        $applyFilters = function ($query) use ($role, $userId, $startDate, $endDate, $campaignId, $teamMemberId, $managedTeams, $isMgr, $resetUtc, $subordinateIds) {
            if ($resetUtc) {
                $query->where('campaigns.created_at', '>=', $resetUtc->format('Y-m-d H:i:s'));
            }
            $this->applyDateRangeFilter($query, $startDate, $endDate);
            if ($campaignId) {
                $query->where('campaigns.id', $campaignId);
            }

            if ($role === 'admin') {
                if ($teamMemberId) {
                    $query->where('campaigns.user_id', (int) $teamMemberId);
                }
            } elseif ($isMgr) {
                if ($teamMemberId) {
                    $query->where('campaigns.user_id', (int) $teamMemberId);
                } else {
                    $query->where(function ($q) use ($userId, $subordinateIds, $managedTeams) {
                        $q->where('campaigns.user_id', $userId)
                          ->orWhere('campaigns.manager_user_id', $userId);

                        if (count($managedTeams) > 0) {
                            $q->orWhereIn('campaigns.team', $managedTeams);
                        }
                        if (count($subordinateIds) > 0) {
                            $q->orWhereIn('campaigns.user_id', $subordinateIds);
                        }
                    });
                }
            } else {
                $query->where('campaigns.user_id', $userId);
            }
        };

        // Team members lookup
        $teamMembers = [];
        if ($role === 'admin') {
            $teamMembers = User::select('id', 'username', 'email', 'role')->orderBy('username')->get()->toArray();
        } elseif ($isMgr) {
            $membersColl = $teamService->getTeamMembersForManager($user, $managedTeams);
            $teamMembers = $membersColl->toArray();
            $hasSelf = false;
            foreach ($teamMembers as $tm) {
                if ($tm['id'] == $userId) {
                    $hasSelf = true;
                    break;
                }
            }
            if (!$hasSelf) {
                array_unshift($teamMembers, [
                    'id' => $user->id,
                    'username' => $user->username,
                    'email' => $user->email,
                    'role' => $user->role,
                ]);
            }
        }

        $sentStatuses = ['sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint'];
        $hasOpensTable = $this->hasTable('recipient_opens');
        $hasClicksTable = $this->hasTable('recipient_clicks');
        $hasBounceTypeCol = $this->hasColumn('recipient_logs', 'bounce_type');

        // 1. Core counters (including unique opens and hard/soft bounces in a single pass)
        $baseLogQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
        $applyFilters($baseLogQuery);

        $uniqueOpensExpr = $hasOpensTable
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' OR EXISTS (SELECT 1 FROM recipient_opens WHERE recipient_opens.recipient_log_id = recipient_logs.id) THEN 1 END)"
            : "COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' THEN 1 END)";
        $hardBouncedExpr = $hasBounceTypeCol
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' AND recipient_logs.bounce_type = 'hard_bounce' THEN 1 END)"
            : '0';
        $softBouncedExpr = $hasBounceTypeCol
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' AND recipient_logs.bounce_type = 'soft_bounce' THEN 1 END)"
            : '0';

        $countsRow = (clone $baseLogQuery)->selectRaw("
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint', 'failed') THEN 1 END) as total_triggered,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager') THEN 1 END) as queued,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('" . implode("','", $sentStatuses) . "') THEN 1 END) as total_sent,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('sent', 'delivered', 'opened', 'unsubscribed') THEN 1 END) as delivered,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'spam_complaint' THEN 1 END) as spam_marked,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' THEN 1 END) as bounced,
            {$hardBouncedExpr} as hard_bounced,
            {$softBouncedExpr} as soft_bounced,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'failed' THEN 1 END) as undelivered,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' THEN 1 END) as opened,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'unsubscribed' THEN 1 END) as unsubscribed,
            {$uniqueOpensExpr} as unique_opens
        ")->first();

        $totalTriggered = (int) ($countsRow->total_triggered ?? 0);
        $queued = (int) ($countsRow->queued ?? 0);
        $totalSent = (int) ($countsRow->total_sent ?? 0);
        $spamMarked = (int) ($countsRow->spam_marked ?? 0);
        $bounced = (int) ($countsRow->bounced ?? 0);
        $hardBounced = (int) ($countsRow->hard_bounced ?? 0);
        $softBounced = (int) ($countsRow->soft_bounced ?? 0);
        $undelivered = (int) ($countsRow->undelivered ?? 0);
        $unsubscribed = (int) ($countsRow->unsubscribed ?? 0);
        $uniqueOpens = (int) ($countsRow->unique_opens ?? 0);

        // Delivered must be total sent - undelivered (and minus bounced)
        $delivered = max(0, $totalSent - $undelivered - $bounced);

        // Unique Clicks
        $uniqueClicks = 0;
        if ($hasClicksTable) {
            $clicksQuery = DB::table('recipient_logs')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
                ->join('recipient_clicks', 'recipient_clicks.recipient_log_id', '=', 'recipient_logs.id');
            $applyFilters($clicksQuery);
            $uniqueClicks = $clicksQuery->distinct()->count('recipient_logs.id');
        }

        $openRate = $delivered > 0 ? round(($uniqueOpens / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueOpens / $totalSent) * 100, 2) : 0.0);
        $clickRate = $delivered > 0 ? round(($uniqueClicks / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueClicks / $totalSent) * 100, 2) : 0.0);
        $unsubRate = $totalSent > 0 ? round(($unsubscribed / $totalSent) * 100, 2) : 0.0;
        $bounceRate = $totalSent > 0 ? round(($bounced / $totalSent) * 100, 2) : 0.0;

        $counters = [
            'total_triggered' => $totalTriggered,
            'queued' => $queued,
            'total_sent' => $totalSent,
            'delivered' => $delivered,
            'spam_marked' => $spamMarked,
            'bounced' => $bounced,
            'hard_bounced' => $hardBounced,
            'soft_bounced' => $softBounced,
            'bounce_rate' => $bounceRate,
            'undelivered' => $undelivered,
            'opened' => $uniqueOpens,
            'unsubscribed' => $unsubscribed,
            'unique_opens' => $uniqueOpens,
            'unique_clicks' => $uniqueClicks,
            'open_rate' => $openRate,
            'click_rate' => $clickRate,
            'unsubscribe_rate' => $unsubRate,
        ];

        // 2. Geolocation Delivery & Engagement Metrics (across all active sending lifecycle statuses + CRM/open fallbacks)
        $geoDataResult = $this->buildGeoAndStatusSummary($applyFilters);
        $geoData = $geoDataResult['geo_data'];
        $unlocatedSummary = $geoDataResult['unlocated_summary'];

        // 3. Volumetric Trend Chart & 4. Open Timeline Chart (skip when dashboard disables unused charts)
        $chartData = [];
        $timelineData = [];
        if ($includeCharts) {
            $chartQuery = DB::table('recipient_logs')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
                ->whereIn('recipient_logs.delivery_status', $sentStatuses)
                ->whereNotNull('recipient_logs.sent_at');
            $applyFilters($chartQuery);

            $chartData = $chartQuery
                ->selectRaw("substr(recipient_logs.sent_at, 1, 10) as send_date, COUNT(*) as count")
                ->groupBy('send_date')
                ->orderBy('send_date', 'asc')
                ->get()
                ->toArray();

            if ($hasOpensTable) {
                $timelineQuery = DB::table('recipient_opens')
                    ->join('recipient_logs', 'recipient_opens.recipient_log_id', '=', 'recipient_logs.id')
                    ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
                $applyFilters($timelineQuery);

                $isSqlite = DB::connection()->getDriverName() === 'sqlite';
                $openTimeExpr = $isSqlite
                    ? "substr(recipient_opens.opened_at, 1, 13) || ':00'"
                    : "CONCAT(SUBSTR(recipient_opens.opened_at, 1, 13), ':00')";

                $timelineData = $timelineQuery
                    ->selectRaw("{$openTimeExpr} as open_time, COUNT(*) as count")
                    ->groupBy('open_time')
                    ->orderBy('open_time', 'asc')
                    ->get()
                    ->toArray();
            }
        }

        // 5. Recent Campaigns (exclude heavy LONGTEXT columns such as body/signature_snapshot/attachments)
        $recentCampQuery = DB::table('campaigns')
            ->join('users', 'campaigns.user_id', '=', 'users.id');
        $applyFilters($recentCampQuery);

        $recentCampaigns = $recentCampQuery
            ->select(
                'campaigns.id',
                'campaigns.subject',
                'campaigns.sending_domain',
                'campaigns.status',
                'campaigns.user_id',
                'campaigns.team',
                'campaigns.total_requested',
                'campaigns.total_approved',
                'campaigns.total_blocked',
                'campaigns.created_at',
                'campaigns.scheduled_at',
                'users.username'
            )
            ->orderBy('campaigns.created_at', 'desc')
            ->limit(10)
            ->get()
            ->toArray();

        // 6. Link Clicks Breakdown
        $linkClicks = [];
        if ($hasClicksTable) {
            $linksQuery = DB::table('recipient_clicks')
                ->join('recipient_logs', 'recipient_clicks.recipient_log_id', '=', 'recipient_logs.id')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
            $applyFilters($linksQuery);

            $linkClicks = $linksQuery
                ->select('recipient_clicks.url', DB::raw('COUNT(*) as click_count'), DB::raw('COUNT(DISTINCT recipient_clicks.recipient_log_id) as unique_clicks'))
                ->groupBy('recipient_clicks.url')
                ->orderByDesc('click_count')
                ->limit(10)
                ->get()
                ->toArray();
        }

        // 7. Device Type Breakdown
        $deviceBreakdown = [];
        if ($hasOpensTable) {
            $deviceQuery = DB::table('recipient_opens')
                ->join('recipient_logs', 'recipient_opens.recipient_log_id', '=', 'recipient_logs.id')
                ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
            $applyFilters($deviceQuery);

            $deviceBreakdown = $deviceQuery
                ->selectRaw("
                    CASE 
                        WHEN recipient_opens.user_agent LIKE '%Mobi%' OR recipient_opens.user_agent LIKE '%Android%' OR recipient_opens.user_agent LIKE '%iPhone%' THEN 'Mobile'
                        WHEN recipient_opens.user_agent LIKE '%Tablet%' OR recipient_opens.user_agent LIKE '%iPad%' THEN 'Tablet'
                        ELSE 'Desktop'
                    END as device_type,
                    COUNT(*) as count
                ")
                ->groupBy('device_type')
                ->get()
                ->toArray();
        }

        return response()->json([
            'counters' => $counters,
            'geo_data' => $geoData,
            'unlocated_summary' => $unlocatedSummary,
            'default_dispatch_country' => app(\App\Services\SalesforceService::class)->resolveDefaultDispatchCountry(),
            'chart_data' => $chartData,
            'timeline_data' => $timelineData,
            'recent_campaigns' => $recentCampaigns,
            'link_clicks' => $linkClicks,
            'device_breakdown' => $deviceBreakdown,
            'team_members' => $teamMembers,
            'user_role' => $role,
            'pabbly_bounce_sync' => app(\App\Services\PabblyBounceSyncService::class)->getLastSyncSummary(),
        ]);
    }

    /**
     * Dashboard Recipient List drilldown modal API.
     */
    public function apiRecipientList(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $userId = $user->id;
        if (!$user->can('dashboard.view')) {
            return response()->json(['error' => 'Unauthorized. View Dashboard permission required.'], 403);
        }
        $role = $user->isAdminRole() ? 'admin' : $user->effectiveRoleSlug();

        $statusType = $request->input('status', 'total');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $campaignId = $request->input('campaign_id');
        $teamMemberId = $request->input('team_member_id') ?: $request->input('user_id');

        $query = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');

        $resetUtc = app(\App\Services\ReportingResetService::class)->getResetTimestampUtc();
        if ($resetUtc) {
            $query->where('campaigns.created_at', '>=', $resetUtc->format('Y-m-d H:i:s'));
        }

        $hasBounceTypeCol = $this->hasColumn('recipient_logs', 'bounce_type');
        $hasBouncedAtCol = $this->hasColumn('recipient_logs', 'bounced_at');

        // Status condition
        if ($statusType === 'triggered') {
            $query->whereIn('recipient_logs.delivery_status', ['sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint', 'failed']);
        } elseif ($statusType === 'queued') {
            $query->whereIn('recipient_logs.delivery_status', ['queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager']);
        } elseif ($statusType === 'total') {
            $query->whereIn('recipient_logs.delivery_status', ['sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint']);
        } elseif ($statusType === 'delivered') {
            $query->whereIn('recipient_logs.delivery_status', ['sent', 'delivered', 'opened', 'unsubscribed']);
        } elseif ($statusType === 'bounce') {
            $query->where('recipient_logs.delivery_status', 'bounce');
        } elseif ($statusType === 'hard_bounce') {
            $query->where('recipient_logs.delivery_status', 'bounce');
            if ($hasBounceTypeCol) {
                $query->where('recipient_logs.bounce_type', 'hard_bounce');
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($statusType === 'soft_bounce') {
            $query->where('recipient_logs.delivery_status', 'bounce');
            if ($hasBounceTypeCol) {
                $query->where('recipient_logs.bounce_type', 'soft_bounce');
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($statusType === 'failed') {
            $query->where('recipient_logs.delivery_status', 'failed');
        } elseif ($statusType === 'spam') {
            $query->where('recipient_logs.delivery_status', 'spam_complaint');
        } elseif ($statusType === 'unsubscribed') {
            $query->where('recipient_logs.delivery_status', 'unsubscribed');
        } elseif ($statusType === 'opened') {
            $query->where(function ($q) {
                $q->where('recipient_logs.delivery_status', 'opened')
                  ->orWhereExists(function ($sub) {
                      $sub->select(DB::raw(1))
                          ->from('recipient_opens')
                          ->whereColumn('recipient_opens.recipient_log_id', 'recipient_logs.id');
                  });
            });
        }

        // Date and campaign filters
        $this->applyDateRangeFilter($query, $startDate, $endDate);
        if ($campaignId) {
            $query->where('campaigns.id', $campaignId);
        }

        // Role filter
        $teamService = app(\App\Services\TeamService::class);
        $managedTeams = $teamService->getManagedTeamsForUser($user);
        $isMgr = in_array($role, ['admin', 'manager', 'line_manager']) || count($managedTeams) > 0;

        if ($role === 'admin') {
            if ($teamMemberId) {
                $query->where('campaigns.user_id', (int) $teamMemberId);
            }
        } elseif ($isMgr) {
            if ($teamMemberId) {
                $query->where('campaigns.user_id', (int) $teamMemberId);
            } else {
                $subordinateIds = $this->resolveSubordinateIds($userId, $role);
                $query->where(function ($q) use ($userId, $subordinateIds, $managedTeams) {
                    $q->where('campaigns.user_id', $userId)
                      ->orWhere('campaigns.manager_user_id', $userId);

                    if (count($managedTeams) > 0) {
                        $q->orWhereIn('campaigns.team', $managedTeams);
                    }
                    if (count($subordinateIds) > 0) {
                        $q->orWhereIn('campaigns.user_id', $subordinateIds);
                    }
                });
            }
        } else {
            $query->where('campaigns.user_id', $userId);
        }

        $selectCols = [
            'recipient_logs.email',
            'recipient_logs.salesforce_record_id',
            'recipient_logs.delivery_status',
            $hasBounceTypeCol ? 'recipient_logs.bounce_type' : DB::raw('NULL as bounce_type'),
            $hasBouncedAtCol ? 'recipient_logs.bounced_at' : DB::raw('NULL as bounced_at'),
            'recipient_logs.error_message',
            'recipient_logs.sent_at',
            'recipient_logs.created_at',
            'campaigns.subject as campaign_subject',
        ];

        $recipients = $query
            ->select($selectCols)
            ->orderByRaw('COALESCE(recipient_logs.sent_at, recipient_logs.created_at) desc')
            ->get();

        return response()->json($recipients);
    }

    /**
     * Trigger an on-demand Pabbly API v2 hard/soft bounce synchronization from the dashboard.
     */
    public function apiSyncPabblyBounces(Request $request)
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!$user->can('dashboard.view')) {
            return response()->json(['error' => 'Unauthorized. View Dashboard permission required.'], 403);
        }

        $campaignId = $request->input('campaign_id');
        if (!empty($campaignId)) {
            $campaignId = trim((string) $campaignId);
            if (!Campaign::accessibleBy($user)->where('id', $campaignId)->exists()) {
                return response()->json(['error' => 'Campaign not found or unauthorized.'], 403);
            }
        } else {
            $campaignId = null;
        }

        $checkCampaigns = $campaignId ? 50 : 25;
        $result = app(\App\Services\PabblyBounceSyncService::class)->sync(
            campaignId: $campaignId,
            maxPages: 50,
            checkCampaigns: $checkCampaigns,
            dryRun: false
        );

        $status = !empty($result['success']) ? 200 : (!empty($result['locked']) ? 409 : 422);

        return response()->json($result, $status);
    }

    /**
     * Apply display-timezone (Asia/Kolkata) YYYY-MM-DD date filters converted to UTC database boundaries.
     */
    protected function applyDateRangeFilter($query, ?string $startDate, ?string $endDate): void
    {
        $displayTz = (string) config('reporting.display_timezone', 'Asia/Kolkata');
        $dbTz = (string) config('app.timezone', 'UTC');

        if (!empty($startDate)) {
            try {
                $start = \Carbon\Carbon::createFromFormat('Y-m-d', trim($startDate), $displayTz)
                    ->startOfDay()
                    ->setTimezone($dbTz);
                $query->where('campaigns.created_at', '>=', $start->format('Y-m-d H:i:s'));
            } catch (\Throwable) {
            }
        }

        if (!empty($endDate)) {
            try {
                $end = \Carbon\Carbon::createFromFormat('Y-m-d', trim($endDate), $displayTz)
                    ->endOfDay()
                    ->setTimezone($dbTz);
                $query->where('campaigns.created_at', '<=', $end->format('Y-m-d H:i:s'));
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Build geolocation delivery & engagement hubs plus unresolved dispatch status summary.
     */
    protected function buildGeoAndStatusSummary(callable $applyFilters): array
    {
        $activeStatuses = [
            'queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager',
            'sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint', 'failed',
        ];

        $hasOpensTable = $this->hasTable('recipient_opens');
        $grouped = [];
        $unlocatedSummary = $this->emptyGeoBucket('', '', '', true);

        // 1. Aggregate already-located recipient logs directly in SQL (avoids loading all rows into PHP)
        $locatedQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->whereIn('recipient_logs.delivery_status', $activeStatuses)
            ->whereNotNull('recipient_logs.country')
            ->where('recipient_logs.country', '!=', '');
        $applyFilters($locatedQuery);

        $openedCountExpr = $hasOpensTable
            ? "COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' OR EXISTS (SELECT 1 FROM recipient_opens WHERE recipient_opens.recipient_log_id = recipient_logs.id) THEN 1 END)"
            : "COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' THEN 1 END)";

        $locatedRows = $locatedQuery
            ->selectRaw("
                recipient_logs.country,
                recipient_logs.region,
                recipient_logs.city,
                recipient_logs.delivery_status,
                COUNT(*) as total_count,
                {$openedCountExpr} as open_count
            ")
            ->groupBy(
                'recipient_logs.country',
                'recipient_logs.region',
                'recipient_logs.city',
                'recipient_logs.delivery_status'
            )
            ->get();

        foreach ($locatedRows as $row) {
            $country = trim((string) ($row->country ?? ''));
            $region = trim((string) ($row->region ?? ''));
            $city = trim((string) ($row->city ?? ''));
            $totalCount = (int) ($row->total_count ?? 0);
            $openCount = (int) ($row->open_count ?? 0);

            if ($country === '') {
                $this->accumulateGeoStatusCounts($unlocatedSummary, (string) $row->delivery_status, false, $totalCount, $openCount);
                continue;
            }

            $groupKey = strtolower($country) . '|' . strtolower($region) . '|' . strtolower($city);
            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = $this->emptyGeoBucket($country, $region, $city, false);
            }
            $this->accumulateGeoStatusCounts($grouped[$groupKey], (string) $row->delivery_status, false, $totalCount, $openCount);
        }

        // 2. Fetch ONLY recipient logs that still lack a stored country for fallback resolution & batch backfill
        $unresolvedQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->whereIn('recipient_logs.delivery_status', $activeStatuses)
            ->where(function ($q) {
                $q->whereNull('recipient_logs.country')
                  ->orWhere('recipient_logs.country', '');
            });
        $applyFilters($unresolvedQuery);

        $unresolvedLogs = $unresolvedQuery
            ->select(
                'recipient_logs.id',
                'recipient_logs.email',
                'recipient_logs.salesforce_record_id',
                'recipient_logs.salesforce_object',
                'recipient_logs.delivery_status',
                'recipient_logs.country',
                'recipient_logs.region',
                'recipient_logs.city'
            )
            ->get();

        if ($unresolvedLogs->isNotEmpty()) {
            $unresolvedIds = $unresolvedLogs->pluck('id')->all();
            $openLogsMap = [];
            $openGeoMap = [];

            if ($hasOpensTable) {
                foreach (array_chunk($unresolvedIds, 500) as $idChunk) {
                    $opens = DB::table('recipient_opens')
                        ->whereIn('recipient_log_id', $idChunk)
                        ->orderByDesc('id')
                        ->get(['recipient_log_id', 'country', 'region', 'city']);

                    foreach ($opens as $openRow) {
                        $openLogsMap[$openRow->recipient_log_id] = true;
                        if (!isset($openGeoMap[$openRow->recipient_log_id]) && !empty(trim((string) $openRow->country))) {
                            $openGeoMap[$openRow->recipient_log_id] = [
                                'country' => trim((string) $openRow->country),
                                'region' => trim((string) ($openRow->region ?? '')),
                                'city' => trim((string) ($openRow->city ?? '')),
                            ];
                        }
                    }
                }
            }

            // Only query CRM tables for logs not already resolved via recipient_opens
            $logsNeedingCrm = $unresolvedLogs->filter(fn ($log) => !isset($openGeoMap[$log->id]))->values();
            $sfService = app(\App\Services\SalesforceService::class);
            [$byRecordId, $byEmail, $byDomain] = $logsNeedingCrm->isNotEmpty()
                ? $this->resolveCrmLocationLookups($logsNeedingCrm, $sfService)
                : [[], [], []];

            // Memoize non-network email-domain inference (ccTLD + cached MX GeoIP) per domain in one batch
            $domainFallbackCache = [];
            $domainsToCheck = [];
            foreach ($logsNeedingCrm as $log) {
                $recId = (string) ($log->salesforce_record_id ?? '');
                $emailKey = strtolower(trim((string) ($log->email ?? '')));
                $domain = $sfService->extractEmailDomain($log->email);
                if (
                    ($recId !== '' && isset($byRecordId[$recId]))
                    || ($emailKey !== '' && isset($byEmail[$emailKey]))
                    || ($domain && $sfService->isCorporateEmailDomain($domain) && isset($byDomain[$domain]))
                ) {
                    continue;
                }
                if ($domain && $sfService->isCorporateEmailDomain($domain)) {
                    $domainsToCheck[$domain] = 'geo_domain_mx_v1:' . strtolower($domain);
                }
            }

            $cachedMxByKey = [];
            if (!empty($domainsToCheck)) {
                $cachedMxByKey = \Illuminate\Support\Facades\Cache::many(array_values($domainsToCheck));
            }

            $backfillBuckets = [];
            foreach ($unresolvedLogs as $log) {
                $country = '';
                $region = trim((string) ($log->region ?? ''));
                $city = trim((string) ($log->city ?? ''));

                if (isset($openGeoMap[$log->id])) {
                    $country = $openGeoMap[$log->id]['country'];
                    $region = $openGeoMap[$log->id]['region'];
                    $city = $openGeoMap[$log->id]['city'];
                } else {
                    $recId = (string) ($log->salesforce_record_id ?? '');
                    $emailKey = strtolower(trim((string) ($log->email ?? '')));
                    $domain = $sfService->extractEmailDomain($log->email);

                    $fallback = null;
                    if ($recId !== '' && isset($byRecordId[$recId])) {
                        $fallback = $byRecordId[$recId];
                    } elseif ($emailKey !== '' && isset($byEmail[$emailKey])) {
                        $fallback = $byEmail[$emailKey];
                    } elseif ($domain && $sfService->isCorporateEmailDomain($domain) && isset($byDomain[$domain])) {
                        $fallback = $byDomain[$domain];
                    } elseif ($emailKey !== '' && $domain) {
                        if (!array_key_exists($domain, $domainFallbackCache)) {
                            $mxKey = 'geo_domain_mx_v1:' . strtolower($domain);
                            if (array_key_exists($mxKey, $cachedMxByKey) && $cachedMxByKey[$mxKey] !== null) {
                                $domainFallbackCache[$domain] = is_array($cachedMxByKey[$mxKey]) ? $cachedMxByKey[$mxKey] : null;
                            } else {
                                // Never run blocking DNS/HTTP GeoIP calls during dashboard reads
                                $domainFallbackCache[$domain] = $sfService->inferLocationFromEmailDomain($log->email, false, false);
                            }
                        }
                        $fallback = $domainFallbackCache[$domain];
                    }

                    if ($fallback) {
                        $country = $fallback['country'];
                        $region = $region !== '' ? $region : $fallback['region'];
                        $city = $city !== '' ? $city : $fallback['city'];
                    }
                }

                if ($country !== '') {
                    $backfillKey = $country . '|' . $region . '|' . $city;
                    if (!isset($backfillBuckets[$backfillKey])) {
                        $backfillBuckets[$backfillKey] = [
                            'country' => $country,
                            'region' => $region !== '' ? $region : null,
                            'city' => $city !== '' ? $city : null,
                            'ids' => [],
                        ];
                    }
                    $backfillBuckets[$backfillKey]['ids'][] = $log->id;
                }

                $isOpened = $log->delivery_status === 'opened' || !empty($openLogsMap[$log->id]);

                if ($country === '') {
                    $this->accumulateGeoStatusCounts($unlocatedSummary, (string) $log->delivery_status, $isOpened);
                    continue;
                }

                $groupKey = strtolower($country) . '|' . strtolower($region) . '|' . strtolower($city);
                if (!isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = $this->emptyGeoBucket($country, $region, $city, false);
                }
                $this->accumulateGeoStatusCounts($grouped[$groupKey], (string) $log->delivery_status, $isOpened);
            }

            // Batch backfill resolved geolocation onto recipient_logs instead of 1 UPDATE per row
            foreach ($backfillBuckets as $bucket) {
                $payload = [
                    'country' => $bucket['country'],
                    'region' => $bucket['region'],
                    'city' => $bucket['city'],
                ];
                foreach (array_chunk($bucket['ids'], 500) as $idChunk) {
                    DB::table('recipient_logs')->whereIn('id', $idChunk)->update($payload);
                }
            }
        }

        $geoData = array_values($grouped);
        usort($geoData, function (array $a, array $b) {
            return [$b['delivered_count'], $b['open_count'], $b['total_count']]
                <=> [$a['delivered_count'], $a['open_count'], $a['total_count']];
        });

        return [
            'geo_data' => $geoData,
            'unlocated_summary' => $unlocatedSummary,
        ];
    }

    /**
     * Batch-load CRM geolocation maps using indexed exact lookups first,
     * then cached corporate-domain fallback queries only for unresolved domains.
     */
    protected function resolveCrmLocationLookups($logs, \App\Services\SalesforceService $sfService): array
    {
        $byRecordId = [];
        $byEmail = [];
        $byDomain = [];

        $recordIds = $logs->pluck('salesforce_record_id')
            ->filter(fn ($v) => !empty($v) && $v !== 'N/A' && !str_starts_with((string) $v, 'RAW_'))
            ->unique()
            ->values()
            ->all();
        $emails = $logs->pluck('email')
            ->filter()
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->unique()
            ->values()
            ->all();

        if (empty($recordIds) && empty($emails)) {
            return [$byRecordId, $byEmail, $byDomain];
        }

        $driver = DB::connection()->getDriverName();
        $isCaseInsensitiveCollation = in_array($driver, ['mysql', 'mariadb'], true);
        $hasLeads = $this->hasTable('salesforce_leads');
        $hasContacts = $this->hasTable('salesforce_contacts');
        $hasAccounts = $this->hasTable('salesforce_accounts');
        $hasMocks = $this->hasTable('salesforce_mock_records');

        $storeGeo = function (?string $recId, ?string $email, ?string $country, ?string $region, ?string $city) use (&$byRecordId, &$byEmail, &$byDomain, $sfService): void {
            $c = trim((string) ($country ?? ''));
            if ($c === '') {
                return;
            }
            $entry = [
                'country' => $c,
                'region' => trim((string) ($region ?? '')),
                'city' => trim((string) ($city ?? '')),
            ];
            if (!empty($recId) && !isset($byRecordId[$recId])) {
                $byRecordId[$recId] = $entry;
            }
            $em = strtolower(trim((string) ($email ?? '')));
            if ($em !== '' && !isset($byEmail[$em])) {
                $byEmail[$em] = $entry;
            }
            $domain = $sfService->extractEmailDomain($em);
            if ($domain && $sfService->isCorporateEmailDomain($domain) && !isset($byDomain[$domain])) {
                $byDomain[$domain] = $entry;
            }
        };

        $applyExactFilter = function ($q, string $idCol, string $emailCol, array $idChunk, array $emailChunk) use ($isCaseInsensitiveCollation): void {
            if (!empty($idChunk)) {
                $q->whereIn($idCol, $idChunk);
            } else {
                if ($isCaseInsensitiveCollation) {
                    $q->whereIn($emailCol, $emailChunk);
                } else {
                    $placeholders = implode(',', array_fill(0, count($emailChunk), '?'));
                    $q->whereRaw("LOWER({$emailCol}) IN ({$placeholders})", $emailChunk);
                }
            }
        };

        // Pass 1: Indexed exact Salesforce ID lookup (chunked)
        if (!empty($recordIds)) {
            foreach (array_chunk($recordIds, 500) as $idChunk) {
                if ($hasLeads) {
                    $leads = DB::table('salesforce_leads')
                        ->whereIn('salesforce_id', $idChunk)
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['salesforce_id', 'email', 'country', 'state', 'city']);
                    foreach ($leads as $l) {
                        $storeGeo($l->salesforce_id, $l->email, $l->country, $l->state, $l->city);
                    }
                }

                if ($hasContacts) {
                    $query = DB::table('salesforce_contacts')
                        ->whereIn('salesforce_contacts.salesforce_id', $idChunk);
                    if ($hasAccounts) {
                        $contacts = $query
                            ->leftJoin('salesforce_accounts', 'salesforce_contacts.account_id', '=', 'salesforce_accounts.salesforce_id')
                            ->get([
                                'salesforce_contacts.salesforce_id',
                                'salesforce_contacts.email',
                                'salesforce_contacts.mailing_country',
                                'salesforce_contacts.mailing_state',
                                'salesforce_contacts.mailing_city',
                                'salesforce_accounts.billing_country',
                                'salesforce_accounts.billing_state',
                                'salesforce_accounts.billing_city',
                            ]);
                        foreach ($contacts as $c) {
                            $storeGeo(
                                $c->salesforce_id,
                                $c->email,
                                $c->mailing_country ?: $c->billing_country,
                                $c->mailing_state ?: $c->billing_state,
                                $c->mailing_city ?: $c->billing_city
                            );
                        }
                    } else {
                        $contacts = $query->get(['salesforce_id', 'email', 'mailing_country', 'mailing_state', 'mailing_city']);
                        foreach ($contacts as $c) {
                            $storeGeo($c->salesforce_id, $c->email, $c->mailing_country, $c->mailing_state, $c->mailing_city);
                        }
                    }
                }

                if ($hasMocks) {
                    $mocks = DB::table('salesforce_mock_records')
                        ->whereIn('id', $idChunk)
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['id', 'email', 'country', 'region']);
                    foreach ($mocks as $m) {
                        $storeGeo($m->id, $m->email, $m->country, $m->region, '');
                    }
                }
            }
        }

        // Pass 2: Indexed exact email lookup only for logs not matched by salesforce_record_id
        $remainingEmails = [];
        foreach ($logs as $log) {
            $recId = (string) ($log->salesforce_record_id ?? '');
            if ($recId !== '' && isset($byRecordId[$recId])) {
                continue;
            }
            $em = strtolower(trim((string) ($log->email ?? '')));
            if ($em !== '' && !isset($byEmail[$em])) {
                $remainingEmails[$em] = $em;
            }
        }

        if (!empty($remainingEmails)) {
            foreach (array_chunk(array_values($remainingEmails), 500) as $emailChunk) {
                if ($hasLeads) {
                    $leads = DB::table('salesforce_leads')
                        ->where(fn ($q) => $applyExactFilter($q, 'salesforce_id', 'email', [], $emailChunk))
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['salesforce_id', 'email', 'country', 'state', 'city']);
                    foreach ($leads as $l) {
                        $storeGeo($l->salesforce_id, $l->email, $l->country, $l->state, $l->city);
                    }
                }

                if ($hasContacts) {
                    $query = DB::table('salesforce_contacts')
                        ->where(fn ($q) => $applyExactFilter($q, 'salesforce_contacts.salesforce_id', 'salesforce_contacts.email', [], $emailChunk));
                    if ($hasAccounts) {
                        $contacts = $query
                            ->leftJoin('salesforce_accounts', 'salesforce_contacts.account_id', '=', 'salesforce_accounts.salesforce_id')
                            ->get([
                                'salesforce_contacts.salesforce_id',
                                'salesforce_contacts.email',
                                'salesforce_contacts.mailing_country',
                                'salesforce_contacts.mailing_state',
                                'salesforce_contacts.mailing_city',
                                'salesforce_accounts.billing_country',
                                'salesforce_accounts.billing_state',
                                'salesforce_accounts.billing_city',
                            ]);
                        foreach ($contacts as $c) {
                            $storeGeo(
                                $c->salesforce_id,
                                $c->email,
                                $c->mailing_country ?: $c->billing_country,
                                $c->mailing_state ?: $c->billing_state,
                                $c->mailing_city ?: $c->billing_city
                            );
                        }
                    } else {
                        $contacts = $query->get(['salesforce_id', 'email', 'mailing_country', 'mailing_state', 'mailing_city']);
                        foreach ($contacts as $c) {
                            $storeGeo($c->salesforce_id, $c->email, $c->mailing_country, $c->mailing_state, $c->mailing_city);
                        }
                    }
                }

                if ($hasMocks) {
                    $mocks = DB::table('salesforce_mock_records')
                        ->where(fn ($q) => $applyExactFilter($q, 'id', 'email', [], $emailChunk))
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['id', 'email', 'country', 'region']);
                    foreach ($mocks as $m) {
                        $storeGeo($m->id, $m->email, $m->country, $m->region, '');
                    }
                }
            }
        }

        // Pass 3: Corporate-domain LIKE fallback ONLY for still-unresolved corporate domains (cached outside testing)
        $remainingDomains = [];
        foreach ($logs as $log) {
            $recId = (string) ($log->salesforce_record_id ?? '');
            $em = strtolower(trim((string) ($log->email ?? '')));
            if (($recId !== '' && isset($byRecordId[$recId])) || ($em !== '' && isset($byEmail[$em]))) {
                continue;
            }
            $domain = $sfService->extractEmailDomain($em);
            if ($domain && $sfService->isCorporateEmailDomain($domain) && !isset($byDomain[$domain])) {
                $remainingDomains[$domain] = $domain;
            }
        }

        if (!empty($remainingDomains)) {
            $useDomainCache = !app()->environment('testing');
            $uncachedDomains = [];

            if ($useDomainCache) {
                $cacheKeys = [];
                foreach ($remainingDomains as $domain) {
                    $cacheKeys[$domain] = 'crm_domain_geo_v1:' . $domain;
                }
                $cachedEntries = \Illuminate\Support\Facades\Cache::many(array_values($cacheKeys));
                foreach ($cacheKeys as $domain => $key) {
                    if (array_key_exists($key, $cachedEntries) && $cachedEntries[$key] !== null) {
                        if (is_array($cachedEntries[$key])) {
                            $byDomain[$domain] = $cachedEntries[$key];
                        }
                    } else {
                        $uncachedDomains[] = $domain;
                    }
                }
            } else {
                $uncachedDomains = array_values($remainingDomains);
            }

            if (!empty($uncachedDomains)) {
                $applyDomainLike = function ($q, string $emailCol, array $domainList) use ($isCaseInsensitiveCollation): void {
                    foreach ($domainList as $domain) {
                        if ($isCaseInsensitiveCollation) {
                            $q->orWhere($emailCol, 'like', '%@' . $domain);
                        } else {
                            $q->orWhereRaw("LOWER({$emailCol}) LIKE ?", ['%@' . $domain]);
                        }
                    }
                };

                if ($hasContacts) {
                    $query = DB::table('salesforce_contacts')
                        ->where(fn ($q) => $applyDomainLike($q, 'salesforce_contacts.email', $uncachedDomains));
                    if ($hasAccounts) {
                        $contacts = $query
                            ->leftJoin('salesforce_accounts', 'salesforce_contacts.account_id', '=', 'salesforce_accounts.salesforce_id')
                            ->get([
                                'salesforce_contacts.salesforce_id',
                                'salesforce_contacts.email',
                                'salesforce_contacts.mailing_country',
                                'salesforce_contacts.mailing_state',
                                'salesforce_contacts.mailing_city',
                                'salesforce_accounts.billing_country',
                                'salesforce_accounts.billing_state',
                                'salesforce_accounts.billing_city',
                            ]);
                        foreach ($contacts as $c) {
                            $storeGeo(
                                $c->salesforce_id,
                                $c->email,
                                $c->mailing_country ?: $c->billing_country,
                                $c->mailing_state ?: $c->billing_state,
                                $c->mailing_city ?: $c->billing_city
                            );
                        }
                    } else {
                        $contacts = $query->get(['salesforce_id', 'email', 'mailing_country', 'mailing_state', 'mailing_city']);
                        foreach ($contacts as $c) {
                            $storeGeo($c->salesforce_id, $c->email, $c->mailing_country, $c->mailing_state, $c->mailing_city);
                        }
                    }
                }

                $stillUncached = array_values(array_filter($uncachedDomains, fn ($d) => !isset($byDomain[$d])));
                if ($hasLeads && !empty($stillUncached)) {
                    $leads = DB::table('salesforce_leads')
                        ->where(fn ($q) => $applyDomainLike($q, 'email', $stillUncached))
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['salesforce_id', 'email', 'country', 'state', 'city']);
                    foreach ($leads as $l) {
                        $storeGeo($l->salesforce_id, $l->email, $l->country, $l->state, $l->city);
                    }
                }

                $stillUncached = array_values(array_filter($uncachedDomains, fn ($d) => !isset($byDomain[$d])));
                if ($hasMocks && !empty($stillUncached)) {
                    $mocks = DB::table('salesforce_mock_records')
                        ->where(fn ($q) => $applyDomainLike($q, 'email', $stillUncached))
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->get(['id', 'email', 'country', 'region']);
                    foreach ($mocks as $m) {
                        $storeGeo($m->id, $m->email, $m->country, $m->region, '');
                    }
                }

                if ($useDomainCache) {
                    foreach ($uncachedDomains as $domain) {
                        if (isset($byDomain[$domain])) {
                            \Illuminate\Support\Facades\Cache::put('crm_domain_geo_v1:' . $domain, $byDomain[$domain], 21600);
                        } else {
                            \Illuminate\Support\Facades\Cache::put('crm_domain_geo_v1:' . $domain, 'miss', 900);
                        }
                    }
                }
            }
        }

        return [$byRecordId, $byEmail, $byDomain];
    }

    /**
     * Create an initialized geo/status bucket structure.
     */
    protected function emptyGeoBucket(string $country, string $region, string $city, bool $isUnresolved): array
    {
        return [
            'country' => $country,
            'region' => $region,
            'city' => $city,
            'is_unresolved' => $isUnresolved,
            'delivered_count' => 0,
            'open_count' => 0,
            'sent_count' => 0,
            'confirmed_delivered_count' => 0,
            'queued_count' => 0,
            'bounced_count' => 0,
            'failed_count' => 0,
            'unsubscribed_count' => 0,
            'spam_count' => 0,
            'total_count' => 0,
        ];
    }

    /**
     * Increment email sending status counters for a geo/status bucket.
     */
    protected function accumulateGeoStatusCounts(array &$bucket, string $status, bool $isOpened, int $count = 1, ?int $openCount = null): void
    {
        if ($count <= 0) {
            return;
        }

        $bucket['total_count'] += $count;

        if (in_array($status, ['sent', 'delivered', 'opened', 'unsubscribed'], true)) {
            $bucket['delivered_count'] += $count;
        }

        $resolvedOpens = $openCount !== null ? $openCount : ($isOpened ? $count : 0);
        if ($resolvedOpens > 0) {
            $bucket['open_count'] += $resolvedOpens;
        }

        match ($status) {
            'sent' => $bucket['sent_count'] += $count,
            'delivered' => $bucket['confirmed_delivered_count'] += $count,
            'bounce' => $bucket['bounced_count'] += $count,
            'failed' => $bucket['failed_count'] += $count,
            'unsubscribed' => $bucket['unsubscribed_count'] += $count,
            'spam_complaint' => $bucket['spam_count'] += $count,
            default => in_array($status, ['queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager'], true)
                ? $bucket['queued_count'] += $count
                : null,
        };
    }
}
