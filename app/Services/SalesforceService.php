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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class SalesforceService
{
    /**
     * Consumer/placeholder email domains excluded from corporate domain CRM inference.
     */
    protected const FREE_EMAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.in', 'yahoo.co.uk',
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com',
        'aol.com', 'protonmail.com', 'proton.me', 'zoho.com', 'yandex.com',
        'mail.com', 'gmx.com', 'example.com', 'example.org', 'example.net', 'test.com',
    ];

    /**
     * ISO country-code top-level domain mapping for unambiguous geolocation fallback.
     */
    protected const CCTLD_COUNTRY_MAP = [
        'ae' => 'United Arab Emirates',
        'ar' => 'Argentina',
        'at' => 'Austria',
        'au' => 'Australia',
        'be' => 'Belgium',
        'bg' => 'Bulgaria',
        'br' => 'Brazil',
        'ca' => 'Canada',
        'ch' => 'Switzerland',
        'cl' => 'Chile',
        'cn' => 'China',
        'cz' => 'Czechia',
        'de' => 'Germany',
        'dk' => 'Denmark',
        'eg' => 'Egypt',
        'es' => 'Spain',
        'fr' => 'France',
        'gb' => 'United Kingdom',
        'gr' => 'Greece',
        'hk' => 'Hong Kong',
        'id' => 'Indonesia',
        'ie' => 'Ireland',
        'in' => 'India',
        'it' => 'Italy',
        'jp' => 'Japan',
        'ke' => 'Kenya',
        'kr' => 'South Korea',
        'la' => 'Laos',
        'mx' => 'Mexico',
        'my' => 'Malaysia',
        'ng' => 'Nigeria',
        'nl' => 'Netherlands',
        'no' => 'Norway',
        'nz' => 'New Zealand',
        'ph' => 'Philippines',
        'pk' => 'Pakistan',
        'pl' => 'Poland',
        'pt' => 'Portugal',
        'qa' => 'Qatar',
        'ro' => 'Romania',
        'ru' => 'Russia',
        'sa' => 'Saudi Arabia',
        'se' => 'Sweden',
        'sg' => 'Singapore',
        'th' => 'Thailand',
        'tr' => 'Turkey',
        'tw' => 'Taiwan',
        'ua' => 'Ukraine',
        'ug' => 'Uganda',
        'uk' => 'United Kingdom',
        'vn' => 'Viet Nam',
        'ye' => 'Yemen',
        'za' => 'South Africa',
        'zw' => 'Zimbabwe',
    ];

    /**
     * Extract normalized lowercase domain part from an email address.
     */
    public function extractEmailDomain(?string $email): ?string
    {
        $clean = strtolower(trim((string) $email));
        $atPos = strrpos($clean, '@');
        if ($atPos === false) {
            return null;
        }

        $domain = trim(substr($clean, $atPos + 1));
        if ($domain === '' || !str_contains($domain, '.')) {
            return null;
        }

        return $domain;
    }

    /**
     * Determine whether a domain is a non-free corporate domain suitable for CRM matching.
     */
    public function isCorporateEmailDomain(?string $domain): bool
    {
        $clean = strtolower(trim((string) $domain));
        if ($clean === '' || !str_contains($clean, '.')) {
            return false;
        }

        return !in_array($clean, self::FREE_EMAIL_DOMAINS, true);
    }

    /**
     * Infer country (and optional CRM region/city) from corporate CRM domain, ccTLD, or MX IP GeoIP.
     */
    public function inferLocationFromEmailDomain(?string $email, bool $checkCrm = true, bool $checkNetwork = true): ?array
    {
        $domain = $this->extractEmailDomain($email);
        if (!$domain) {
            return null;
        }

        if ($checkCrm && $this->isCorporateEmailDomain($domain)) {
            $likePattern = '%@' . $domain;
            if (Schema::hasTable('salesforce_contacts')) {
                $contact = SalesforceContact::whereNotNull('mailing_country')
                    ->where('mailing_country', '!=', '')
                    ->whereRaw('LOWER(email) LIKE ?', [$likePattern])
                    ->first(['mailing_country', 'mailing_state', 'mailing_city']);
                if ($contact) {
                    return [
                        'country' => trim((string) $contact->mailing_country),
                        'region' => trim((string) ($contact->mailing_state ?? '')),
                        'city' => trim((string) ($contact->mailing_city ?? '')),
                    ];
                }
            }

            if (Schema::hasTable('salesforce_leads')) {
                $lead = SalesforceLead::whereNotNull('country')
                    ->where('country', '!=', '')
                    ->whereRaw('LOWER(email) LIKE ?', [$likePattern])
                    ->first(['country', 'state', 'city']);
                if ($lead) {
                    return [
                        'country' => trim((string) $lead->country),
                        'region' => trim((string) ($lead->state ?? '')),
                        'city' => trim((string) ($lead->city ?? '')),
                    ];
                }
            }
        }

        $lastDot = strrpos($domain, '.');
        $tld = $lastDot !== false ? substr($domain, $lastDot + 1) : '';
        if ($tld !== '' && isset(self::CCTLD_COUNTRY_MAP[$tld])) {
            return [
                'country' => self::CCTLD_COUNTRY_MAP[$tld],
                'region' => '',
                'city' => '',
            ];
        }

        if ($this->isCorporateEmailDomain($domain)) {
            return $this->resolveCorporateDomainNetworkLocation($domain, $checkNetwork);
        }

        return null;
    }

    /**
     * Resolve geolocation for a public non-reserved IP address (cached).
     */
    public function geolocateIpAddress(?string $ip): ?array
    {
        $cleanIp = trim((string) $ip);
        if ($cleanIp === '' || !filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        $cacheKey = 'geo_ip_v1:' . $cleanIp;
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            return is_array($cached) ? $cached : null;
        }

        if (app()->environment('testing') && !config('services.geoip.enable_in_testing', false)) {
            return null;
        }

        try {
            $response = Http::timeout(2)->get("http://ip-api.com/json/{$cleanIp}?fields=status,country,regionName,city");
            if ($response->successful()) {
                $data = $response->json();
                if (($data['status'] ?? '') === 'success' && !empty(trim((string) ($data['country'] ?? '')))) {
                    $geo = [
                        'country' => trim((string) $data['country']),
                        'region' => trim((string) ($data['regionName'] ?? '')),
                        'city' => trim((string) ($data['city'] ?? '')),
                    ];
                    Cache::put($cacheKey, $geo, 604800);
                    return $geo;
                }
            }
        } catch (\Throwable) {
            // Silently ignore IP GeoIP failures
        }

        Cache::put($cacheKey, 'miss', 600);
        return null;
    }

    /**
     * Resolve geolocation for a non-free corporate domain using its primary MX / host IP (cached).
     */
    protected function resolveCorporateDomainNetworkLocation(string $domain, bool $checkNetwork = true): ?array
    {
        $cacheKey = 'geo_domain_mx_v1:' . strtolower($domain);
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            return is_array($cached) ? $cached : null;
        }

        if (!$checkNetwork || (app()->environment('testing') && !config('services.geoip.enable_in_testing', false))) {
            return null;
        }

        $targetIp = null;
        try {
            $mxRecords = @dns_get_record($domain, DNS_MX);
            if (is_array($mxRecords) && !empty($mxRecords)) {
                usort($mxRecords, fn ($a, $b) => ((int) ($a['pri'] ?? 0)) <=> ((int) ($b['pri'] ?? 0)));
                foreach ($mxRecords as $mx) {
                    $host = trim((string) ($mx['target'] ?? ''));
                    if ($host === '') {
                        continue;
                    }
                    $resolved = @gethostbyname($host);
                    if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        $targetIp = $resolved;
                        break;
                    }
                }
            }

            if (!$targetIp) {
                $resolved = @gethostbyname($domain);
                if ($resolved !== $domain && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    $targetIp = $resolved;
                }
            }

            if ($targetIp) {
                $geo = $this->geolocateIpAddress($targetIp);
                if ($geo) {
                    Cache::put($cacheKey, $geo, 604800);
                    return $geo;
                }
            }
        } catch (\Throwable) {
            // Silently ignore network/DNS lookup failures
        }

        Cache::put($cacheKey, 'miss', 600);
        return null;
    }

    /**
     * Resolve default dispatch country from configured reporting display timezone.
     */
    public function resolveDefaultDispatchCountry(): string
    {
        $tz = trim((string) config('reporting.display_timezone', 'Asia/Kolkata'));
        $map = [
            'Asia/Kolkata' => 'India',
            'Asia/Calcutta' => 'India',
            'America/New_York' => 'United States',
            'America/Chicago' => 'United States',
            'America/Denver' => 'United States',
            'America/Los_Angeles' => 'United States',
            'America/Toronto' => 'Canada',
            'Europe/London' => 'United Kingdom',
            'Europe/Berlin' => 'Germany',
            'Europe/Paris' => 'France',
            'Asia/Dubai' => 'United Arab Emirates',
            'Asia/Singapore' => 'Singapore',
            'Asia/Tokyo' => 'Japan',
            'Australia/Sydney' => 'Australia',
            'Australia/Melbourne' => 'Australia',
        ];

        return $map[$tz] ?? 'India';
    }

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
        $cacheKey = "local_crm_{$normalizedType}_picklists_metadata_v5";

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
        $dbContactRegions = array_merge(
            $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'Region_Acc__c'),
            $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'mailing_state')
        );
        $dbLeadRegions = $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'state');
        $standardRegions = array_values(array_unique(array_filter(array_map(
            'trim',
            array_merge($standardRegions, $dbContactRegions, $dbLeadRegions)
        ))));
        sort($standardRegions);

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

        $leadCats = $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'Deal_Category__c');
        $contactCats = $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'Deal_Category__c');
        $dbCats = [];
        foreach (array_merge($leadCats, $contactCats) as $dc) {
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
        $contactCountries = $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'mailing_country');
        $leadCountries = $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'country');
        $standardCountries = array_values(array_unique(array_filter(array_map(
            'trim',
            array_merge($standardCountries, $contactCountries, $leadCountries)
        ))));
        sort($standardCountries);

        $countryValues = array_map(fn ($cty) => [
            'label' => $cty,
            'value' => $cty,
            'code' => $cty,
            'defaultValue' => false,
            'validFor' => null,
        ], $standardCountries);

        // 4. Buyer & Seller Names (CRM Owner / Custom Owner names)
        $rawOwners = $normalizedType === 'contact'
            ? array_merge(
                $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'owner_name'),
                $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'Custom_Owner__c')
            )
            : array_merge(
                $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'owner_name'),
                $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'Custom_Owner__c'),
                $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'custom_owner')
            );

        $ownerMap = [];
        foreach ($rawOwners as $owner) {
            $trimmed = trim((string) $owner);
            if ($trimmed === '') {
                continue;
            }
            $key = strtolower($trimmed);
            if (!isset($ownerMap[$key])) {
                $ownerMap[$key] = $trimmed;
            }
        }
        $uniqueOwners = array_values($ownerMap);
        natcasesort($uniqueOwners);
        $uniqueOwners = array_values($uniqueOwners);

        $ownerValues = array_map(fn ($owner) => [
            'label' => $owner,
            'value' => $owner,
            'defaultValue' => false,
            'validFor' => null,
        ], $uniqueOwners);

        // 5. Lead Types (Supplier plus any distinct local lead_type values, excluding Buyer/Seller/Test)
        $excludedLeadTypes = ['buyer', 'seller', 'test'];
        $leadTypeMap = [
            'supplier' => 'Supplier',
        ];
        $dbLeadTypes = $normalizedType === 'contact'
            ? $this->distinctColumnValues(SalesforceContact::class, 'salesforce_contacts', 'lead_type')
            : $this->distinctColumnValues(SalesforceLead::class, 'salesforce_leads', 'lead_type');

        $extraLeadTypes = [];
        foreach ($dbLeadTypes as $lt) {
            foreach (explode(';', (string) $lt) as $part) {
                $trimmed = trim($part);
                if ($trimmed === '') {
                    continue;
                }
                $key = strtolower($trimmed);
                if (in_array($key, $excludedLeadTypes, true)) {
                    continue;
                }
                if (!isset($leadTypeMap[$key])) {
                    $leadTypeMap[$key] = $trimmed;
                    $extraLeadTypes[] = $trimmed;
                }
            }
        }
        natcasesort($extraLeadTypes);
        $orderedLeadTypes = array_values(array_merge(['Supplier'], $extraLeadTypes));
        $leadTypeValues = array_map(fn ($lt) => [
            'label' => $lt,
            'value' => $lt,
            'defaultValue' => false,
            'validFor' => null,
        ], $orderedLeadTypes);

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
                    'OwnerName' => [
                        'key' => 'buyer_seller_name',
                        'name' => 'OwnerName',
                        'label' => 'Buyer & Seller Name',
                        'type' => 'picklist',
                        'values' => $ownerValues,
                    ],
                    'Lead_Type__c' => [
                        'key' => 'lead_type',
                        'name' => 'Lead_Type__c',
                        'label' => 'Lead Type',
                        'type' => 'picklist',
                        'values' => $leadTypeValues,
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
                    'OwnerName' => [
                        'key' => 'buyer_seller_name',
                        'name' => 'OwnerName',
                        'label' => 'Buyer & Seller Name',
                        'type' => 'picklist',
                        'values' => $ownerValues,
                    ],
                    'Lead_Type__c' => [
                        'key' => 'lead_type',
                        'name' => 'Lead_Type__c',
                        'label' => 'Lead Type',
                        'type' => 'picklist',
                        'values' => $leadTypeValues,
                    ],
                ],
            ];

        Cache::put($cacheKey, $result, 3600);

        return $result;
    }

    /**
     * Safely pluck distinct non-empty values for a picklist column if its table exists.
     */
    protected function distinctColumnValues(string $modelClass, string $table, string $column): array
    {
        if (!Schema::hasTable($table)) {
            return [];
        }

        try {
            return $modelClass::whereNotNull($column)
                ->where($column, '!=', '')
                ->distinct()
                ->pluck($column)
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Retrieves a Salesforce record from local tables (Lead, Contact, Account).
     */
    public function getSalesforceRecord(string $recordId): ?array
    {
        // 1. Check in salesforce_leads
        if (Schema::hasTable('salesforce_leads')) {
            $lead = SalesforceLead::with(SalesforceLead::safeRelations())
                ->where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($lead) {
                return $this->formatLeadRecord($lead);
            }
        }

        // 2. Check in salesforce_contacts
        if (Schema::hasTable('salesforce_contacts')) {
            $contact = SalesforceContact::with(SalesforceContact::safeRelations())
                ->where('salesforce_id', $recordId)
                ->orWhere('id', is_numeric($recordId) ? (int)$recordId : -1)
                ->first();

            if ($contact) {
                return $this->formatContactRecord($contact);
            }
        }

        // 3. Check in salesforce_accounts
        if (Schema::hasTable('salesforce_accounts')) {
            $account = SalesforceAccount::with(SalesforceAccount::safeRelations())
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
            $lead = SalesforceLead::with(SalesforceLead::safeRelations())
                ->whereRaw('LOWER(email) = ?', [strtolower($cleanEmail)])
                ->first();

            if ($lead) {
                return $this->formatLeadRecord($lead);
            }
        }

        // 2. Check in salesforce_contacts
        if (Schema::hasTable('salesforce_contacts')) {
            $contact = SalesforceContact::with(SalesforceContact::safeRelations())
                ->whereRaw('LOWER(email) = ?', [strtolower($cleanEmail)])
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
     * Resolve lead type (e.g., Buyer, Seller) from column or raw Salesforce payload.
     */
    public function resolveLeadType(SalesforceLead|SalesforceContact $record): string
    {
        $raw = is_array($record->raw_data) ? $record->raw_data : [];
        $value = $record->lead_type ?: ($raw['Lead_Type__c'] ?? ($raw['lead_type'] ?? ''));

        return trim((string) $value);
    }

    /**
     * Format a SalesforceLead model to normalized record array.
     */
    public function formatLeadRecord(SalesforceLead $lead): array
    {
        $ownerName = $lead->owner_name ?: ($lead->salesforceOwner ? $lead->salesforceOwner->name : ($lead->owner ? $lead->owner->name : ($lead->primeOwner ? $lead->primeOwner->name : '')));
        $ownerEmail = $lead->owner_email ?: ($lead->salesforceOwner ? $lead->salesforceOwner->emp_email : ($lead->owner ? $lead->owner->email : ($lead->primeOwner ? $lead->primeOwner->emp_email : '')));
        $leadType = $this->resolveLeadType($lead);

        return [
            'id' => $lead->salesforce_id ?: (string) $lead->id,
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
            'lead_type' => $leadType,
            'Lead_Type__c' => $leadType,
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
        $company = (Schema::hasTable('salesforce_accounts') && $contact->account) ? $contact->account->name : '';
        $leadType = $this->resolveLeadType($contact);

        return [
            'id' => $contact->salesforce_id ?: (string) $contact->id,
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
            'lead_type' => $leadType,
            'Lead_Type__c' => $leadType,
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
        $email = trim((string) ($record['email'] ?? ''));
        $isDatabaseCrmRecord = in_array($record['object_type'] ?? '', ['Lead', 'Contact'], true) && !empty($record['local_id']);

        // 1. Ownership validation (Database SalesforceLead and SalesforceContact records are accessible to all authorized users)
        if (!$isDatabaseCrmRecord) {
            $currentUser = User::where('username', $appUsername)->orWhere('email', $appUsername)->first();
            if (!$currentUser) {
                return [false, 'DIFFERENT_OWNER', $record];
            }

            $ownerService = app(\App\Services\SalesforceOwnerService::class);
            if (!$ownerService->isRecordOwnedByUser($record, $currentUser)) {
                return [false, 'DIFFERENT_OWNER', $record];
            }
        }

        if ($isDatabaseCrmRecord && (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            return [false, 'INVALID_EMAIL', $record];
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
