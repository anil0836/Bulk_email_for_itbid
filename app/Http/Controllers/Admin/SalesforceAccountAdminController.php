<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesforceAccount;
use App\Models\SalesforceSyncLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class SalesforceAccountAdminController extends Controller
{
    /**
     * Display the Admin panel Salesforce Accounts directory with search and filters.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $type = $request->input('type');
        $industry = $request->input('industry');
        $perPage = (int) $request->input('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100])) {
            $perPage = 25;
        }

        if (Schema::hasTable('salesforce_accounts')) {
            $query = SalesforceAccount::query()
                ->with(['owner', 'primeOwner'])
                ->search($search)
                ->filterType($type)
                ->filterIndustry($industry);

            if (Schema::hasTable('salesforce_contacts')) {
                $query->withCount('contacts');
            }

            $accounts = $query->orderBy('salesforce_updated_at', 'desc')
                ->orderBy('id', 'desc')
                ->paginate($perPage)
                ->withQueryString();

            $accounts->getCollection()->each(function ($acc) {
                if (!isset($acc->contacts_count)) {
                    $acc->setAttribute('contacts_count', 0);
                }
            });

            $totalLocalAccounts = SalesforceAccount::count();

            $types = SalesforceAccount::whereNotNull('type')
                ->where('type', '!=', '')
                ->distinct()
                ->orderBy('type')
                ->pluck('type')
                ->toArray();

            $industries = SalesforceAccount::whereNotNull('industry')
                ->where('industry', '!=', '')
                ->distinct()
                ->orderBy('industry')
                ->pluck('industry')
                ->toArray();
        } else {
            $accounts = new LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            $totalLocalAccounts = 0;
            $types = [];
            $industries = [];
        }

        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'Account')
                ->orderByDesc('started_at')
                ->first()
            : null;

        return view('admin.salesforce-accounts.index', [
            'accounts' => $accounts,
            'totalLocalAccounts' => $totalLocalAccounts,
            'types' => $types,
            'industries' => $industries,
            'latestSync' => $latestSync,
            'search' => $search,
            'selectedType' => $type,
            'selectedIndustry' => $industry,
            'perPage' => $perPage,
        ]);
    }

    /**
     * API endpoint to get latest synchronization status and stats for Accounts.
     */
    public function syncStatus(): JsonResponse
    {
        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'Account')
                ->orderByDesc('started_at')
                ->first()
            : null;
        $totalLocalAccounts = Schema::hasTable('salesforce_accounts')
            ? SalesforceAccount::count()
            : 0;

        return response()->json([
            'latest_sync' => $latestSync,
            'total_local_accounts' => $totalLocalAccounts,
        ]);
    }
}
