<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SalesforceContact;
use App\Models\SalesforceSyncLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class SalesforceContactAdminController extends Controller
{
    /**
     * Display the Admin panel Salesforce Contacts directory with search and filters.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $leadSource = $request->input('lead_source');
        $customOwner = $request->input('custom_owner');
        $ownerId = $request->input('owner_id');
        $primeOwnerId = $request->input('prime_owner_id');
        $sfUserId = $request->input('salesforce_sf_user_id');
        $perPage = (int) $request->input('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100])) {
            $perPage = 25;
        }

        $user = $request->user() ?: \Illuminate\Support\Facades\Auth::user() ?: \App\Models\User::find(session('user_id'));

        if (Schema::hasTable('salesforce_contacts')) {
            $query = SalesforceContact::query()
                ->with(['account', 'owner', 'primeOwner', 'salesforceOwner'])
                ->forUser($user)
                ->search($search)
                ->filterLeadSource($leadSource)
                ->filterCustomOwner($customOwner)
                ->filterOwner($ownerId)
                ->filterPrimeOwner($primeOwnerId)
                ->filterSalesforceSfUser($sfUserId ? (int)$sfUserId : null);

            $contacts = $query->orderBy('salesforce_updated_at', 'desc')
                ->orderBy('id', 'desc')
                ->paginate($perPage)
                ->withQueryString();

            $totalLocalContacts = SalesforceContact::forUser($user)->count();

            $leadSources = SalesforceContact::whereNotNull('lead_source')
                ->where('lead_source', '!=', '')
                ->distinct()
                ->orderBy('lead_source')
                ->pluck('lead_source')
                ->toArray();

            $customOwners = SalesforceContact::whereNotNull('Custom_Owner__c')
                ->where('Custom_Owner__c', '!=', '')
                ->distinct()
                ->orderBy('Custom_Owner__c')
                ->pluck('Custom_Owner__c')
                ->toArray();
        } else {
            $contacts = new LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            $totalLocalContacts = 0;
            $leadSources = [];
            $customOwners = [];
        }

        $sfUsers = Schema::hasTable('salesforce_sf_users')
            ? \App\Models\SalesforceSfUser::orderBy('name')
                ->select('id', 'salesforce_id', 'name', 'emp_name', 'emp_email')
                ->get()
            : collect();

        $standardUsers = Schema::hasTable('salesforce_users')
            ? \App\Models\SalesforceUser::orderBy('name')
                ->select('salesforce_id', 'name', 'username')
                ->get()
            : collect();

        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'Contact')
                ->orderByDesc('started_at')
                ->first()
            : null;

        return view('admin.salesforce-contacts.index', [
            'contacts' => $contacts,
            'totalLocalContacts' => $totalLocalContacts,
            'leadSources' => $leadSources,
            'customOwners' => $customOwners,
            'sfUsers' => $sfUsers,
            'standardUsers' => $standardUsers,
            'latestSync' => $latestSync,
            'search' => $search,
            'selectedSource' => $leadSource,
            'selectedCustomOwner' => $customOwner,
            'selectedOwner' => $ownerId,
            'selectedPrimeOwner' => $primeOwnerId,
            'selectedSfUserId' => $sfUserId,
            'perPage' => $perPage,
        ]);
    }

    /**
     * API endpoint to get latest synchronization status and stats for Contacts.
     */
    public function syncStatus(Request $request): JsonResponse
    {
        $user = $request->user() ?: \Illuminate\Support\Facades\Auth::user() ?: \App\Models\User::find(session('user_id'));
        $latestSync = Schema::hasTable('salesforce_sync_logs')
            ? SalesforceSyncLog::where('object_type', 'Contact')
                ->orderByDesc('started_at')
                ->first()
            : null;
        $totalLocalContacts = Schema::hasTable('salesforce_contacts')
            ? SalesforceContact::forUser($user)->count()
            : 0;

        return response()->json([
            'latest_sync' => $latestSync,
            'total_local_contacts' => $totalLocalContacts,
        ]);
    }
}
