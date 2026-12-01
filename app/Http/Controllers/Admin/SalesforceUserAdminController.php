<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesforceSyncLog;
use App\Models\SalesforceUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class SalesforceUserAdminController extends Controller
{
    /**
     * Display the Admin panel Salesforce Users directory with search and filters.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $isActive = $request->input('is_active');
        $userType = $request->input('user_type');
        $perPage = (int) $request->input('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100])) {
            $perPage = 25;
        }

        if (Schema::hasTable('salesforce_users')) {
            $query = SalesforceUser::query()
                ->with(['manager'])
                ->search($search)
                ->filterActive($isActive)
                ->filterUserType($userType);

            $countRelations = [];
            if (Schema::hasTable('salesforce_leads')) {
                $countRelations[] = 'leads';
            }
            if (Schema::hasTable('salesforce_accounts')) {
                $countRelations[] = 'accounts';
            }
            if (Schema::hasTable('salesforce_contacts')) {
                $countRelations[] = 'contacts';
            }
            if ($countRelations !== []) {
                $query->withCount($countRelations);
            }

            $users = $query->orderBy('name', 'asc')
                ->paginate($perPage)
                ->withQueryString();

            $users->getCollection()->each(function ($u) {
                foreach (['leads_count', 'accounts_count', 'contacts_count'] as $attr) {
                    if (!isset($u->$attr)) {
                        $u->setAttribute($attr, 0);
                    }
                }
            });

            $totalLocalUsers = SalesforceUser::count();

            $userTypes = SalesforceUser::whereNotNull('user_type')
                ->where('user_type', '!=', '')
                ->distinct()
                ->orderBy('user_type')
                ->pluck('user_type')
                ->toArray();
        } else {
            $users = new LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            $totalLocalUsers = 0;
            $userTypes = [];
        }

        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'User')
                ->orderByDesc('started_at')
                ->first()
            : null;

        return view('admin.salesforce-users.index', [
            'users' => $users,
            'totalLocalUsers' => $totalLocalUsers,
            'userTypes' => $userTypes,
            'latestSync' => $latestSync,
            'search' => $search,
            'selectedActive' => $isActive,
            'selectedUserType' => $userType,
            'perPage' => $perPage,
        ]);
    }

    /**
     * API endpoint to get latest synchronization status and stats for Users.
     */
    public function syncStatus(): JsonResponse
    {
        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'User')
                ->orderByDesc('started_at')
                ->first()
            : null;
        $totalLocalUsers = Schema::hasTable('salesforce_users')
            ? SalesforceUser::count()
            : 0;

        return response()->json([
            'latest_sync' => $latestSync,
            'total_local_users' => $totalLocalUsers,
        ]);
    }
}
