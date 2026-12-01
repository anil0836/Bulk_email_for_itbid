<?php

namespace App\Services;

use App\Models\GlobalSuppression;
use App\Models\SalesforceAccount;
use App\Models\SalesforceCache;
use App\Models\SalesforceContact;
use App\Models\SalesforceLead;
use App\Models\SalesforceMockRecord;
use App\Models\SalesforceSfUser;
use App\Models\SalesforceUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SalesforceService
{
    /**
     * Retrieve Lead picklist metadata from the local CRM database and standard options.
     */
    public function getLeadPicklists(bool $forceRefresh = false): array
    {
        return $this->getLocalPicklists('Lead', $forceRefresh);
    }

    /**
     * Retrieve Contact picklist metadata from the local CRM database and standard options.
     */
    public function getContactPicklists(bool $forceRefresh = false): array
    {
        return $this->getLocalPicklists('Contact', $forceRefresh);
    }

    /**
     * Build picklist metadata strictly from local database records and standard CRM options.
     */
    public function getLocalPicklists(string $objectType = 'Lead', bool $forceRefresh = false): array
    {
        $normalizedType = strtolower($objectType) === 'contact' ? 'contact' : 'lead';
        $cacheKey = "local_crm_{$normalizedType}_picklists_metadata";

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        } elseif (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if (!empty($cached['success']) && !empty($cached['fields'])) {
                return $cached;
            }
            Cache::forget($cacheKey);
        }

        // 1. Regions
        $standardRegions = [
            'APAC', 'Canada', 'CEE', 'Eurasia',
            'Far East Asia + Southeast Asia Countries + Latin America',
            'LATAM', 'MEA', 'Other', 'Sub-Saharan Africa', 'USA', 'West Europe',
        ];
        try {
            $dbContactRegions = SalesforceContact::whereNotNull('Region_Acc__c')
                ->where('Region_Acc__c', '!=', '')
                ->distinct()
                ->pluck('Region_Acc__c')
                ->toArray();
            $dbLeadRegions = SalesforceLead::whereNotNull('state')
                ->where('state', '!=', '')
                ->distinct()
                ->pluck('state')
                ->toArray();
            $standardRegions = array_values(array_unique(array_filter(array_map(
                'trim',
                array_merge($standardRegions, $dbContactRegions, $dbLeadRegions)
            ))));
            sort($standardRegions);
        } catch (\Throwable $e) {
        }

        $regionValues = array_map(fn ($r) => [
            'label' => $r,
            'value' => $r,
            'defaultValue' => false,
            'validFor' => null,
        ], $standardRegions);

        // 2. Deal Categories
        $standardCategories = [
            'AC Adaptors', 'AIO', 'Audio Accessories', 'Bar Code Scanner', 'Barebone/Scrap Desktops',
            'Barebone/Scrap Laptops', 'Cable Assemblies', 'Camera', 'CCTV/DVR', 'Chromebook',
            'CPU', 'CPU Fan', 'Desktop C2D', 'Desktop I Series', 'Docking Stations',
            'Energy Audit Equipment', 'E-Scrap', 'Fax machine', 'Gaming PC/Consoles', 'HDD',
            'HighEnd Desktops', 'HighEnd Laptops', 'iMac', 'iPads', 'iPhones', 'IP Phone',
            'Keyboard', 'Laptop C2D', 'Laptop I Series', 'LCD', 'MacBooks', 'MacMini',
            'Memory', 'Mobiles', 'Mouse', 'Networking Equipment', 'Phone', 'POS',
            'Power Cable', 'Printers', 'RAM', 'Router', 'Servers / Rack Servers', 'Solar Panel',
            'Speakers', 'Stylus', 'Switch Board', 'Tablet', 'Thin Clients', 'Toner/Cartridges',
            'Video Cards', 'Wearables', 'Workstation', 'Other',
        ];

        try {
            $leadCats = SalesforceLead::whereNotNull('Deal_Category__c')
                ->where('Deal_Category__c', '!=', '')
                ->distinct()
                ->pluck('Deal_Category__c');
            $contactCats = SalesforceContact::whereNotNull('Deal_Category__c')
                ->where('Deal_Category__c', '!=', '')
                ->distinct()
                ->pluck('Deal_Category__c');

            $dbCats = [];
            foreach ($leadCats->merge($contactCats) as $dc) {
                foreach (explode(';', (string) $dc) as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '') {
                        $dbCats[] = $trimmed;
                    }
                }
            }
            if (!empty($dbCats)) {
                $standardCategories = array_values(array_unique(array_merge($standardCategories, $dbCats)));
                sort($standardCategories);
            }
        } catch (\Throwable $e) {
        }

        $categoryValues = array_map(fn ($c) => [
            'label' => $c,
            'value' => $c,
            'defaultValue' => false,
            'validFor' => null,
        ], $standardCategories);

        // 3. Countries
        $standardCountries = [
            'United States', 'United Kingdom', 'Canada', 'Australia',
            'Germany', 'France', 'India', 'United Arab Emirates',
        ];
        try {
            $contactCountries = SalesforceContact::whereNotNull('mailing_country')
                ->where('mailing_country', '!=', '')
                ->distinct()
                ->pluck('mailing_country')
                ->toArray();
            $leadCountries = SalesforceLead::whereNotNull('country')
                ->where('country', '!=', '')
                ->distinct()
                ->pluck('country')
                ->toArray();

            $standardCountries = array_values(array_unique(array_filter(array_map(
                'trim',
                array_merge($standardCountries, $contactCountries, $leadCountries)
            ))));
            sort($standardCountries);
        } catch (\Throwable $e) {
        }

        $countryValues = array_map(fn ($cty) => [
            'label' => $cty,
            'value' => $cty,
            'code' => $cty,
            'defaultValue' => false,
            'validFor' => null,
        ], $standardCountries);

        $result = $normalizedType === 'contact'
            ? [
                'success' => true,
                'object' => 'Contact',
                'isFallback' => true,
                'fields' => [
                    'Deal_Category__c' => [
                        'key' => 'deal_category',
                        'name' => 'Deal_Category__c',
                        'label' => 'Deal Category',
                        'type' => 'multipicklist',
                        'values' => $categoryValues,
                    ],
                    'Region_Acc__c' => [
                        'key' => 'region',
                        'name' => 'Region_Acc__c',
                        'label' => 'Region',
                        'type' => 'string',
                        'values' => $regionValues,
                    ],
                    'MailingCountry' => [
                        'key' => 'country',
                        'name' => 'MailingCountry',
                        'label' => 'Country',
                        'type' => 'string',
                        'values' => $countryValues,
                    ],
                ],
            ]
            : [
                'success' => true,
                'object' => 'Lead',
                'isFallback' => true,
                'fields' => [
                    'Deal_Category__c' => [
                        'key' => 'deal_category',
                        'name' => 'Deal_Category__c',
                        'label' => 'Deal Category',
                        'type' => 'multipicklist',
                        'values' => $categoryValues,
                    ],
                    'Region__c' => [
                        'key' => 'region',
                        'name' => 'Region__c',
                        'label' => 'Region',
                        'type' => 'picklist',
                        'values' => $regionValues,
                    ],
                    'Country_Custom__c' => [
                        'key' => 'country',
                        'name' => 'Country_Custom__c',
                        'label' => 'Country',
                        'type' => 'picklist',
                        'values' => $countryValues,
                    ],
                ],
            ];

        Cache::put($cacheKey, $result, 3600);

        return $result;
    }

    /**
     * Retrieves a Salesforce record from local tables (Lead, Contact, Account).
     */
    public function getSalesforceRecord(string $recordId): ?array
    {
        // 1. Check in salesforce_leads
        if (Schema::hasTable('salesforce_leads')) {
            $lead = SalesforceLead::with(['owner', 'primeOwner', 'salesforceOwner'])
                ->where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($lead) {
                return $this->formatLeadRecord($lead);
            }
        }

        // 2. Check in salesforce_contacts
        if (Schema::hasTable('salesforce_contacts')) {
            $contact = SalesforceContact::with(['owner', 'primeOwner', 'salesforceOwner', 'account'])
                ->where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($contact) {
                return $this->formatContactRecord($contact);
            }
        }

        // 3. Check in salesforce_accounts
        if (Schema::hasTable('salesforce_accounts')) {
            $account = SalesforceAccount::with(['owner', 'primeOwner'])
                ->where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($account) {
                return $this->formatAccountRecord($account);
            }
        }

        // 4. Fallback to mock table for historical compatibility if present
        if (Schema::hasTable('salesforce_mock_records')) {
            $mock = SalesforceMockRecord::find($recordId);
            if ($mock) {
                $data = $mock->toArray();
                $data['local_id'] = null;
                return $data;
            }
        }

        return null;
    }

    /**
     * Retrieves a Salesforce record by email from local tables.
     */
    public function getSalesforceRecordByEmail(string $email): ?array
    {
        $cleanEmail = trim($email);

        // 1. Check in salesforce_leads
        if (Schema::hasTable('salesforce_leads')) {
            $lead = SalesforceLead::with(['owner', 'primeOwner', 'salesforceOwner'])
                ->where('email', $cleanEmail)
                ->first();

            if ($lead) {
                return $this->formatLeadRecord($lead);
            }
        }

        // 2. Check in salesforce_contacts
        if (Schema::hasTable('salesforce_contacts')) {
            $contact = SalesforceContact::with(['owner', 'primeOwner', 'salesforceOwner', 'account'])
                ->where('email', $cleanEmail)
                ->first();

            if ($contact) {
                return $this->formatContactRecord($contact);
            }
        }

        // 3. Fallback to mock table
        if (Schema::hasTable('salesforce_mock_records')) {
            $mock = SalesforceMockRecord::where('email', $cleanEmail)->first();
            if ($mock) {
                $data = $mock->toArray();
                $data['local_id'] = null;
                return $data;
            }
        }

        return null;
    }

    /**
     * Format a SalesforceLead model to normalized record array.
     */
    public function formatLeadRecord(SalesforceLead $lead): array
    {
        $ownerName = $lead->owner_name ?: ($lead->salesforceOwner ? $lead->salesforceOwner->name : ($lead->owner ? $lead->owner->name : ($lead->primeOwner ? $lead->primeOwner->name : '')));
        $ownerEmail = $lead->owner_email ?: ($lead->salesforceOwner ? $lead->salesforceOwner->emp_email : ($lead->owner ? $lead->owner->email : ($lead->primeOwner ? $lead->primeOwner->emp_email : '')));

        return [
            'id' => $lead->salesforce_id,
            'local_id' => $lead->id,
            'object_type' => 'Lead',
            'first_name' => $lead->first_name ?: '',
            'last_name' => $lead->last_name ?: '',
            'name' => $lead->name ?: trim($lead->first_name . ' ' . $lead->last_name),
            'email' => $lead->email ?: '',
            'company' => $lead->company ?: '',
            'phone' => $lead->phone ?: $lead->mobile_phone,
            'owner_id' => $lead->owner_id ?: ($lead->prime_owner_id ?: ''),
            'salesforce_owner_id' => $lead->owner_id,
            'prime_owner_id' => $lead->prime_owner_id,
            'salesforce_sf_user_id' => $lead->salesforce_sf_user_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'custom_owner' => $lead->custom_owner ?: ($lead->Custom_Owner__c ?: ''),
            'Custom_Owner__c' => $lead->Custom_Owner__c ?: ($lead->custom_owner ?: ''),
            'owner_verification_status' => $lead->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $lead->last_owner_verified_at ? $lead->last_owner_verified_at->toIso8601String() : null,
            'opted_out' => false,
            'status' => $lead->status ?: 'New',
            'consent_status' => 'valid',
            'lawful_basis' => 'Legitimate Interest',
            'deal_category' => $lead->Deal_Category__c ?: ($lead->industry ?: 'General'),
            'Deal_Category__c' => $lead->Deal_Category__c,
            'city' => $lead->city ?: '',
            'region' => $lead->state ?: 'Global',
            'country' => $lead->country ?: '',
        ];
    }

    /**
     * Format a SalesforceContact model to normalized record array.
     */
    public function formatContactRecord(SalesforceContact $contact): array
    {
        $ownerName = $contact->owner_name ?: ($contact->salesforceOwner ? $contact->salesforceOwner->name : ($contact->owner ? $contact->owner->name : ($contact->primeOwner ? $contact->primeOwner->name : '')));
        $ownerEmail = $contact->owner_email ?: ($contact->salesforceOwner ? $contact->salesforceOwner->emp_email : ($contact->owner ? $contact->owner->email : ($contact->primeOwner ? $contact->primeOwner->emp_email : '')));
        $company = $contact->account ? $contact->account->name : '';

        return [
            'id' => $contact->salesforce_id,
            'local_id' => $contact->id,
            'object_type' => 'Contact',
            'first_name' => $contact->first_name ?: '',
            'last_name' => $contact->last_name ?: '',
            'name' => $contact->name ?: trim($contact->first_name . ' ' . $contact->last_name),
            'email' => $contact->email ?: '',
            'company' => $company,
            'phone' => $contact->phone ?: $contact->mobile_phone,
            'owner_id' => $contact->owner_id ?: ($contact->prime_owner_id ?: ''),
            'salesforce_owner_id' => $contact->owner_id,
            'prime_owner_id' => $contact->prime_owner_id,
            'salesforce_sf_user_id' => $contact->salesforce_sf_user_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'custom_owner' => $contact->Custom_Owner__c ?: '',
            'Custom_Owner__c' => $contact->Custom_Owner__c ?: '',
            'owner_verification_status' => $contact->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $contact->last_owner_verified_at ? $contact->last_owner_verified_at->toIso8601String() : null,
            'opted_out' => false,
            'status' => 'Active',
            'consent_status' => 'valid',
            'lawful_basis' => 'Consent',
            'deal_category' => $contact->Deal_Category__c ?: ($contact->department ?: 'General'),
            'Deal_Category__c' => $contact->Deal_Category__c ?: '',
            'city' => $contact->mailing_city ?: '',
            'region' => $contact->Region_Acc__c ?: ($contact->mailing_state ?: 'Global'),
            'Region_Acc__c' => $contact->Region_Acc__c ?: '',
            'Region__c' => $contact->Region_Acc__c ?: '',
            'country' => $contact->mailing_country ?: '',
            'MailingCountry' => $contact->mailing_country ?: '',
            'Country_Custom__c' => $contact->mailing_country ?: '',
        ];
    }

    /**
     * Format a SalesforceAccount model to normalized record array.
     */
    public function formatAccountRecord(SalesforceAccount $account): array
    {
        $ownerName = $account->owner_name ?: ($account->owner ? $account->owner->name : ($account->primeOwner ? $account->primeOwner->name : ''));
        $ownerEmail = $account->owner_email ?: ($account->owner ? $account->owner->email : ($account->primeOwner ? $account->primeOwner->emp_email : ''));

        return [
            'id' => $account->salesforce_id,
            'local_id' => $account->id,
            'object_type' => 'Account',
            'first_name' => '',
            'last_name' => '',
            'name' => $account->name ?: '',
            'email' => '',
            'company' => $account->name ?: '',
            'phone' => $account->phone ?: '',
            'owner_id' => $account->owner_id ?: ($account->prime_owner_id ?: ''),
            'salesforce_owner_id' => $account->owner_id,
            'prime_owner_id' => $account->prime_owner_id,
            'owner_name' => $ownerName,
            'owner_email' => $ownerEmail,
            'owner_verification_status' => $account->owner_verification_status ?: 'verified',
            'last_owner_verified_at' => $account->last_owner_verified_at ? $account->last_owner_verified_at->toIso8601String() : null,
            'opted_out' => false,
            'status' => $account->type ?: 'Active',
            'consent_status' => 'valid',
            'lawful_basis' => 'Legitimate Interest',
            'deal_category' => $account->industry ?: 'General',
            'region' => $account->billing_state ?: 'Global',
            'country' => $account->billing_country ?: '',
        ];
    }

    /**
     * Validates recipient eligibility at recipient ID level.
     * Returns [$isApproved, $decisionReason, $recordDetails]
     */
    public function checkRecipientEligibility(string $recordId, string $appUsername): array
    {
        $record = $this->getSalesforceRecord($recordId);
        if (!$record) {
            return [false, 'INVALID_EMAIL', null];
        }

        return $this->evaluateRecordRules($record, $appUsername);
    }

    /**
     * Validates recipient eligibility at email address level.
     * Returns [$isApproved, $decisionReason, $recordDetails]
     */
    public function checkRecipientEligibilityByEmail(string $email, string $appUsername): array
    {
        $record = $this->getSalesforceRecordByEmail($email);
        if (!$record) {
            return [false, 'INVALID_EMAIL', null];
        }

        return $this->evaluateRecordRules($record, $appUsername);
    }

    /**
     * Evaluates compliance and ownership rules against a record.
     */
    protected function evaluateRecordRules(array $record, string $appUsername): array
    {
        $email = $record['email'] ?? '';

        // 1. Ownership validation
        $currentUser = User::where('username', $appUsername)->orWhere('email', $appUsername)->first();
        if (!$currentUser) {
            return [false, 'DIFFERENT_OWNER', $record];
        }

        $ownerService = app(\App\Services\SalesforceOwnerService::class);
        if (!$ownerService->isRecordOwnedByUser($record, $currentUser)) {
            return [false, 'DIFFERENT_OWNER', $record];
        }

        // 2. Email Opt-Out check
        if (!empty($record['opted_out'])) {
            return [false, 'EMAIL_OPT_OUT', $record];
        }

        // 3. Application-level global suppression check (Normalized & Case-Insensitive)
        if ($email && GlobalSuppression::isSuppressed($email)) {
            return [false, 'GLOBAL_SUPPRESSION', $record];
        }

        // 4. Status Check (Inactive/Disqualified leads or contacts)
        if (in_array($record['status'], ['Inactive', 'Disqualified', 'Unqualified', 'Lost'])) {
            return [false, 'INACTIVE_RECORD', $record];
        }

        // 5. Consent and GDPR Compliance Validation
        if (($record['consent_status'] ?? 'valid') !== 'valid') {
            return [false, 'MISSING_CONSENT', $record];
        }

        // All checks passed
        return [true, null, $record];
    }

    /**
     * Updates a local Salesforce record (Lead, Contact, Account, or Mock record).
     */
    public function updateSalesforceRecord(string $recordId, array $updates): ?array
    {
        // 1. Mock record
        if (Schema::hasTable('salesforce_mock_records')) {
            $mock = SalesforceMockRecord::find($recordId);
            if ($mock) {
                $mock->update($updates);
            }
        }

        // 2. Lead
        if (Schema::hasTable('salesforce_leads')) {
            $lead = SalesforceLead::where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($lead) {
                if (isset($updates['owner_id']) && $lead->owner_id !== $updates['owner_id']) {
                    $updates['previous_owner_id'] = $lead->owner_id;
                    $updates['owner_verification_status'] = 'changed';
                    $updates['last_owner_verified_at'] = Carbon::now();

                    // Resolve owner info if possible
                    if (Schema::hasTable('salesforce_users')) {
                        $sfUser = SalesforceUser::where('salesforce_id', $updates['owner_id'])
                            ->orWhere('username', $updates['owner_id'])
                            ->first();
                        if ($sfUser) {
                            $updates['owner_name'] = $sfUser->name;
                            $updates['owner_email'] = $sfUser->email;
                        }
                    }
                }
                $lead->update($updates);
            }
        }

        // 3. Contact
        if (Schema::hasTable('salesforce_contacts')) {
            $contact = SalesforceContact::where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($contact) {
                if (isset($updates['owner_id']) && $contact->owner_id !== $updates['owner_id']) {
                    $updates['previous_owner_id'] = $contact->owner_id;
                    $updates['owner_verification_status'] = 'changed';
                    $updates['last_owner_verified_at'] = Carbon::now();

                    if (Schema::hasTable('salesforce_users')) {
                        $sfUser = SalesforceUser::where('salesforce_id', $updates['owner_id'])
                            ->orWhere('username', $updates['owner_id'])
                            ->first();
                        if ($sfUser) {
                            $updates['owner_name'] = $sfUser->name;
                            $updates['owner_email'] = $sfUser->email;
                        }
                    }
                }
                $contact->update($updates);
            }
        }

        // 4. Account
        if (Schema::hasTable('salesforce_accounts')) {
            $account = SalesforceAccount::where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($account) {
                if (isset($updates['owner_id']) && $account->owner_id !== $updates['owner_id']) {
                    $updates['previous_owner_id'] = $account->owner_id;
                    $updates['owner_verification_status'] = 'changed';
                    $updates['last_owner_verified_at'] = Carbon::now();
                }
                $account->update($updates);
            }
        }

        return $this->getSalesforceRecord($recordId);
    }

    /**
     * Invalidate cache if required.
     */
    public function invalidateCache(string $recordId): void
    {
        SalesforceCache::where('record_id', $recordId)->delete();
    }

    /**
     * Clear all cache.
     */
    public function clearAllCache(): void
    {
        SalesforceCache::truncate();
    }
}
