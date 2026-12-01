<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesforceSfUser;
use App\Models\SalesforceSyncLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class SalesforceSfUserAdminController extends Controller
{
    /**
     * Display the Admin panel Salesforce Custom Users (SF_User__c) directory with search and filters.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $isActive = $request->input('is_active');
        $process = $request->input('process');
        $team = $request->input('team');
        $location = $request->input('location');
        $perPage = (int) $request->input('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100])) {
            $perPage = 25;
        }

        if (Schema::hasTable('salesforce_sf_users')) {
            $query = SalesforceSfUser::query()
                ->with(['standardUser'])
                ->search($search)
                ->filterActive($isActive)
                ->filterProcess($process)
                ->filterTeam($team)
                ->filterLocation($location);

            $countRelations = [];
            if (Schema::hasTable('salesforce_leads')) {
                $countRelations[] = 'primeLeads';
            }
            if (Schema::hasTable('salesforce_accounts')) {
                $countRelations[] = 'primeAccounts';
            }
            if (Schema::hasTable('salesforce_contacts')) {
                $countRelations[] = 'primeContacts';
            }
            if ($countRelations !== []) {
                $query->withCount($countRelations);
            }

            $sfUsers = $query->orderBy('name', 'asc')
                ->paginate($perPage)
                ->withQueryString();

            $sfUsers->getCollection()->each(function ($u) {
                foreach (['prime_leads_count', 'prime_accounts_count', 'prime_contacts_count'] as $attr) {
                    if (!isset($u->$attr)) {
                        $u->setAttribute($attr, 0);
                    }
                }
            });

            $totalLocalSfUsers = SalesforceSfUser::count();

            $processes = SalesforceSfUser::whereNotNull('process')
                ->where('process', '!=', '')
                ->distinct()
                ->orderBy('process')
                ->pluck('process')
                ->toArray();

            $teams = SalesforceSfUser::whereNotNull('team')
                ->where('team', '!=', '')
                ->distinct()
                ->orderBy('team')
                ->pluck('team')
                ->toArray();

            $locations = SalesforceSfUser::whereNotNull('location')
                ->where('location', '!=', '')
                ->distinct()
                ->orderBy('location')
                ->pluck('location')
                ->toArray();
        } else {
            $sfUsers = new LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            $totalLocalSfUsers = 0;
            $processes = [];
            $teams = [];
            $locations = [];
        }

        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'SF_User__c')
                ->orderByDesc('started_at')
                ->first()
            : null;

        return view('admin.salesforce-sf-users.index', [
            'sfUsers' => $sfUsers,
            'totalLocalSfUsers' => $totalLocalSfUsers,
            'processes' => $processes,
            'teams' => $teams,
            'locations' => $locations,
            'latestSync' => $latestSync,
            'search' => $search,
            'selectedActive' => $isActive,
            'selectedProcess' => $process,
            'selectedTeam' => $team,
            'selectedLocation' => $location,
            'perPage' => $perPage,
        ]);
    }

    /**
     * API endpoint to get latest synchronization status and stats for SF_User__c.
     */
    public function syncStatus(): JsonResponse
    {
        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'SF_User__c')
                ->orderByDesc('started_at')
                ->first()
            : null;
        $totalLocalSfUsers = Schema::hasTable('salesforce_sf_users')
            ? SalesforceSfUser::count()
            : 0;

        return response()->json([
            'latest_sync' => $latestSync,
            'total_local_sf_users' => $totalLocalSfUsers,
        ]);
    }
}
