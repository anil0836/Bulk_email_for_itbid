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

        $resetUtc = app(\App\Services\ReportingResetService::class)->getResetTimestampUtc();

        // Apply filters helper
        $applyFilters = function ($query) use ($role, $userId, $startDate, $endDate, $campaignId, $teamMemberId, $managedTeams, $isMgr, $resetUtc) {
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
                $subordinateIds = User::where('manager_id', $userId)->pluck('id')->toArray();
                if ($role === 'manager' && !empty($subordinateIds)) {
                    $subLineManagerIds = User::whereIn('id', $subordinateIds)->where('role', 'line_manager')->pluck('id')->toArray();
                    if (!empty($subLineManagerIds)) {
                        $subUserIds = User::whereIn('manager_id', $subLineManagerIds)->pluck('id')->toArray();
                        $subordinateIds = array_unique(array_merge($subordinateIds, $subUserIds));
                    }
                }
                $subordinateIds[] = $userId;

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
            $membersColl = $teamService->getTeamMembersForManager($user);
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

        // 1. Core counters
        $baseLogQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
        $applyFilters($baseLogQuery);

        $countsRow = (clone $baseLogQuery)->selectRaw("
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('sent', 'delivered', 'opened', 'unsubscribed', 'bounce', 'spam_complaint', 'failed') THEN 1 END) as total_triggered,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager') THEN 1 END) as queued,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('" . implode("','", $sentStatuses) . "') THEN 1 END) as total_sent,
            COUNT(CASE WHEN recipient_logs.delivery_status IN ('sent', 'delivered', 'opened', 'unsubscribed') THEN 1 END) as delivered,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'spam_complaint' THEN 1 END) as spam_marked,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'bounce' THEN 1 END) as bounced,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'failed' THEN 1 END) as undelivered,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'opened' THEN 1 END) as opened,
            COUNT(CASE WHEN recipient_logs.delivery_status = 'unsubscribed' THEN 1 END) as unsubscribed
        ")->first();

        $totalTriggered = (int) ($countsRow->total_triggered ?? 0);
        $queued = (int) ($countsRow->queued ?? 0);
        $totalSent = (int) ($countsRow->total_sent ?? 0);
        $spamMarked = (int) ($countsRow->spam_marked ?? 0);
        $bounced = (int) ($countsRow->bounced ?? 0);
        $undelivered = (int) ($countsRow->undelivered ?? 0);
        $opened = (int) ($countsRow->opened ?? 0);
        $unsubscribed = (int) ($countsRow->unsubscribed ?? 0);

        // Delivered must be total sent - undelivered (and minus bounced)
        $delivered = max(0, $totalSent - $undelivered - $bounced);

        // Unique Opens (either logged in recipient_opens or marked as opened status)
        $opensQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id');
        $applyFilters($opensQuery);
        $uniqueOpens = $opensQuery->where(function ($q) {
            $q->where('recipient_logs.delivery_status', 'opened')
              ->orWhereExists(function ($sub) {
                  $sub->select(DB::raw(1))
                      ->from('recipient_opens')
                      ->whereColumn('recipient_opens.recipient_log_id', 'recipient_logs.id');
              });
        })->count();

        // Unique Clicks
        $clicksQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->join('recipient_clicks', 'recipient_clicks.recipient_log_id', '=', 'recipient_logs.id');
        $applyFilters($clicksQuery);
        $uniqueClicks = $clicksQuery->distinct()->count('recipient_logs.id');

        $openRate = $delivered > 0 ? round(($uniqueOpens / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueOpens / $totalSent) * 100, 2) : 0.0);
        $clickRate = $delivered > 0 ? round(($uniqueClicks / $delivered) * 100, 2) : ($totalSent > 0 ? round(($uniqueClicks / $totalSent) * 100, 2) : 0.0);
        $unsubRate = $totalSent > 0 ? round(($unsubscribed / $totalSent) * 100, 2) : 0.0;

        $counters = [
            'total_triggered' => $totalTriggered,
            'queued' => $queued,
            'total_sent' => $totalSent,
            'delivered' => $delivered,
            'spam_marked' => $spamMarked,
            'bounced' => $bounced,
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

        // 3. Volumetric Trend Chart (Daily sending volumes)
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

        // 4. Open Timeline Chart Data (hourly engagement)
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

        // 5. Recent Campaigns
        $recentCampQuery = DB::table('campaigns')
            ->join('users', 'campaigns.user_id', '=', 'users.id');
        $applyFilters($recentCampQuery);

        $recentCampaigns = $recentCampQuery
            ->select('campaigns.*', 'users.username')
            ->orderBy('campaigns.created_at', 'desc')
            ->limit(10)
            ->get()
            ->toArray();

        // 6. Link Clicks Breakdown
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

        // 7. Device Type Breakdown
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
            $subordinateIds = User::where('manager_id', $userId)->pluck('id')->toArray();
            if ($role === 'manager' && !empty($subordinateIds)) {
                $subLineManagerIds = User::whereIn('id', $subordinateIds)->where('role', 'line_manager')->pluck('id')->toArray();
                if (!empty($subLineManagerIds)) {
                    $subUserIds = User::whereIn('manager_id', $subLineManagerIds)->pluck('id')->toArray();
                    $subordinateIds = array_unique(array_merge($subordinateIds, $subUserIds));
                }
            }
            $subordinateIds[] = $userId;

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

        $recipients = $query
            ->select('recipient_logs.email', 'recipient_logs.salesforce_record_id', 'recipient_logs.sent_at', 'recipient_logs.created_at', 'campaigns.subject as campaign_subject')
            ->orderByRaw('COALESCE(recipient_logs.sent_at, recipient_logs.created_at) desc')
            ->get();

        return response()->json($recipients);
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

        $logsQuery = DB::table('recipient_logs')
            ->join('campaigns', 'recipient_logs.campaign_id', '=', 'campaigns.id')
            ->whereIn('recipient_logs.delivery_status', $activeStatuses);
        $applyFilters($logsQuery);

        $logs = $logsQuery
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

        $unlocatedSummary = $this->emptyGeoBucket('', '', '', true);
        if ($logs->isEmpty()) {
            return ['geo_data' => [], 'unlocated_summary' => $unlocatedSummary];
        }

        $logIds = $logs->pluck('id')->all();
        $openLogsMap = [];
        $openGeoMap = [];

        if (Schema::hasTable('recipient_opens')) {
            foreach (array_chunk($logIds, 500) as $idChunk) {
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

        $sfService = app(\App\Services\SalesforceService::class);
        [$byRecordId, $byEmail, $byDomain] = $this->resolveCrmLocationLookups($logs, $sfService);

        $grouped = [];
        $uncachedNetworkLookups = 0;
        foreach ($logs as $log) {
            $country = trim((string) ($log->country ?? ''));
            $region = trim((string) ($log->region ?? ''));
            $city = trim((string) ($log->city ?? ''));
            $wasUnsetInLog = ($country === '');

            if ($country === '' && isset($openGeoMap[$log->id])) {
                $country = $openGeoMap[$log->id]['country'];
                $region = $openGeoMap[$log->id]['region'];
                $city = $openGeoMap[$log->id]['city'];
            }

            if ($country === '') {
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
                } elseif ($emailKey !== '') {
                    $wasCached = $domain && \Illuminate\Support\Facades\Cache::has('geo_domain_mx_v1:' . strtolower($domain));
                    $allowNetwork = $uncachedNetworkLookups < 15;
                    $fallback = $sfService->inferLocationFromEmailDomain($log->email, false, $allowNetwork);
                    if (!$wasCached && $allowNetwork && $domain && $sfService->isCorporateEmailDomain($domain)) {
                        $uncachedNetworkLookups++;
                    }
                }

                if ($fallback) {
                    $country = $fallback['country'];
                    $region = $region !== '' ? $region : $fallback['region'];
                    $city = $city !== '' ? $city : $fallback['city'];
                }
            }

            if ($wasUnsetInLog && $country !== '') {
                DB::table('recipient_logs')->where('id', $log->id)->update([
                    'country' => $country,
                    'region' => $region !== '' ? $region : null,
                    'city' => $city !== '' ? $city : null,
                ]);
            }

            $isOpened = $log->delivery_status === 'opened' || !empty($openLogsMap[$log->id]);

            if ($country === '') {
                $this->accumulateGeoStatusCounts($unlocatedSummary, $log->delivery_status, $isOpened);
                continue;
            }

            $groupKey = strtolower($country) . '|' . strtolower($region) . '|' . strtolower($city);
            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = $this->emptyGeoBucket($country, $region, $city, false);
            }
            $this->accumulateGeoStatusCounts($grouped[$groupKey], $log->delivery_status, $isOpened);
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
     * Batch-load CRM geolocation maps keyed by Salesforce ID, lowercase email, and corporate domain.
     */
    protected function resolveCrmLocationLookups($logs, \App\Services\SalesforceService $sfService): array
    {
        $byRecordId = [];
        $byEmail = [];
        $byDomain = [];

        $recordIds = $logs->pluck('salesforce_record_id')->filter(fn ($v) => !empty($v) && $v !== 'N/A' && !str_starts_with((string) $v, 'RAW_'))->unique()->values()->all();
        $emails = $logs->pluck('email')->filter()->map(fn ($e) => strtolower(trim((string) $e)))->unique()->values()->all();
        $corpDomains = collect($emails)
            ->map(fn ($e) => $sfService->extractEmailDomain($e))
            ->filter(fn ($d) => $d && $sfService->isCorporateEmailDomain($d))
            ->unique()
            ->values()
            ->all();

        if (empty($recordIds) && empty($emails) && empty($corpDomains)) {
            return [$byRecordId, $byEmail, $byDomain];
        }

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

        $applyLookupFilters = function ($q, string $idCol, string $emailCol) use ($recordIds, $emails, $corpDomains): void {
            if (!empty($recordIds)) {
                $q->whereIn($idCol, $recordIds);
            }
            if (!empty($emails)) {
                $placeholders = implode(',', array_fill(0, count($emails), '?'));
                $q->orWhereRaw("LOWER({$emailCol}) IN ({$placeholders})", $emails);
            }
            foreach ($corpDomains as $domain) {
                $q->orWhereRaw("LOWER({$emailCol}) LIKE ?", ['%@' . $domain]);
            }
        };

        if (Schema::hasTable('salesforce_leads')) {
            $leads = DB::table('salesforce_leads')
                ->where(fn ($q) => $applyLookupFilters($q, 'salesforce_id', 'email'))
                ->whereNotNull('country')
                ->where('country', '!=', '')
                ->get(['salesforce_id', 'email', 'country', 'state', 'city']);

            foreach ($leads as $l) {
                $storeGeo($l->salesforce_id, $l->email, $l->country, $l->state, $l->city);
            }
        }

        if (Schema::hasTable('salesforce_contacts')) {
            $query = DB::table('salesforce_contacts')
                ->where(fn ($q) => $applyLookupFilters($q, 'salesforce_contacts.salesforce_id', 'salesforce_contacts.email'));

            if (Schema::hasTable('salesforce_accounts')) {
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

        if (Schema::hasTable('salesforce_mock_records')) {
            $mocks = DB::table('salesforce_mock_records')
                ->where(fn ($q) => $applyLookupFilters($q, 'id', 'email'))
                ->whereNotNull('country')
                ->where('country', '!=', '')
                ->get(['id', 'email', 'country', 'region']);

            foreach ($mocks as $m) {
                $storeGeo($m->id, $m->email, $m->country, $m->region, '');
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
    protected function accumulateGeoStatusCounts(array &$bucket, string $status, bool $isOpened): void
    {
        $bucket['total_count']++;

        if (in_array($status, ['sent', 'delivered', 'opened', 'unsubscribed'], true)) {
            $bucket['delivered_count']++;
        }
        if ($isOpened) {
            $bucket['open_count']++;
        }

        match ($status) {
            'sent' => $bucket['sent_count']++,
            'delivered' => $bucket['confirmed_delivered_count']++,
            'bounce' => $bucket['bounced_count']++,
            'failed' => $bucket['failed_count']++,
            'unsubscribed' => $bucket['unsubscribed_count']++,
            'spam_complaint' => $bucket['spam_count']++,
            default => in_array($status, ['queued', 'scheduled', 'pending_approval', 'pending_line_manager', 'pending_manager'], true)
                ? $bucket['queued_count']++
                : null,
        };
    }
}
