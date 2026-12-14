@extends('layouts.app')

@section('extra_head')

<!-- Quill Rich Text Editor CSS -->
<link href="https://cdn.jsdelivr.net/npm/quill@2.0.0-rc.5/dist/quill.snow.css" rel="stylesheet" />
<style>
    .recipient-list-box {
        max-height: 240px;
        overflow-y: auto;
        border: 1px solid var(--border-color);
        border-radius: var(--radius-input);
        background-color: #ffffff;
    }

    /* Quill custom font family dropdown labels */
    .ql-snow .ql-picker.ql-font .ql-picker-label::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item::before {
        content: 'Default' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="abadi"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="abadi"]::before {
        content: 'Abadi' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="inter"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="inter"]::before {
        content: 'Inter' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="arial"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="arial"]::before {
        content: 'Arial' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="courier-new"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="courier-new"]::before {
        content: 'Courier New' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="georgia"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="georgia"]::before {
        content: 'Georgia' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="tahoma"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="tahoma"]::before {
        content: 'Tahoma' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="times-new-roman"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="times-new-roman"]::before {
        content: 'Times New Roman' !important;
    }

    .ql-snow .ql-picker.ql-font .ql-picker-label[data-value="verdana"]::before,
    .ql-snow .ql-picker.ql-font .ql-picker-item[data-value="verdana"]::before {
        content: 'Verdana' !important;
    }

    /* Quill custom font size dropdown labels */
    .ql-snow .ql-picker.ql-size .ql-picker-label::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item::before {
        content: '14px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="10px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="10px"]::before {
        content: '10px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="12px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="12px"]::before {
        content: '12px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="14px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="14px"]::before {
        content: '14px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="16px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="16px"]::before {
        content: '16px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="18px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="18px"]::before {
        content: '18px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="20px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="20px"]::before {
        content: '20px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="24px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="24px"]::before {
        content: '24px' !important;
    }

    .ql-snow .ql-picker.ql-size .ql-picker-label[data-value="32px"]::before,
    .ql-snow .ql-picker.ql-size .ql-picker-item[data-value="32px"]::before {
        content: '32px' !important;
    }

    .ql-toolbar.ql-snow {
        border: 1px solid var(--border-color) !important;
        border-top-left-radius: var(--radius-input);
        border-top-right-radius: var(--radius-input);
        background-color: #fafafa;
    }

    .ql-container.ql-snow {
        border: 1px solid var(--border-color) !important;
        border-top: none !important;
        border-bottom-left-radius: var(--radius-input);
        border-bottom-right-radius: var(--radius-input);
        background-color: #ffffff;
        font-family: inherit;
    }

    #editor-container {
        height: 250px;
    }

    #editor-container .ql-editor.ql-blank::before {
        white-space: pre-wrap;
        font-style: normal;
        color: #9ca3af;
    }

    .attachment-tag {
        background-color: #f4f4f5;
        border: 1px solid var(--border-color);
        padding: 0.35rem 0.65rem;
        border-radius: 6px;
        font-size: 0.775rem;
        font-weight: 500;
        color: #27272a;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        transition: all 0.15s ease;
    }

    .attachment-tag:hover {
        background-color: #e4e4e7;
    }

    .btn-xs {
        padding: 0.2rem 0.5rem;
        font-size: 0.725rem;
        line-height: 1.25;
        border-radius: 4px;
    }

    .segmented-control {
        background: #f4f4f5;
        padding: 3px;
        border-radius: 8px;
        display: inline-flex;
        gap: 3px;
        border: 1px solid var(--border-color);
    }

    .segmented-control .nav-link {
        border-radius: 6px;
        padding: 0.35rem 0.85rem;
        font-size: 0.8125rem;
        font-weight: 500;
        color: #71717a;
        transition: all 0.15s ease;
        border: 1px solid transparent;
    }

    .segmented-control .nav-link.active {
        background: #ffffff;
        color: #4338ca;
        box-shadow: 0 1px 3px rgba(99, 102, 241, 0.1);
        border: 1px solid rgba(199, 210, 254, 0.7);
        font-weight: 600;
    }
</style>
@endsection

@php
$isPasteMode = ($mode ?? request('mode', '')) === 'paste' || request()->routeIs('campaign_bulk_view');
$currentComposeUser = Auth::user() ?: \App\Models\User::find(session('user_id'));
$canComposeBulk = $currentComposeUser && $currentComposeUser->can('bulk-mail.create');
$canSendBulk = $currentComposeUser && $currentComposeUser->can('bulk-mail.send');
$canCreateCampaignMode = $currentComposeUser && $currentComposeUser->can('campaign.create');
$canValidateCurrentMode = $isPasteMode ? $canComposeBulk : $canCreateCampaignMode;
$canSendCurrentMode = $isPasteMode ? $canSendBulk : $canCreateCampaignMode;
$canManageTemplates = $currentComposeUser && $currentComposeUser->can('templates.manage');
$canManageSignatures = $currentComposeUser && $currentComposeUser->can('signatures.manage');
$isAdminUser = $currentComposeUser && $currentComposeUser->isAdminRole();
@endphp

@section('page_title', $isPasteMode ? 'Bulk Email (Raw List)' : 'Compose Bulk Campaign')

@section('content')
<div class="row g-4">
    <!-- Salesforce Recipient Selection & Paste (Top) -->
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="mb-0 fw-semibold text-zinc-900">
                        <i
                            class="bi {{ $isPasteMode ? 'bi-envelope-at text-indigo-600' : 'bi-people text-indigo-600' }} me-1.5"></i>
                        {{ $isPasteMode ? 'Bulk Email Recipients (Paste List or Upload CSV)' : 'Configure Recipients' }}
                    </h6>
                    <small class="text-zinc-500" style="font-size: 0.76rem;">
                        {{ $isPasteMode ? 'Upload a CSV file or paste email addresses directly. Suppression and
                        duplicate checks will be verified automatically.' : 'Select CRM contacts or paste a custom list.
                        Compliance and consent checks are applied automatically.' }}
                    </small>
                </div>
                <span class="badge bg-primary-soft text-indigo-700 fw-semibold px-2.5 py-1" id="selected-count">{{
                    $isPasteMode ? '0 Emails Detected' : '0 Selected' }}</span>
            </div>
            <div class="card-body">
                <!-- Segmented Control Tabs -->
                <div class="mb-3">
                    <!-- <ul class="nav segmented-control" id="recipients-tab" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link {{ $isPasteMode ? '' : 'active' }}" id="crm-tab"
                                data-bs-toggle="pill" data-bs-target="#crm-pane" type="button" role="tab"
                                onclick="switchRecipientMethod('crm')">CRM Directory</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link {{ $isPasteMode ? 'active' : '' }}" id="paste-tab"
                                data-bs-toggle="pill" data-bs-target="#paste-pane" type="button" role="tab"
                                onclick="switchRecipientMethod('paste')">Paste Raw List</button>
                        </li>
                    </ul> -->
                </div>

                <div class="tab-content" id="recipients-tab-content">
                    @if(!$isPasteMode && $canCreateCampaignMode)
                    <!-- Tab 1: CRM Checklist -->
                    <div class="tab-pane fade show active" id="crm-pane" role="tabpanel">

                        <!-- Filters Box -->
                        <div class="p-3 bg-zinc-50 rounded-3 mb-3"
                            style="background-color: #fafafa; border: 1px solid var(--border-color); border-radius: var(--radius-card);">
                            <div class="row g-3">
                                <!-- Type Radio Pill Filter -->
                                <div class="col-12 d-flex align-items-center gap-2 flex-wrap pb-2 border-bottom">
                                    <span class="form-label mb-0 text-zinc-500">Object Type:</span>
                                    <div class="btn-group btn-group-sm" role="group">
                                        <input type="radio" class="btn-check" name="crm-type-filter" id="crm-filter-all"
                                            value="all" checked onchange="filterRecipientsType('all')">
                                        <label class="btn btn-outline-secondary btn-xs fw-medium"
                                            for="crm-filter-all">All CRM Records</label>

                                        <input type="radio" class="btn-check" name="crm-type-filter"
                                            id="crm-filter-lead" value="Lead" onchange="filterRecipientsType('Lead')">
                                        <label class="btn btn-outline-secondary btn-xs fw-medium"
                                            for="crm-filter-lead"><i class="bi bi-person me-1"></i>Leads</label>

                                        <input type="radio" class="btn-check" name="crm-type-filter"
                                            id="crm-filter-contact" value="Contact"
                                            onchange="filterRecipientsType('Contact')">
                                        <label class="btn btn-outline-secondary btn-xs fw-medium"
                                            for="crm-filter-contact"><i
                                                class="bi bi-person-lines-fill me-1"></i>Contacts</label>

                                        <!-- <input type="radio" class="btn-check" name="crm-type-filter"
                                            id="crm-filter-account" value="Account"
                                            onchange="filterRecipientsType('Account')">
                                        <label class="btn btn-outline-secondary btn-xs fw-medium"
                                            for="crm-filter-account"><i class="bi bi-building me-1"></i>Accounts</label> -->
                                    </div>
                                </div>

                                <!-- 3 Multiselect Picklists (Buyer & Seller Name, Lead Type, Country) -->
                                <div class="col-12">
                                    <div class="row g-2">
                                        @php
                                        $mergeUniqueValues = function (array ...$lists): array {
                                            $map = [];
                                            foreach ($lists as $list) {
                                                foreach ($list as $item) {
                                                    $val = is_array($item) ? ($item['value'] ?? '') : $item;
                                                    $trimmed = trim((string) $val);
                                                    if ($trimmed === '') {
                                                        continue;
                                                    }
                                                    $key = strtolower($trimmed);
                                                    if (!isset($map[$key])) {
                                                        $map[$key] = is_array($item) ? $item : ['label' => $trimmed, 'value' => $trimmed];
                                                    }
                                                }
                                            }
                                            $vals = array_values($map);
                                            usort($vals, fn ($a, $b) => strnatcasecmp((string) ($a['label'] ?? $a['value'] ?? ''), (string) ($b['label'] ?? $b['value'] ?? '')));
                                            return $vals;
                                        };

                                        $buyerSellerPicklists = $mergeUniqueValues(
                                            $contactPicklists['OwnerName']['values'] ?? [],
                                            $leadPicklists['OwnerName']['values'] ?? []
                                        );
                                        $excludedLeadTypes = ['buyer', 'seller', 'test'];
                                        $leadTypePicklists = array_values(array_filter(
                                            $mergeUniqueValues(
                                                [['label' => 'Supplier', 'value' => 'Supplier']],
                                                $contactPicklists['Lead_Type__c']['values'] ?? [],
                                                $leadPicklists['Lead_Type__c']['values'] ?? []
                                            ),
                                            fn ($opt) => !in_array(strtolower(trim((string) (is_array($opt) ? ($opt['value'] ?? '') : $opt))), $excludedLeadTypes, true)
                                        ));
                                        $countryPicklists = $mergeUniqueValues(
                                            $contactPicklists['MailingCountry']['values'] ?? [],
                                            $leadPicklists['Country_Custom__c']['values'] ?? []
                                        );
                                        @endphp

                                        <!-- Type Multiselect (Buyer / Seller) -->
                                        <div class="col-md-6">
                                            <label class="form-label mb-1">Type</label>
                                            <div class="dropdown w-100">
                                                <button
                                                    class="form-select text-start d-flex justify-content-between align-items-center w-100 py-1.5 px-3"
                                                    type="button" id="btn-filter-lead-type" data-bs-toggle="dropdown"
                                                    aria-expanded="false"
                                                    style="font-size: 0.8125rem; font-weight: 500;">
                                                    <span class="text-truncate" id="label-filter-lead-type">All Types</span>
                                                </button>
                                                <div class="dropdown-menu p-2 shadow-sm border w-100"
                                                    id="menu-filter-lead-type" aria-labelledby="btn-filter-lead-type"
                                                    style="max-height: 260px; overflow-y: auto;">
                                                    <div class="px-2 pb-2 border-bottom mb-1"
                                                        onclick="event.stopPropagation()"
                                                        onkeydown="event.stopPropagation()">
                                                        <input type="text" id="search-filter-lead-type"
                                                            class="form-control form-control-sm"
                                                            placeholder="Search type..." autocomplete="off"
                                                            oninput="filterDropdownMenuOptions(this, 'menu-filter-lead-type', '.filter-lead-type-item')"
                                                            onkeyup="filterDropdownMenuOptions(this, 'menu-filter-lead-type', '.filter-lead-type-item')"
                                                            onkeydown="event.stopPropagation()"
                                                            style="font-size: 0.78rem;">
                                                    </div>
                                                    <div class="lead-type-options-list">
                                                        @forelse($leadTypePicklists as $idx => $ltOpt)
                                                        @php
                                                        $ltVal = is_array($ltOpt) ? ($ltOpt['value'] ?? '') : $ltOpt;
                                                        $ltLabel = is_array($ltOpt) ? ($ltOpt['label'] ?? $ltVal) : $ltOpt;
                                                        @endphp
                                                        <div
                                                            class="form-check py-1 px-3 d-flex align-items-center gap-2 rounded-2 filter-lead-type-item">
                                                            <input class="form-check-input filter-lead-type-checkbox mt-0"
                                                                type="checkbox" value="{{ $ltVal }}"
                                                                data-label="{{ $ltLabel }}"
                                                                id="lead-type-{{ $idx }}" onchange="filterRecipients()">
                                                            <label class="form-check-label text-zinc-800"
                                                                for="lead-type-{{ $idx }}"
                                                                style="font-size: 0.8125rem; font-weight: 500; cursor: pointer;">{{ $ltLabel }}</label>
                                                        </div>
                                                        @empty
                                                        <div class="text-zinc-400 p-2 text-center empty-lead-type-msg"
                                                            style="font-size: 0.8125rem;">Loading lead types...</div>
                                                        @endforelse
                                                    </div>
                                                    <div class="text-zinc-400 p-2 text-center no-matching-options-msg d-none"
                                                        style="font-size: 0.8125rem; display: none !important;">No
                                                        matching options found</div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Country Multiselect (Country_Custom__c) -->
                                        <div class="col-md-6">
                                            <label class="form-label mb-1">Country</label>
                                            <div class="dropdown w-100">
                                                <button
                                                    class="form-select text-start d-flex justify-content-between align-items-center w-100 py-1.5 px-3"
                                                    type="button" id="btn-filter-country" data-bs-toggle="dropdown"
                                                    aria-expanded="false"
                                                    style="font-size: 0.8125rem; font-weight: 500;">
                                                    <span class="text-truncate" id="label-filter-country">All
                                                        Countries</span>
                                                </button>
                                                <div class="dropdown-menu p-2 shadow-sm border w-100"
                                                    id="menu-filter-country" aria-labelledby="btn-filter-country"
                                                    style="max-height: 260px; overflow-y: auto;">
                                                    <div class="px-2 pb-2 border-bottom mb-1"
                                                        onclick="event.stopPropagation()"
                                                        onkeydown="event.stopPropagation()">
                                                        <input type="text" id="search-filter-country"
                                                            class="form-control form-control-sm"
                                                            placeholder="Search countries..." autocomplete="off"
                                                            oninput="filterDropdownMenuOptions(this, 'menu-filter-country', '.filter-country-item')"
                                                            onkeyup="filterDropdownMenuOptions(this, 'menu-filter-country', '.filter-country-item')"
                                                            onkeydown="event.stopPropagation()"
                                                            style="font-size: 0.78rem;">
                                                    </div>
                                                    <div class="country-options-list">
                                                        @forelse($countryPicklists as $idx => $cty)
                                                        @php
                                                        $ctyVal = is_array($cty) ? ($cty['value'] ?? '') : $cty;
                                                        $ctyLabel = is_array($cty) ? ($cty['label'] ?? $ctyVal) : $cty;
                                                        $ctyCode = is_array($cty) ? ($cty['code'] ?? '') : '';
                                                        @endphp
                                                        <div
                                                            class="form-check py-1 px-3 d-flex align-items-center gap-2 rounded-2 filter-country-item">
                                                            <input class="form-check-input filter-country-checkbox mt-0"
                                                                type="checkbox" value="{{ $ctyVal }}"
                                                                data-label="{{ $ctyLabel }}" data-code="{{ $ctyCode }}"
                                                                id="cty-{{ $idx }}" onchange="filterRecipients()">
                                                            <label class="form-check-label text-zinc-800"
                                                                for="cty-{{ $idx }}"
                                                                style="font-size: 0.8125rem; font-weight: 500; cursor: pointer;">{{
                                                                $ctyLabel }}</label>
                                                        </div>
                                                        @empty
                                                        <div class="text-zinc-400 p-2 text-center empty-country-msg"
                                                            style="font-size: 0.8125rem;">Loading countries...</div>
                                                        @endforelse
                                                    </div>
                                                    <div class="text-zinc-400 p-2 text-center no-matching-options-msg d-none"
                                                        style="font-size: 0.8125rem; display: none !important;">No
                                                        matching options found</div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Search & Quick Selection Bar -->
                        <div class="row g-2 align-items-center mb-2">
                            <div class="col-md-8 col-sm-7">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white border-end-0 text-zinc-400"><i
                                            class="bi bi-search"></i></span>
                                    <input type="text" id="rec-search" class="form-control border-start-0 ps-0"
                                        placeholder="Search contacts by name or ID..." oninput="debouncedFilterRecipients()">
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-5 text-end">
                                <button type="button" class="btn btn-outline-secondary btn-xs"
                                    onclick="toggleSelectAll(true)"><i class="bi bi-check-all"></i> Select All</button>
                                <button type="button" class="btn btn-outline-secondary btn-xs"
                                    onclick="toggleSelectAll(false)"><i class="bi bi-x"></i> Clear</button>
                            </div>
                        </div>

                        <!-- Recipient Checklist -->
                        <div class="recipient-list-box mb-1">
                            <ul class="list-group list-group-flush" id="recipient-list">
                                <li class="list-group-item text-center text-muted py-4">Loading Salesforce records...
                                </li>
                            </ul>
                        </div>
                        <div id="recipient-pagination-bar" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-1 px-1" style="font-size: 0.75rem;">
                            <span class="text-zinc-500" id="recipient-pagination-summary">Loading records...</span>
                            <div class="d-flex align-items-center gap-2">
                                <button type="button" id="btn-select-all-matching" class="btn btn-link btn-xs p-0 text-decoration-none d-none" onclick="selectAllMatchingRecipients()">
                                    Select all matching
                                </button>
                                <button type="button" id="btn-load-more-recipients" class="btn btn-outline-secondary btn-xs d-none" onclick="loadMoreRecipients()">
                                    Load More
                                </button>
                            </div>
                        </div>
                    </div>

                    @endif

                    @if($isPasteMode)
                    <!-- Tab 2: Paste Email List & CSV Upload -->
                    <div class="tab-pane fade show active" id="paste-pane" role="tabpanel">
                        @if(!$canComposeBulk)
                        <div class="alert alert-warning d-flex align-items-center justify-content-between py-2 px-3 mb-3 small">
                            <div>
                                <i class="bi bi-lock-fill me-1"></i>
                                <strong>View-Only Access:</strong> <code>Bulk Email Compose</code> permission is required to upload CSV files, paste recipient lists, or validate bulk batches.
                            </div>
                            <a href="{{ route('campaign.sample_csv') }}" class="btn btn-outline-secondary btn-xs">
                                <i class="bi bi-download me-1"></i> Sample CSV
                            </a>
                        </div>
                        @endif
                        <!-- CSV File Upload Dropzone Card -->
                        <div class="p-3 mb-3 bg-zinc-50 rounded-3 {{ !$canComposeBulk ? 'opacity-50 pe-none' : '' }}"
                            style="background-color: #fafafa; border: 1px solid var(--border-color); border-radius: var(--radius-card);">
                            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="fw-semibold text-zinc-900" style="font-size: 0.82rem;">
                                        <i class="bi bi-file-earmark-spreadsheet-fill text-indigo-600 me-1"></i> Upload Recipient CSV / Text File
                                    </span>
                                    <span class="badge bg-white text-zinc-600 border" style="font-size: 0.7rem;">.csv,
                                        .txt, .tsv</span>
                                </div>
                                <div class="d-flex gap-2 align-items-center">
                                    <a href="{{ route('campaign.sample_csv') }}"
                                        class="btn btn-outline-secondary btn-xs"
                                        title="Download formatted sample CSV template">
                                        <i class="bi bi-download me-1"></i> Sample CSV
                                    </a>
                                    <button type="button" class="btn btn-primary btn-xs"
                                        onclick="document.getElementById('csv-file-input').click()">
                                        <i class="bi bi-folder2-open me-1"></i> Browse File
                                    </button>
                                    <input type="file" id="csv-file-input" accept=".csv,.txt,.tsv" class="d-none"
                                        onchange="handleCsvFileInput(this.files)">
                                </div>
                            </div>

                            <!-- Interactive Drag-and-Drop Area -->
                            <div id="csv-dropzone" class="p-3 text-center rounded-3 position-relative"
                                style="border: 2px dashed #cbd5e1; background-color: #ffffff; cursor: pointer; transition: all 0.2s ease;"
                                onclick="document.getElementById('csv-file-input').click()">
                                <i class="bi bi-cloud-arrow-up text-indigo-600 fs-3 d-block mb-1"></i>
                                <div class="fw-semibold text-zinc-800" style="font-size: 0.84rem;">
                                    Drag and drop your CSV file here, or <span
                                        class="text-indigo-600 text-decoration-underline">browse to choose</span>
                                </div>
                                <small class="text-zinc-500 d-block mt-0.5" style="font-size: 0.74rem;">
                                    Auto-detects email columns (<code class="text-indigo-700">email</code>, <code
                                        class="text-indigo-700">recipient</code>, etc.) or scans multi-column sheets. Up
                                    to 10MB.
                                </small>
                            </div>

                            <!-- Upload Status & Summary Box (Hidden until file parsed) -->
                            <div id="csv-status-card"
                                class="d-none mt-2 p-2.5 rounded-2 bg-white border border-indigo-200">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="rounded-circle bg-success-soft text-success p-1 d-flex align-items-center justify-content-center"
                                            style="width: 28px; height: 28px;">
                                            <i class="bi bi-check2 text-success fw-bold"></i>
                                        </div>
                                        <div>
                                            <div class="fw-semibold text-zinc-900" style="font-size: 0.8rem;">
                                                <span id="csv-status-filename">filename.csv</span>
                                                <span class="badge bg-success-soft text-emerald-800 ms-1"
                                                    id="csv-status-count-badge">0 Emails Extracted</span>
                                            </div>
                                            <small class="text-zinc-500" style="font-size: 0.72rem;"
                                                id="csv-status-details">
                                                Parsed 0 rows. Duplicates removed.
                                            </small>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="btn-group btn-group-sm" role="group">
                                            <button type="button" class="btn btn-outline-secondary btn-xs active"
                                                id="btn-import-replace" onclick="setImportMode('replace')">Replace
                                                List</button>
                                            <button type="button" class="btn btn-outline-secondary btn-xs"
                                                id="btn-import-append" onclick="setImportMode('append')">Append</button>
                                        </div>
                                        <button type="button" class="btn btn-outline-danger btn-xs"
                                            onclick="clearCsvImport()" title="Remove imported file">
                                            <i class="bi bi-x-circle me-1"></i> Clear File
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Divider / Raw Paste Area Header -->
                        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                            <div>
                                <span class="fw-semibold text-zinc-800" style="font-size: 0.8rem;">
                                    <i class="bi bi-pencil-square text-zinc-500 me-1"></i> Recipient Email List (Manual
                                    or CSV Extracted)
                                </span>
                                <small class="text-zinc-500 d-block" style="font-size: 0.74rem;">
                                    One email per line or separated by commas. Suppression and duplicate checks will be
                                    verified automatically.
                                </small>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-xs"
                                    onclick="cleanAndDeduplicatePasted()"
                                    title="Remove duplicate emails and normalize format">
                                    <i class="bi bi-magic me-1"></i> Clean &amp; Dedupe
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-xs"
                                    onclick="clearPastedList()" title="Clear all email text">
                                    <i class="bi bi-trash me-1"></i> Clear
                                </button>
                                <span class="badge bg-primary-soft text-indigo-700 fw-semibold px-2 py-1"
                                    id="pasted-email-counter">0 detected</span>
                            </div>
                        </div>

                        <div>
                            <textarea class="form-control font-monospace" id="pasted-emails" rows="6"
                                placeholder="john.doe@company.com&#10;jane.smith@partner.net&#10;david@leads.com"
                                style="font-size: 0.82rem; line-height: 1.5;" oninput="updatePastedCount()" {{ !$canComposeBulk ? 'disabled' : '' }}></textarea>
                        </div>
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <!-- Email Message Details & Attachments (Bottom) -->
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h6 class="mb-0 fw-semibold text-zinc-900"><i class="bi bi-envelope-open me-1.5 text-zinc-500"></i>
                    Message Content & Configuration</h6>
            </div>
            <div class="card-body">
                <form id="campaign-form" onsubmit="event.preventDefault();">
                    <!-- Templates Toolbar -->
                    <div class="row g-2 mb-3 align-items-end">
                        <div class="col-md-7">
                            <label for="template-select" class="form-label mb-1 fw-semibold text-zinc-700"
                                style="font-size: 0.8rem;">
                                <i class="bi bi-journal-bookmark-fill me-1 text-primary"></i> Email Template
                            </label>
                            <div class="input-group">
                                <select id="template-select" class="form-select" onchange="onTemplateSelectionChange()">
                                    <option value="">-- No Template Selected --</option>
                                </select>
                                <button type="button" class="btn btn-outline-secondary" id="btn-apply-template"
                                    onclick="loadSelectedTemplate()" title="Apply Template into Editor" disabled>
                                    <i class="bi bi-box-arrow-in-down me-1"></i> Apply
                                </button>
                                <button type="button" class="btn btn-outline-secondary" id="btn-preview-template"
                                    onclick="previewSelectedTemplate()" title="Preview Template" disabled>
                                    <i class="bi bi-eye"></i>
                                </button>
                                @if($canManageTemplates)
                                <button type="button" class="btn btn-outline-secondary" id="btn-edit-template"
                                    onclick="openEditTemplateModal()" title="Edit Template" disabled>
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger" id="btn-delete-template"
                                    onclick="deleteSelectedTemplate()" title="Delete Template" disabled>
                                    <i class="bi bi-trash"></i>
                                </button>
                                @endif
                            </div>
                        </div>
                        @if($canManageTemplates)
                        <div class="col-md-5 d-flex gap-2">
                            <button type="button" class="btn btn-outline-primary w-50"
                                onclick="openCreateTemplateModal()">
                                <i class="bi bi-plus-lg me-1"></i> New Template
                            </button>
                            <button type="button" class="btn btn-outline-secondary w-50" onclick="saveAsTemplate()"
                                title="Save Current Subject & Body as New Template">
                                <i class="bi bi-bookmark-plus me-1"></i> Save Current
                            </button>
                        </div>
                        @endif
                    </div>

                    <!-- Subject & Attachments Row -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="subject" class="form-label mb-1 fw-semibold text-zinc-700"
                                style="font-size: 0.8rem;">
                                Subject Line <span class="text-danger">*</span>
                            </label>
                            <input type="text" class="form-control" id="subject"
                                placeholder="e.g. Quick question regarding @{{CompanyName}}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label mb-1 fw-semibold text-zinc-700" style="font-size: 0.8rem;">
                                <i class="bi bi-paperclip me-1"></i> Attachments
                            </label>
                            <input type="file" id="attachments-input" class="form-control" multiple
                                onchange="handleFileSelect()">
                            <div id="attachments-list" class="mt-2 d-flex flex-wrap gap-1.5"></div>
                        </div>
                    </div>



                    <!-- Sender Info Row (Visible only to Admin) -->
                    <div
                        class="row g-3 mb-3 {{ !$isAdminUser ? 'd-none' : '' }}">
                        <div class="col-md-6">
                            <label for="reply-to" class="form-label mb-1 fw-semibold text-zinc-700"
                                style="font-size: 0.8rem;">
                                <i class="bi bi-reply-fill me-1 text-primary"></i> Reply-To Email <span
                                    class="text-danger">*</span>
                            </label>
                            <input type="email" class="form-control" id="reply-to" name="reply_to"
                                value="{{ trim(Auth::user()->email ?? session('email', config('pabbly.reply_to', 'support@b2bexportsllc.com'))) }}"
                                placeholder="{{ trim(Auth::user()->email ?? session('email', 'support@b2bexportsllc.com')) }}"
                                required>
                            <div class="form-text text-zinc-500" style="font-size: 0.72rem;">
                                Customer responses will be directed to this inbox (Default: {{ trim(Auth::user()->email
                                ?? session('email', config('pabbly.reply_to', 'support@b2bexportsllc.com'))) }} /
                                support@b2bexportsllc.com).
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="from-address" class="form-label mb-1">From Address</label>
                            <input type="email" class="form-control" id="from-address"
                                placeholder="{{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}"
                                value="{{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}" required>
                        </div>
                    </div>

                    <!-- Dynamic Merge Variable Insertion Pills -->
                    <div class="mb-2 p-2.5 rounded border" style="background-color: #f8fafc;">
                        <div class="d-flex justify-content-between align-items-center mb-1.5 flex-wrap gap-1">
                            <span class="fw-semibold text-zinc-700" style="font-size: 0.775rem;">
                                <i class="bi bi-magic text-primary me-1"></i> Merge Fields (Click to insert at editor
                                cursor):
                            </span>
                            <span class="text-zinc-500" style="font-size: 0.725rem;">
                                <i class="bi bi-check-circle-fill text-success me-1"></i> Dynamically mapped
                                per-recipient
                            </span>
                        </div>
                        <div class="d-flex flex-wrap gap-1.5 align-items-center">
                            <button type="button" class="btn btn-sm btn-white border py-0.5 px-2 text-primary fw-medium"
                                onclick="insertMergeField('@{{FirstName}}')"
                                title="Recipient First Name (Lead/Contact CRM record)">
                                <code>@{{FirstName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{LastName}}')" title="Recipient Last Name">
                                <code>@{{LastName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{FullName}}')" title="Recipient Full Name">
                                <code>@{{FullName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{CompanyName}}')"
                                title="Recipient Company or Account Name">
                                <code>@{{CompanyName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{Email}}')" title="Recipient Email Address">
                                <code>@{{Email}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{Phone}}')" title="Recipient Phone Number">
                                <code>@{{Phone}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{OwnerName}}')" title="Assigned Salesforce Owner">
                                <code>@{{OwnerName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{SenderName}}')" title="Your Sender Name">
                                <code>@{{SenderName}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{CompanyWebsite}}')"
                                title="Recipient or Company Website URL">
                                <code>@{{CompanyWebsite}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{CompanyEmail}}')" title="Company Contact Email">
                                <code>@{{CompanyEmail}}</code>
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-white border py-0.5 px-2 text-zinc-700 fw-medium"
                                onclick="insertMergeField('@{{CompanyPhone}}')" title="Company Contact Phone">
                                <code>@{{CompanyPhone}}</code>
                            </button>
                            <button type="button" class="btn btn-sm btn-white border py-0.5 px-2 text-success fw-medium"
                                onclick="insertMergeField('@{{Signature}}')" title="Your Rendered Email Signature">
                                <code>@{{Signature}}</code>
                            </button>
                        </div>
                    </div>

                    <!-- Dual-Mode Email Body Editor (Visual Rich Text + Lossless HTML Template Engine) -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1.5 flex-wrap gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <label class="form-label mb-0 fw-semibold text-zinc-700" style="font-size: 0.8rem;">
                                    Email Body Content <span class="text-danger">*</span>
                                </label>
                                <span id="editor-active-mode-badge" class="badge bg-primary-soft text-primary"
                                    style="font-size: 0.7rem;">
                                    <i class="bi bi-fonts me-1"></i> Visual Mode
                                </span>
                            </div>
                            <div class="btn-group btn-group-sm" role="group" id="editor-mode-toggle">
                                <button type="button" class="btn btn-sm btn-outline-secondary active"
                                    id="btn-mode-visual" onclick="setEditorMode('visual')"
                                    title="Visual Rich Text Editor for standard formatting">
                                    <i class="bi bi-fonts me-1"></i> Visual Rich Text
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-mode-html"
                                    onclick="setEditorMode('html')"
                                    title="Raw HTML Source Editor (Lossless tables & responsive email templates)">
                                    <i class="bi bi-code-slash me-1"></i> HTML Source / Template
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-mode-preview"
                                    onclick="setEditorMode('preview')"
                                    title="Live Pixel-Perfect Rendered Email Preview">
                                    <i class="bi bi-eye me-1"></i> Live Rendered View
                                </button>
                            </div>
                        </div>

                        <div id="editor-wrapper" class="border rounded"
                            style="overflow: hidden; border-color: var(--border-color) !important;">
                            <!-- Visual Quill Editor -->
                            <div id="quill-wrapper">
                                <div id="editor-container"></div>
                            </div>

                            <!-- Raw HTML Code Editor (Preserves Tables & CSS losslessly) -->
                            <div id="html-wrapper" class="d-none">
                                <div class="p-2 px-3 bg-light border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2"
                                    style="font-size: 0.75rem;">
                                    <div class="text-zinc-600">
                                        <i class="bi bi-shield-check text-success me-1"></i> <strong>Lossless HTML
                                            Mode:</strong> Full email tables, inline styles, hero images & structures
                                        are preserved 100% untouched.
                                    </div>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-xs btn-outline-primary"
                                            onclick="setEditorMode('preview')">
                                            <i class="bi bi-eye me-1"></i> View Rendered Preview
                                        </button>
                                    </div>
                                </div>
                                <textarea id="html-source-editor" class="form-control font-monospace border-0 p-3"
                                    rows="16"
                                    style="font-size: 0.8rem; line-height: 1.5; background: #fafafa; border-radius: 0; outline: none; box-shadow: none;"
                                    placeholder="Paste or edit raw HTML email template code here..."></textarea>
                            </div>

                            <!-- Live Rendered View -->
                            <div id="preview-wrapper" class="d-none">
                                <div class="p-2 px-3 bg-light border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2"
                                    style="font-size: 0.75rem;">
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="text-zinc-600 fw-semibold">View as:</span>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-xs btn-outline-secondary active"
                                                id="btn-vp-desktop" onclick="setPreviewViewport('desktop')">
                                                <i class="bi bi-laptop me-1"></i> Desktop (600px)
                                            </button>
                                            <button type="button" class="btn btn-xs btn-outline-secondary"
                                                id="btn-vp-mobile" onclick="setPreviewViewport('mobile')">
                                                <i class="bi bi-phone me-1"></i> Mobile (380px)
                                            </button>
                                            <button type="button" class="btn btn-xs btn-outline-secondary"
                                                id="btn-vp-full" onclick="setPreviewViewport('full')">
                                                <i class="bi bi-arrows-fullscreen me-1"></i> Full Width
                                            </button>
                                        </div>
                                    </div>
                                    <div>
                                        <button type="button" class="btn btn-xs btn-outline-primary"
                                            onclick="setEditorMode('html')">
                                            <i class="bi bi-pencil me-1"></i> Edit HTML Source
                                        </button>
                                    </div>
                                </div>
                                <div class="p-3"
                                    style="background-color: #f4f7f9; min-height: 380px; max-height: 600px; overflow-y: auto;">
                                    <div id="editor-live-preview-box"
                                        style="max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 8px; box-shadow: 0 4px 15px rgba(0,0,0,0.06); overflow: hidden;">
                                        <!-- Rendered HTML will appear here -->
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="form-text text-zinc-500 d-flex justify-content-between align-items-center mt-1"
                            style="font-size: 0.74rem;">
                            <span><code>@{{FirstName}}</code> maps to the recipient's first name. For full marketing
                                templates with tables, HTML Source mode delivers pixel-perfect rendering in Gmail &
                                Outlook.</span>
                            <span id="editor-type-indicator">Quill Rich Text / HTML Engine</span>
                        </div>
                    </div>

                    <!-- Signatures & Schedule Grid -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label for="signature-select" class="form-label mb-0 fw-semibold text-zinc-700"
                                    style="font-size: 0.8rem;">
                                    <i class="bi bi-pen me-1 text-primary"></i> Email Signature
                                </label>
                                @if($canManageSignatures)
                                <a href="{{ route('signatures.index') }}" target="_blank"
                                    class="text-decoration-none text-primary" style="font-size: 0.75rem;">
                                    <i class="bi bi-gear me-1"></i> Manage Signatures
                                </a>
                                @endif
                            </div>
                            <div class="input-group">
                                <select id="signature-select" class="form-select"
                                    onchange="onSignatureSelectionChange()">
                                    <option value="">-- No Signature Selected --</option>
                                </select>
                                <button type="button"
                                    class="btn btn-outline-secondary dropdown-toggle dropdown-toggle-split"
                                    id="btn-insert-sig" data-bs-toggle="dropdown" aria-expanded="false"
                                    title="Insert Signature Options" disabled>
                                    <i class="bi bi-box-arrow-in-down me-1"></i> Insert
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end shadow-sm"
                                    style="font-size: 0.825rem; min-width: 250px;">
                                    <li>
                                        <button type="button" class="dropdown-item py-2"
                                            onclick="insertSelectedSignatureSingleLine()">
                                            <div class="fw-semibold text-zinc-900"><i
                                                    class="bi bi-dash-lg text-primary me-2"></i> Insert Single-Line HTML
                                            </div>
                                            <small class="text-zinc-500">Pastes formatted single line directly into
                                                body</small>
                                        </button>
                                    </li>
                                    <li>
                                        <button type="button" class="dropdown-item py-2"
                                            onclick="insertSelectedSignatureSingleLineBar()">
                                            <div class="fw-semibold text-zinc-900"><i
                                                    class="bi bi-layout-sidebar-inset text-indigo me-2"></i> Insert
                                                Single-Line (Accent Bar)</div>
                                            <small class="text-zinc-500">Pastes container with left accent
                                                border</small>
                                        </button>
                                    </li>
                                    <li>
                                        <hr class="dropdown-divider my-1">
                                    </li>
                                    <li>
                                        <button type="button" class="dropdown-item py-2"
                                            onclick="insertSelectedSignatureTag()">
                                            <div class="fw-semibold text-zinc-900"><i
                                                    class="bi bi-code-slash text-secondary me-2"></i> Insert
                                                <code>@{{Signature}}</code> Tag
                                            </div>
                                            <small class="text-zinc-500">Resolved at send-time using signature
                                                style</small>
                                        </button>
                                    </li>
                                </ul>
                                <button type="button" class="btn btn-outline-secondary" id="btn-preview-sig"
                                    onclick="previewSelectedSignature()" title="Preview Signature" disabled>
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                            <div class="form-text text-zinc-500" style="font-size: 0.72rem;">
                                Choose a signature to auto-attach or insert formatted single-line HTML directly into the
                                body.
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="schedule-datetime" class="form-label mb-1 fw-semibold text-zinc-700"
                                style="font-size: 0.8rem;">
                                <i class="bi bi-clock me-1 text-primary"></i> Schedule Send (Optional)
                            </label>
                            <div class="input-group">
                                <input type="datetime-local" id="schedule-datetime" class="form-control"
                                    oninput="updateSchedulePreview()" onchange="updateSchedulePreview()">
                                <select id="schedule-timezone" class="form-select" style="max-width: 185px; font-size: 0.8rem;"
                                    onchange="updateSchedulePreview()" title="Schedule Input Timezone">
                                    <option value="America/New_York" selected>Atlanta (EST/EDT)</option>
                                    <option value="Asia/Kolkata">India (IST)</option>
                                    <option value="UTC">UTC</option>
                                    <option value="Europe/London">London (GMT/BST)</option>
                                    <option value="America/Los_Angeles">San Francisco (PST/PDT)</option>
                                </select>
                                <button class="btn btn-outline-secondary" type="button"
                                    onclick="showTimezoneChecker()"><i class="bi bi-globe"></i> Timezones</button>
                            </div>
                            <div id="schedule-preview-note" class="form-text text-indigo-700 fw-medium d-none"
                                style="font-size: 0.72rem;"></div>
                            <div class="form-text text-zinc-500" style="font-size: 0.72rem;">Leave empty to dispatch as
                                soon as campaign is approved.</div>
                        </div>
                    </div>

                    <!-- Action bar -->
                    <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                        <button type="button" class="btn btn-outline-primary" onclick="openLivePreviewModal()">
                            <i class="bi bi-eye-fill me-1"></i> Preview Email
                        </button>
                        @if($canValidateCurrentMode)
                        <button type="button" class="btn btn-primary" onclick="runPreSendValidation()">
                            <i class="bi bi-shield-check me-1"></i> {{ $canSendCurrentMode ? 'Verify & Dispatch' : 'Verify Recipients' }}
                        </button>
                        @else
                        <button type="button" class="btn btn-secondary" disabled
                            title="You do not have permission to compose or validate recipients in this mode.">
                            <i class="bi bi-shield-lock me-1"></i> Compose Restricted
                        </button>
                        @endif
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Pre-Send Validation Summary Panel -->
    <div class="col-12 d-none" id="validation-summary-card">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-semibold text-zinc-900"><i class="bi bi-shield-lock me-1.5"></i> Pre-Send Compliance
                    Summary</span>
                <span class="badge bg-secondary-soft" id="val-badge-total">0 Deliverable</span>
            </div>
            <div class="card-body">
                <div class="row g-2 text-center mb-3">
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-zinc-50 border">
                            <span class="stat-label d-block">Selected</span>
                            <span class="fs-6 fw-bold text-zinc-900" id="sum-selected">0</span>
                        </div>
                    </div>
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-success-soft border border-success-subtle">
                            <span class="stat-label d-block text-emerald-800">Eligible</span>
                            <span class="fs-6 fw-bold text-emerald-700" id="sum-approved">0</span>
                        </div>
                    </div>
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-danger-soft border border-danger-subtle">
                            <span class="stat-label d-block text-rose-800">Blocked</span>
                            <span class="fs-6 fw-bold text-rose-700" id="sum-blocked">0</span>
                        </div>
                    </div>
                    @if(!$isPasteMode)
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-warning-soft border border-warning-subtle">
                            <span class="stat-label d-block text-amber-800">Diff Owner</span>
                            <span class="fs-6 fw-bold text-amber-700" id="sum-owner-blocked">0</span>
                        </div>
                    </div>
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-warning-soft border border-warning-subtle">
                            <span class="stat-label d-block text-amber-800">Opt-Out</span>
                            <span class="fs-6 fw-bold text-amber-700" id="sum-optout-blocked">0</span>
                        </div>
                    </div>
                    @endif
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-warning-soft border border-warning-subtle">
                            <span class="stat-label d-block text-amber-800">Suppressed</span>
                            <span class="fs-6 fw-bold text-amber-700" id="sum-spam-blocked">0</span>
                        </div>
                    </div>
                    <div class="col">
                        <div class="p-2.5 rounded-3 bg-secondary-soft border">
                            <span class="stat-label d-block">Duplicates</span>
                            <span class="fs-6 fw-bold text-zinc-700" id="sum-duplicates">0</span>
                        </div>
                    </div>
                </div>

                <!-- Blocked Details breakdowns -->
                <div class="accordion mb-3" id="blockedDetailsAccordion">
                    <div class="accordion-item border-0">
                        <h2 class="accordion-header">
                            <button
                                class="accordion-button collapsed fw-medium text-rose-700 bg-rose-soft py-2 px-3 rounded-2"
                                type="button" data-bs-toggle="collapse" data-bs-target="#collapseBlockedList"
                                style="font-size: 0.8rem;">
                                View Blocked Records Breakdown
                            </button>
                        </h2>
                        <div id="collapseBlockedList" class="accordion-collapse collapse"
                            data-bs-parent="#blockedDetailsAccordion">
                            <div class="accordion-body px-0 py-2">
                                <ul class="list-group list-group-flush" id="validation-error-list"
                                    style="max-height: 250px; overflow-y: auto;">
                                    <!-- Populated dynamically -->
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Final send actions -->
                <div class="d-flex justify-content-end gap-2 align-items-center pt-2.5 border-top">
                    <button class="btn btn-outline-secondary btn-sm" onclick="hideValidationSummary()">Cancel</button>
                    @if($canSendCurrentMode)
                    <button class="btn btn-primary btn-sm" id="btn-submit-send" onclick="submitCampaign()">
                        <i class="bi bi-send-fill"></i> Confirm Dispatch
                    </button>
                    @else
                    <button class="btn btn-secondary btn-sm" disabled
                        title="Send permission is required to dispatch.">
                        <i class="bi bi-shield-lock"></i> Dispatch Restricted
                    </button>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Timezone Checker Modal -->
<div class="modal fade" id="timezoneModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-3 px-4" style="border-bottom: 1px solid var(--border-color);">
                <h6 class="modal-title fw-semibold text-zinc-900"><i class="bi bi-globe me-1.5"></i> Timezone Conversion
                    Matrix</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"
                    style="font-size: 0.75rem;"></button>
            </div>
            <div class="modal-body py-3 px-4">
                <p class="text-zinc-500 mb-3" style="font-size: 0.78rem;">Converted from scheduled Atlanta time: <strong
                        class="text-zinc-900" id="tz-atlanta-input-label">N/A</strong></p>
                <div class="table-responsive border-0">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Target Region</th>
                                <th>Local Time</th>
                            </tr>
                        </thead>
                        <tbody id="timezone-conversion-table-body">
                            <!-- Loaded dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Create / Edit Template -->
<div class="modal fade" id="templateModal" tabindex="-1" aria-labelledby="templateModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="border-radius: var(--radius-card);">
            <div class="modal-header border-bottom pb-3">
                <h6 class="modal-title fw-bold text-zinc-900" id="templateModalLabel">
                    <i class="bi bi-journal-bookmark-fill text-primary me-2"></i> Create Email Template
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="tmpl_modal_id" value="">
                <div class="mb-3">
                    <label class="form-label fw-semibold text-zinc-700" style="font-size: 0.8rem;">
                        Template Name <span class="text-danger">*</span>
                    </label>
                    <input type="text" class="form-control" id="tmpl_modal_name"
                        placeholder="e.g. Sales Intro - Healthcare" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold text-zinc-700" style="font-size: 0.8rem;">
                        Default Subject Line <span class="text-danger">*</span>
                    </label>
                    <input type="text" class="form-control" id="tmpl_modal_subject"
                        placeholder="e.g. Partnership Opportunity for @{{CompanyName}}" required>
                </div>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label fw-semibold text-zinc-700 mb-0" style="font-size: 0.8rem;">
                            Template Body (HTML / Text) <span class="text-danger">*</span>
                        </label>
                        <button type="button" class="btn btn-outline-secondary btn-xs"
                            onclick="copyEditorContentToTemplateModal()">
                            <i class="bi bi-clipboard me-1"></i> Copy from Main Editor
                        </button>
                    </div>
                    <textarea class="form-control font-monospace" id="tmpl_modal_body" rows="8"
                        placeholder="<p>Hi @{{FirstName}},</p><p>I noticed your work at @{{CompanyName}}...</p>"
                        required style="font-size: 0.825rem;"></textarea>
                    <div class="form-text text-zinc-500" style="font-size: 0.72rem;">
                        Supports merge tags: <code>@{{FirstName}}</code>, <code>@{{LastName}}</code>,
                        <code>@{{FullName}}</code>, <code>@{{CompanyName}}</code>, <code>@{{Email}}</code>,
                        <code>@{{Phone}}</code>, <code>@{{Signature}}</code>.
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top pt-3">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm px-4" id="btn-save-template-modal"
                    onclick="saveTemplateFromModal()">
                    <i class="bi bi-check-lg me-1"></i> Save Template
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Preview Template -->
<div class="modal fade" id="templatePreviewModal" tabindex="-1" aria-labelledby="templatePreviewModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="border-radius: var(--radius-card);">
            <div class="modal-header border-bottom pb-3">
                <h6 class="modal-title fw-bold text-zinc-900" id="templatePreviewModalLabel">
                    <i class="bi bi-eye-fill text-primary me-2"></i> Template Preview: <span id="prev_tmpl_name"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <span class="text-zinc-500 fw-semibold"
                        style="font-size: 0.75rem; text-transform: uppercase;">Subject Line:</span>
                    <div class="p-2 bg-light rounded border fw-medium text-zinc-900 mt-1" id="prev_tmpl_subject"></div>
                </div>
                <div>
                    <span class="text-zinc-500 fw-semibold" style="font-size: 0.75rem; text-transform: uppercase;">Body
                        Content:</span>
                    <div class="p-3 bg-white rounded border mt-1" id="prev_tmpl_body"
                        style="min-height: 200px; max-height: 400px; overflow-y: auto;"></div>
                </div>
            </div>
            <div class="modal-footer border-top pt-3">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary btn-sm px-4" onclick="applyPreviewedTemplate()">
                    <i class="bi bi-box-arrow-in-down me-1"></i> Apply into Campaign Editor
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Preview Signature -->
<div class="modal fade" id="signaturePreviewModal" tabindex="-1" aria-labelledby="signaturePreviewModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: var(--radius-card);">
            <div class="modal-header border-bottom pb-3">
                <h6 class="modal-title fw-bold text-zinc-900">
                    <i class="bi bi-pen-fill text-primary me-2"></i> Signature Preview: <span id="prev_sig_name"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-zinc-500" style="font-size: 0.75rem;">Preview Style:</span>
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-outline-secondary py-0 px-2" id="btn_prev_style_single"
                            onclick="switchPreviewSigStyle('single_line')" style="font-size: 0.72rem;">Single
                            Line</button>
                        <button type="button" class="btn btn-outline-secondary py-0 px-2" id="btn_prev_style_bar"
                            onclick="switchPreviewSigStyle('single_line_bar')" style="font-size: 0.72rem;">Accent
                            Bar</button>
                        <button type="button" class="btn btn-outline-secondary py-0 px-2" id="btn_prev_style_saved"
                            onclick="switchPreviewSigStyle('saved')" style="font-size: 0.72rem;">Saved Default</button>
                    </div>
                </div>
                <div class="p-3 bg-white rounded border" id="prev_sig_body"
                    style="min-height: 100px; overflow-x: auto;"></div>
            </div>
            <div class="modal-footer border-top pt-3 flex-wrap gap-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-outline-primary btn-sm"
                    onclick="insertSelectedSignatureSingleLine(); bootstrap.Modal.getInstance(document.getElementById('signaturePreviewModal')).hide();">
                    <i class="bi bi-dash-lg me-1"></i> Insert Single Line
                </button>
                <button type="button" class="btn btn-primary btn-sm"
                    onclick="insertSelectedSignature(); bootstrap.Modal.getInstance(document.getElementById('signaturePreviewModal')).hide();">
                    <i class="bi bi-box-arrow-in-down me-1"></i> Insert into Editor
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Live Email Preview (Personalized per Recipient) -->
<div class="modal fade" id="campaignPreviewModal" tabindex="-1" aria-labelledby="campaignPreviewModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content" style="border-radius: var(--radius-card);">
            <div class="modal-header border-bottom pb-3">
                <div class="d-flex align-items-center gap-2">
                    <h6 class="modal-title fw-bold text-zinc-900 mb-0">
                        <i class="bi bi-envelope-paper-fill text-primary me-2"></i> Live Personalized Email Preview
                    </h6>
                    <span class="badge bg-success-soft" style="font-size: 0.72rem;">Dynamic CRM Resolution</span>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-12 col-md-7">
                        <label class="form-label fw-semibold text-zinc-700" style="font-size: 0.8rem;">
                            <i class="bi bi-person-check me-1 text-primary"></i> Preview as Recipient:
                        </label>
                        <select id="prev_recipient_select" class="form-select form-select-sm"
                            onchange="refreshLivePreviewModal()">
                            <!-- Populated with selected recipients or sample -->
                        </select>
                    </div>
                    <div class="col-12 col-md-5">
                        <div class="p-2 rounded bg-light border text-zinc-600" style="font-size: 0.75rem;">
                            <div><strong>Recipient Email:</strong> <span id="prev_rec_email"
                                    class="font-monospace text-primary"></span></div>
                            <div><strong>Company / Account:</strong> <span id="prev_rec_company"></span></div>
                        </div>
                    </div>
                </div>

                <div class="border rounded p-3 mb-3 bg-light">
                    <div class="row g-2 align-items-center">
                        <div class="col-auto text-zinc-500 fw-semibold" style="font-size: 0.78rem; width: 70px;">FROM:
                        </div>
                        <div class="col text-zinc-900 fw-medium" style="font-size: 0.825rem;" id="prev_from_field">
                            {{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}</div>
                    </div>
                    <div class="row g-2 align-items-center mt-1">
                        <div class="col-auto text-zinc-500 fw-semibold" style="font-size: 0.78rem; width: 70px;">
                            REPLY-TO:
                        </div>
                        <div class="col text-zinc-900 fw-medium font-monospace" style="font-size: 0.825rem;"
                            id="prev_reply_to_field">
                            {{ trim(Auth::user()->email ?? session('email', config('pabbly.reply_to',
                            'support@b2bexportsllc.com'))) }}</div>
                    </div>
                    <div class="row g-2 align-items-center mt-1">
                        <div class="col-auto text-zinc-500 fw-semibold" style="font-size: 0.78rem; width: 70px;">TO:
                        </div>
                        <div class="col text-zinc-900 fw-medium font-monospace" style="font-size: 0.825rem;"
                            id="prev_to_field">john.doe@example.com</div>
                    </div>
                    <div class="row g-2 align-items-center mt-1 pt-1 border-top">
                        <div class="col-auto text-zinc-500 fw-semibold" style="font-size: 0.78rem; width: 70px;">
                            SUBJECT:</div>
                        <div class="col text-zinc-900 fw-bold" style="font-size: 0.875rem;" id="prev_subject_field">
                        </div>
                    </div>
                </div>

                <div class="border rounded p-4 bg-white shadow-2xs"
                    style="min-height: 250px; max-height: 450px; overflow-y: auto;">
                    <div id="prev_body_field" class="email-preview-rendered-body"></div>
                </div>
            </div>
            <div class="modal-footer border-top pt-3">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                @if($canValidateCurrentMode)
                <button type="button" class="btn btn-primary btn-sm px-4"
                    onclick="bootstrap.Modal.getInstance(document.getElementById('campaignPreviewModal')).hide(); runPreSendValidation();">
                    <i class="bi bi-shield-check me-1"></i> {{ $canSendCurrentMode ? 'Proceed to Verify & Dispatch' : 'Proceed to Verify Recipients' }}
                </button>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@section('extra_scripts')
<!-- Quill Editor JS -->
<script src="https://cdn.jsdelivr.net/npm/quill@2.0.0-rc.5/dist/quill.js"></script>

<script>
    let quill = null;
    let selectedRecords = new Set();
    let allRecords = [];
    const loadedRecordsMap = new Map();
    let currentRecipientsPage = 1;
    const recipientsPerPage = 200;
    let totalMatchingRecipients = 0;
    let hasMoreRecipients = false;
    let recipientsAbortController = null;
    let recipientSearchDebounceTimer = null;
    let attachedFilesList = [];
    let attachedRawFiles = [];
    let recipientMethod = '{{ $isPasteMode ? "paste" : "crm" }}'; // 'crm' or 'paste'

    // Configure custom fonts and sizes in Quill
    const Size = Quill.import('attributors/style/size');
    Size.whitelist = ['10px', '12px', '14px', '16px', '18px', '20px', '24px', '32px'];
    Quill.register(Size, true);

    const Font = Quill.import('attributors/style/font');
    Font.whitelist = ['abadi', 'inter', 'arial', 'courier-new', 'georgia', 'tahoma', 'times-new-roman', 'verdana', 'sans-serif', 'serif', 'monospace'];
    Quill.register(Font, true);

    // Initialize Rich text
    quill = new Quill('#editor-container', {
        theme: 'snow',
        placeholder: "Hi @{{FirstName}},\n\nWe wanted to check in and share some exciting updates.\n\nBest regards,\nTeam",
        modules: {
            toolbar: [
                [{ 'font': ['abadi', 'inter', 'arial', 'courier-new', 'georgia', 'tahoma', 'times-new-roman', 'verdana'] }],
                [{ 'size': ['10px', '12px', '14px', '16px', '18px', '20px', '24px', '32px'] }],
                ['bold', 'italic', 'underline', 'strike'],
                [{ 'color': [] }, { 'background': [] }],
                [{ 'list': 'ordered'}, { 'list': 'bullet' }],
                ['link', 'clean']
            ]
        }
    });

    // --- Dual-Mode Editor Controller (Visual Quill vs Lossless HTML Source vs Live Preview) ---
    let currentEditorMode = 'visual'; // 'visual', 'html', 'preview'

    function getCampaignBodyContent() {
        if (currentEditorMode === 'html' || currentEditorMode === 'preview') {
            const ta = document.getElementById('html-source-editor');
            return ta ? ta.value : '';
        }
        // If in visual mode, check if html-source-editor contains an uncorrupted HTML table template
        const htmlVal = document.getElementById('html-source-editor') ? document.getElementById('html-source-editor').value : '';
        if (htmlVal && /<table|<tbody|<tr|<td|<style|<div style=/i.test(htmlVal)) {
            return htmlVal;
        }
        if (quill && quill.root) {
            // If quill only contains empty placeholder whitespace
            if (!quill.getText().trim()) {
                return '';
            }
            return quill.root.innerHTML;
        }
        return '';
    }

    function setEditorMode(mode) {
        if (mode === currentEditorMode) return;

        const quillWrap = document.getElementById('quill-wrapper');
        const htmlWrap = document.getElementById('html-wrapper');
        const prevWrap = document.getElementById('preview-wrapper');
        const htmlEditor = document.getElementById('html-source-editor');
        const badge = document.getElementById('editor-active-mode-badge');
        const indicator = document.getElementById('editor-type-indicator');

        const btnVisual = document.getElementById('btn-mode-visual');
        const btnHtml = document.getElementById('btn-mode-html');
        const btnPreview = document.getElementById('btn-mode-preview');

        if (mode === 'visual') {
            const htmlCode = htmlEditor ? htmlEditor.value.trim() : '';
            if (htmlCode && /<table|<tbody|<tr|<td/i.test(htmlCode)) {
                const proceed = confirm("Notice: This template contains custom responsive HTML tables and inline styling.\n\nOpening it in the Visual Editor will cause Quill to simplify nested tables. For marketing email templates, we recommend staying in HTML Source mode or checking in Live Rendered View.\n\nDo you want to switch to Visual Editor anyway?");
                if (!proceed) return;
            }
            if (htmlCode && quill) {
                quill.root.innerHTML = htmlCode;
            }
            quillWrap.classList.remove('d-none');
            htmlWrap.classList.add('d-none');
            prevWrap.classList.add('d-none');

            btnVisual.classList.add('active');
            btnHtml.classList.remove('active');
            btnPreview.classList.remove('active');

            badge.className = 'badge bg-primary-soft text-primary';
            badge.innerHTML = '<i class="bi bi-fonts me-1"></i> Visual Mode';
            indicator.textContent = 'Quill Rich Text';
            currentEditorMode = 'visual';
        } else if (mode === 'html') {
            if (currentEditorMode === 'visual') {
                if ((!htmlEditor.value || !htmlEditor.value.trim()) && quill && quill.root) {
                    htmlEditor.value = quill.root.innerHTML;
                }
            }
            quillWrap.classList.add('d-none');
            htmlWrap.classList.remove('d-none');
            prevWrap.classList.add('d-none');

            btnVisual.classList.remove('active');
            btnHtml.classList.add('active');
            btnPreview.classList.remove('active');

            badge.className = 'badge bg-success-soft text-success';
            badge.innerHTML = '<i class="bi bi-code-slash me-1"></i> Lossless HTML Mode';
            indicator.textContent = 'Raw HTML Source (Tables & Styles 100% Preserved)';
            currentEditorMode = 'html';
        } else if (mode === 'preview') {
            const content = (currentEditorMode === 'html') ? htmlEditor.value : (htmlEditor.value.trim() ? htmlEditor.value : (quill ? quill.root.innerHTML : ''));
            document.getElementById('editor-live-preview-box').innerHTML = content;

            quillWrap.classList.add('d-none');
            htmlWrap.classList.add('d-none');
            prevWrap.classList.remove('d-none');

            btnVisual.classList.remove('active');
            btnHtml.classList.remove('active');
            btnPreview.classList.add('active');

            badge.className = 'badge bg-info-soft text-info';
            badge.innerHTML = '<i class="bi bi-eye me-1"></i> Live Rendered View';
            indicator.textContent = 'Live Email Client Rendering';
            currentEditorMode = 'preview';
        }
    }

    function setPreviewViewport(type) {
        const box = document.getElementById('editor-live-preview-box');
        const btnDesk = document.getElementById('btn-vp-desktop');
        const btnMob = document.getElementById('btn-vp-mobile');
        const btnFull = document.getElementById('btn-vp-full');

        btnDesk.classList.remove('active');
        btnMob.classList.remove('active');
        btnFull.classList.remove('active');

        if (type === 'mobile') {
            box.style.maxWidth = '380px';
            btnMob.classList.add('active');
        } else if (type === 'full') {
            box.style.maxWidth = '100%';
            btnFull.classList.add('active');
        } else {
            box.style.maxWidth = '600px';
            btnDesk.classList.add('active');
        }
    }

    function formatHtmlSource() {
        const ta = document.getElementById('html-source-editor');
        if (!ta || !ta.value.trim()) return;
        let formatted = ta.value
            .replace(/>\s*</g, '>\n<')
            .replace(/\n\s*\n/g, '\n');
        ta.value = formatted;
    }

    function handleFileSelect() {
        const input = document.getElementById('attachments-input');
        if (!input.files || input.files.length === 0) return;
        
        for (let i = 0; i < input.files.length; i++) {
            const file = input.files[i];
            // Prevent duplicate attachments listing
            if (!attachedFilesList.includes(file.name)) {
                attachedFilesList.push(file.name);
                attachedRawFiles.push(file);
            }
        }
        
        renderAttachments();
        input.value = '';
    }

    function renderAttachments() {
        const listDiv = document.getElementById('attachments-list');
        let html = '';
        attachedFilesList.forEach((filename, index) => {
            html += `
                <div class="attachment-tag">
                    <i class="bi bi-file-earmark-arrow-down-fill text-secondary"></i>
                    <span>${escapeHtml(filename)}</span>
                    <i class="bi bi-x-circle text-danger ms-1 cursor-pointer" onclick="removeAttachment(${index})" style="cursor: pointer;"></i>
                </div>
            `;
        });
        listDiv.innerHTML = html;
    }

    function removeAttachment(index) {
        attachedFilesList.splice(index, 1);
        attachedRawFiles.splice(index, 1);
        renderAttachments();
    }

    function switchRecipientMethod(method) {
        recipientMethod = method;
        if (method === 'paste') {
            updatePastedCount();
        } else {
            document.getElementById('selected-count').innerText = `${selectedRecords.size} Selected`;
        }
    }

    function updatePastedCount() {
        const textarea = document.getElementById('pasted-emails');
        const text = textarea ? textarea.value : '';
        const emails = text.split(/[\n,]+/).map(e => e.trim()).filter(e => e.length > 0 && e.includes('@'));
        const counter = document.getElementById('pasted-email-counter');
        if (counter) {
            counter.innerText = `${emails.length} detected`;
        }
        if (recipientMethod === 'paste') {
            document.getElementById('selected-count').innerText = `${emails.length} Emails Detected`;
        }
    }

    // --- CSV File Upload, Drag-and-Drop & Email Extraction ---
    let lastParsedCsvEmails = [];
    let importMode = 'replace'; // 'replace' or 'append'
    let currentCsvFileName = '';
    let currentCsvTotalRows = 0;

    function handleCsvFileInput(files) {
        if (!files || files.length === 0) return;
        parseCsvFileClient(files[0]);
    }

    function initCsvDropzone() {
        const dropzone = document.getElementById('csv-dropzone');
        if (!dropzone) return;

        ['dragenter', 'dragover'].forEach(name => {
            dropzone.addEventListener(name, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.style.borderColor = '#6366f1';
                dropzone.style.backgroundColor = '#eef2ff';
            });
        });

        ['dragleave', 'drop'].forEach(name => {
            dropzone.addEventListener(name, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.style.borderColor = '#cbd5e1';
                dropzone.style.backgroundColor = '#ffffff';
            });
        });

        dropzone.addEventListener('drop', (e) => {
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                parseCsvFileClient(e.dataTransfer.files[0]);
            }
        });
    }

    function parseCsvFileClient(file) {
        if (!file) return;

        const validExtensions = ['.csv', '.txt', '.tsv'];
        const fileName = file.name;
        const fileExt = fileName.substring(fileName.lastIndexOf('.')).toLowerCase();

        if (!validExtensions.includes(fileExt)) {
            alert("Please upload a valid .csv, .txt, or .tsv file.");
            return;
        }

        currentCsvFileName = fileName;

        const reader = new FileReader();
        reader.onload = function(e) {
            const content = e.target.result;
            processCsvContent(content, fileName);
        };
        reader.onerror = function() {
            uploadCsvToServer(file);
        };
        reader.readAsText(file);
    }

    function parseCsvLine(line) {
        const result = [];
        let insideQuote = false;
        let entry = '';
        for (let i = 0; i < line.length; i++) {
            const c = line[i];
            if (c === '"') {
                if (insideQuote && line[i + 1] === '"') {
                    entry += '"';
                    i++;
                } else {
                    insideQuote = !insideQuote;
                }
            } else if ((c === ',' || c === '\t' || c === ';') && !insideQuote) {
                result.push(entry.trim());
                entry = '';
            } else {
                entry += c;
            }
        }
        result.push(entry.trim());
        return result;
    }

    function processCsvContent(text, fileName) {
        if (!text || !text.trim()) {
            alert("The uploaded file appears to be empty.");
            return;
        }

        const lines = text.split(/\r?\n/).filter(line => line.trim().length > 0);
        if (lines.length === 0) {
            alert("No data lines found in the uploaded file.");
            return;
        }

        currentCsvTotalRows = lines.length;

        // Parse first line to check for headers
        const headerRow = parseCsvLine(lines[0]);
        let emailColIdx = -1;
        const headerKeywords = ['email', 'e-mail', 'mail', 'email address', 'email_address', 'recipient', 'recipient_email', 'contact email', 'contact_email', 'work email'];

        headerRow.forEach((col, idx) => {
            const clean = col.trim().toLowerCase().replace(/[\"\'\`]/g, '');
            if (headerKeywords.includes(clean)) {
                emailColIdx = idx;
            }
        });

        const extractedEmails = [];
        const seen = new Set();
        const emailRegex = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/i;

        const startIdx = (emailColIdx !== -1) ? 1 : 0;

        for (let i = startIdx; i < lines.length; i++) {
            const row = parseCsvLine(lines[i]);
            if (emailColIdx !== -1 && row[emailColIdx] !== undefined) {
                const cell = row[emailColIdx].replace(/[\"\'\`]/g, '').trim();
                if (emailRegex.test(cell)) {
                    const norm = cell.toLowerCase();
                    if (!seen.has(norm)) {
                        seen.add(norm);
                        extractedEmails.push(cell);
                    }
                }
            } else {
                row.forEach(cell => {
                    const cleaned = cell.replace(/[\"\'\`]/g, '').trim();
                    if (emailRegex.test(cleaned)) {
                        const norm = cleaned.toLowerCase();
                        if (!seen.has(norm)) {
                            seen.add(norm);
                            extractedEmails.push(cleaned);
                        }
                    } else {
                        const matches = cleaned.match(/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/g);
                        if (matches) {
                            matches.forEach(m => {
                                const norm = m.toLowerCase();
                                if (!seen.has(norm)) {
                                    seen.add(norm);
                                    extractedEmails.push(m);
                                }
                            });
                        }
                    }
                });
            }
        }

        // Fallback global regex scan if no emails found yet
        if (extractedEmails.length === 0) {
            const globalMatches = text.match(/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/g);
            if (globalMatches) {
                globalMatches.forEach(m => {
                    const norm = m.toLowerCase();
                    if (!seen.has(norm)) {
                        seen.add(norm);
                        extractedEmails.push(m);
                    }
                });
            }
        }

        if (extractedEmails.length === 0) {
            alert("No valid email addresses could be detected in this file.");
            return;
        }

        lastParsedCsvEmails = extractedEmails;
        applyParsedEmailsToTextarea(extractedEmails, fileName, lines.length);
    }

    function applyParsedEmailsToTextarea(emails, fileName, totalRows) {
        const ta = document.getElementById('pasted-emails');
        if (!ta) return;

        if (importMode === 'append' && ta.value.trim().length > 0) {
            const existing = ta.value.trim().split(/[\n,]+/).map(e => e.trim()).filter(e => e.length > 0);
            const combinedSet = new Set(existing.map(e => e.toLowerCase()));
            const toAdd = [];
            emails.forEach(e => {
                if (!combinedSet.has(e.toLowerCase())) {
                    combinedSet.add(e.toLowerCase());
                    toAdd.push(e);
                }
            });
            ta.value = existing.join('\n') + (toAdd.length > 0 ? '\n' + toAdd.join('\n') : '');
        } else {
            ta.value = emails.join('\n');
        }

        const statusCard = document.getElementById('csv-status-card');
        const statusFileName = document.getElementById('csv-status-filename');
        const statusCountBadge = document.getElementById('csv-status-count-badge');
        const statusDetails = document.getElementById('csv-status-details');

        if (statusCard) {
            statusCard.classList.remove('d-none');
            if (statusFileName) statusFileName.textContent = fileName || 'Uploaded File';
            if (statusCountBadge) statusCountBadge.textContent = `${emails.length} Emails Extracted`;
            if (statusDetails) statusDetails.textContent = `Parsed ${totalRows || emails.length} rows. Cleaned and deduplicated.`;
        }

        updatePastedCount();
    }

    function setImportMode(mode) {
        importMode = mode;
        const btnReplace = document.getElementById('btn-import-replace');
        const btnAppend = document.getElementById('btn-import-append');
        if (btnReplace && btnAppend) {
            if (mode === 'replace') {
                btnReplace.classList.add('active');
                btnAppend.classList.remove('active');
            } else {
                btnAppend.classList.add('active');
                btnReplace.classList.remove('active');
            }
        }
        if (lastParsedCsvEmails.length > 0) {
            applyParsedEmailsToTextarea(lastParsedCsvEmails, currentCsvFileName, currentCsvTotalRows);
        }
    }

    function clearCsvImport() {
        lastParsedCsvEmails = [];
        currentCsvFileName = '';
        currentCsvTotalRows = 0;
        const input = document.getElementById('csv-file-input');
        if (input) input.value = '';
        const statusCard = document.getElementById('csv-status-card');
        if (statusCard) statusCard.classList.add('d-none');
    }

    function clearPastedList() {
        const ta = document.getElementById('pasted-emails');
        if (ta) {
            ta.value = '';
            updatePastedCount();
        }
        clearCsvImport();
    }

    function cleanAndDeduplicatePasted() {
        const ta = document.getElementById('pasted-emails');
        if (!ta || !ta.value.trim()) return;
        const emails = ta.value.split(/[\n,;\t]+/).map(e => e.trim()).filter(e => e.length > 0 && e.includes('@'));
        const seen = new Set();
        const cleaned = [];
        emails.forEach(e => {
            const norm = e.toLowerCase();
            if (!seen.has(norm)) {
                seen.add(norm);
                cleaned.push(e);
            }
        });
        ta.value = cleaned.join('\n');
        updatePastedCount();
    }

    function uploadCsvToServer(file) {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('_token', '{{ csrf_token() }}');

        fetch('/api/campaign/parse-csv', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            if (data.success && data.emails) {
                lastParsedCsvEmails = data.emails;
                currentCsvFileName = data.filename;
                currentCsvTotalRows = data.total_rows;
                applyParsedEmailsToTextarea(data.emails, data.filename, data.total_rows);
            } else {
                alert(data.message || "Failed to parse CSV file.");
            }
        })
        .catch(err => {
            console.error("CSV upload error:", err);
            alert("Error uploading CSV file.");
        });
    }

    function loadSendingDomains() {
        fetch('/api/sending-domains')
            .then(res => res.json())
            .then(domains => {
                const select = document.getElementById('sending-domain');
                if (!select) return;
                const activeDomains = Array.isArray(domains) ? domains.filter(d => d.status === 'enabled') : [];
                
                if (activeDomains.length === 0) {
                    select.innerHTML = '<option value="{{ config('pabbly.sending_domain', 'mailer-b2bexportsllc.com') }}" selected>{{ config('pabbly.sending_domain', 'mailer-b2bexportsllc.com') }} (Default)</option>';
                    updateFromEmail();
                    return;
                }

                fetch('/api/user/assigned-settings')
                    .then(res2 => res2.json())
                    .then(userSettings => {
                        const assignedDomain = userSettings.domain_name;
                        let html = '';
                        activeDomains.forEach(d => {
                            let isSelected = '';
                            if (assignedDomain) {
                                isSelected = d.domain_name === assignedDomain ? 'selected' : '';
                            } else {
                                isSelected = d.is_default === 1 ? 'selected' : '';
                            }
                            html += `<option value="${escapeHtml(d.domain_name)}" ${isSelected}>${escapeHtml(d.domain_name)}</option>`;
                        });
                        select.innerHTML = html;
                        updateFromEmail();
                    })
                    .catch(() => {
                        let html = '';
                        activeDomains.forEach(d => {
                            const selected = d.is_default === 1 ? 'selected' : '';
                            html += `<option value="${escapeHtml(d.domain_name)}" ${selected}>${escapeHtml(d.domain_name)}</option>`;
                        });
                        select.innerHTML = html;
                        updateFromEmail();
                    });
            })
            .catch(() => {
                const select = document.getElementById('sending-domain');
                if (select) {
                    select.innerHTML = '<option value="{{ config('pabbly.sending_domain', 'mailer-b2bexportsllc.com') }}" selected>{{ config('pabbly.sending_domain', 'mailer-b2bexportsllc.com') }} (Default)</option>';
                    updateFromEmail();
                }
            });
    }

    function updateFromEmail() {
        const fromInput = document.getElementById('from-address');
        if (fromInput) {
            fromInput.value = '{{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}';
        }
    }

    function getActiveLeadTypeFilters() {
        return Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked'))
            .map(cb => (cb.value || '').trim())
            .filter(Boolean);
    }

    function getActiveCountryFilters() {
        const vals = new Set();
        document.querySelectorAll('.filter-country-checkbox:checked').forEach(cb => {
            [cb.value, cb.dataset.label, cb.dataset.code].forEach(candidate => {
                const v = (candidate || '').trim();
                if (v) vals.add(v);
            });
        });
        return Array.from(vals);
    }

    function updateFilterLabels() {
        const leadTypeLabel = document.getElementById('label-filter-lead-type');
        if (leadTypeLabel) {
            const checkedLabels = Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked'))
                .map(cb => cb.dataset.label || cb.value);
            leadTypeLabel.innerText = checkedLabels.length === 0
                ? 'All Types'
                : (checkedLabels.length <= 2 ? checkedLabels.join(', ') : `${checkedLabels.length} selected`);
        }

        const ctyLabel = document.getElementById('label-filter-country');
        if (ctyLabel) {
            const checkedLabels = Array.from(document.querySelectorAll('.filter-country-checkbox:checked'))
                .map(cb => cb.dataset.label || cb.value);
            ctyLabel.innerText = checkedLabels.length === 0
                ? 'All Countries'
                : (checkedLabels.length <= 2 ? checkedLabels.join(', ') : `${checkedLabels.length} selected`);
        }
    }

    function buildRecipientsQueryParams(page = 1, extra = {}) {
        const params = new URLSearchParams();
        params.set('paginated', '1');
        params.set('page', String(page));
        params.set('per_page', String(recipientsPerPage));
        params.set('type', currentCrmTypeFilter || 'all');

        const search = (document.getElementById('rec-search')?.value || '').trim();
        if (search) {
            params.set('search', search);
        }

        getActiveLeadTypeFilters().forEach(lt => params.append('lead_types[]', lt));
        getActiveCountryFilters().forEach(cty => params.append('countries[]', cty));

        Object.entries(extra).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') {
                params.set(k, String(v));
            }
        });

        return params;
    }

    function updateRecipientPaginationBar() {
        const summary = document.getElementById('recipient-pagination-summary');
        const btnMore = document.getElementById('btn-load-more-recipients');
        const btnSelectMatching = document.getElementById('btn-select-all-matching');

        if (summary) {
            if (totalMatchingRecipients === 0) {
                summary.textContent = '0 matching recipients';
            } else {
                summary.textContent = `Showing ${allRecords.length.toLocaleString()} of ${totalMatchingRecipients.toLocaleString()} matching recipients`;
            }
        }

        if (btnMore) {
            if (hasMoreRecipients) {
                const remaining = Math.max(0, totalMatchingRecipients - allRecords.length);
                const nextBatch = Math.min(recipientsPerPage, remaining);
                btnMore.textContent = `Load More (${nextBatch})`;
                btnMore.disabled = false;
                btnMore.classList.remove('d-none');
            } else {
                btnMore.classList.add('d-none');
            }
        }

        if (btnSelectMatching) {
            if (totalMatchingRecipients > allRecords.length) {
                btnSelectMatching.textContent = `Select all ${totalMatchingRecipients.toLocaleString()} matching`;
                btnSelectMatching.disabled = false;
                btnSelectMatching.classList.remove('d-none');
            } else {
                btnSelectMatching.classList.add('d-none');
            }
        }
    }

    function loadRecipients(append = false) {
        const list = document.getElementById('recipient-list');
        updateFilterLabels();

        if (!append) {
            currentRecipientsPage = 1;
            if (list) {
                list.innerHTML = '<li class="list-group-item text-center text-muted py-4" style="font-size: 0.8125rem;"><span class="spinner-border spinner-border-sm me-2"></span>Loading Salesforce records...</li>';
            }
            const summary = document.getElementById('recipient-pagination-summary');
            if (summary) summary.textContent = 'Loading records...';
        } else {
            const btnMore = document.getElementById('btn-load-more-recipients');
            if (btnMore) {
                btnMore.disabled = true;
                btnMore.textContent = 'Loading...';
            }
        }

        if (recipientsAbortController) {
            recipientsAbortController.abort();
        }
        recipientsAbortController = new AbortController();

        const params = buildRecipientsQueryParams(currentRecipientsPage);
        fetch(`/api/salesforce/recipients?${params.toString()}`, { signal: recipientsAbortController.signal })
            .then(res => {
                if (!res.ok) {
                    throw new Error(`Server returned HTTP ${res.status}`);
                }
                return res.json();
            })
            .then(payload => {
                const records = Array.isArray(payload) ? payload : (Array.isArray(payload?.data) ? payload.data : null);
                if (!Array.isArray(records)) {
                    throw new Error(payload?.error || payload?.message || "Invalid data format received");
                }

                records.forEach(r => {
                    if (r && r.id !== undefined && r.id !== null) {
                        loadedRecordsMap.set(String(r.id), r);
                    }
                });

                allRecords = append ? [...allRecords, ...records] : records;
                if (!Array.isArray(payload) && payload?.meta) {
                    totalMatchingRecipients = Number(payload.meta.total ?? allRecords.length);
                    hasMoreRecipients = Boolean(payload.meta.has_more);
                } else {
                    totalMatchingRecipients = allRecords.length;
                    hasMoreRecipients = false;
                }

                renderRecipients(allRecords);
                updateRecipientPaginationBar();
            })
            .catch(err => {
                if (err && err.name === 'AbortError') {
                    return;
                }
                console.error("Error loading recipients:", err);
                if (!append && list) {
                    list.innerHTML = `<li class="list-group-item text-center text-danger py-4" style="font-size: 0.8125rem;"><i class="bi bi-exclamation-triangle me-1"></i> Failed to load Salesforce records: ${escapeHtml(err.message)}</li>`;
                }
                const summary = document.getElementById('recipient-pagination-summary');
                if (summary) summary.textContent = 'Failed to load recipients';
            });
    }

    function loadMoreRecipients() {
        if (!hasMoreRecipients) return;
        currentRecipientsPage += 1;
        loadRecipients(true);
    }

    function selectAllMatchingRecipients() {
        const btn = document.getElementById('btn-select-all-matching');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Selecting...';
        }

        const params = buildRecipientsQueryParams(1, { ids_only: '1' });
        fetch(`/api/salesforce/recipients?${params.toString()}`)
            .then(res => {
                if (!res.ok) throw new Error(`Server returned HTTP ${res.status}`);
                return res.json();
            })
            .then(payload => {
                const ids = Array.isArray(payload?.ids) ? payload.ids : [];
                ids.forEach(id => selectedRecords.add(String(id)));
                document.querySelectorAll('.rec-checkbox').forEach(cb => {
                    if (selectedRecords.has(String(cb.value))) {
                        cb.checked = true;
                    }
                });
                if (recipientMethod === 'crm') {
                    document.getElementById('selected-count').innerText = `${selectedRecords.size} Selected`;
                }
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = `All ${ids.length.toLocaleString()} matching selected`;
                }
            })
            .catch(err => {
                console.error("Error selecting matching recipients:", err);
                alert("Failed to select all matching recipients: " + err.message);
                updateRecipientPaginationBar();
            });
    }

    let salesforceLeadPicklists = @json($leadPicklists ?? (object)[]);
    let salesforceContactPicklists = @json($contactPicklists ?? (object)[]);

    /**
     * Filter dropdown items locally by typing in the search box
     */
    function filterDropdownMenuOptions(input, menuId, itemSelector) {
        if (!input) return;
        const inputEl = (typeof input === 'string') ? document.getElementById(input) : input;
        if (!inputEl) return;

        const query = (inputEl.value || '').trim().toLowerCase();
        const menu = (typeof menuId === 'string') ? document.getElementById(menuId) : menuId;
        if (!menu) return;

        const items = menu.querySelectorAll(itemSelector);
        let matchCount = 0;

        items.forEach(item => {
            const labelEl = item.querySelector('label');
            const cb = item.querySelector('input[type="checkbox"]');
            const labelText = labelEl ? (labelEl.textContent || '') : '';
            const itemText = item.textContent || '';
            const cbVal = cb ? (cb.value || '') : '';
            const dataLabel = cb ? (cb.getAttribute('data-label') || '') : '';
            const dataCode = cb ? (cb.getAttribute('data-code') || '') : '';

            const combinedText = `${labelText} ${itemText} ${cbVal} ${dataLabel} ${dataCode}`.toLowerCase();
            const matches = !query || combinedText.includes(query);

            if (matches) {
                matchCount++;
                item.classList.remove('d-none');
                item.classList.add('d-flex');
                item.style.removeProperty('display');
            } else {
                item.classList.add('d-none');
                item.classList.remove('d-flex');
                item.style.setProperty('display', 'none', 'important');
            }
        });

        // Toggle "No matching options found" empty state message
        const noMatchMsg = menu.querySelector('.no-matching-options-msg');
        if (noMatchMsg) {
            if (query && matchCount === 0 && items.length > 0) {
                noMatchMsg.classList.remove('d-none');
                noMatchMsg.style.setProperty('display', 'block', 'important');
            } else {
                noMatchMsg.classList.add('d-none');
                noMatchMsg.style.setProperty('display', 'none', 'important');
            }
        }
    }

    /**
     * Decode base64 validFor bitmask for dependent picklists
     */
    function decodePicklistValidFor(validForBase64) {
        if (!validForBase64) return null;
        try {
            const binary = atob(validForBase64);
            const validIndices = [];
            for (let i = 0; i < binary.length; i++) {
                const byte = binary.charCodeAt(i);
                for (let bit = 7; bit >= 0; bit--) {
                    if ((byte & (1 << bit)) !== 0) {
                        validIndices.push(i * 8 + (7 - bit));
                    }
                }
            }
            return validIndices;
        } catch (e) {
            return null;
        }
    }

    /**
     * Asynchronously fetch active Lead picklists metadata from Salesforce API
     */
    function loadLeadPicklists(forceRefresh = false) {
        const url = '/api/salesforce/lead-picklists' + (forceRefresh ? '?refresh=1' : '');
        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data && data.success && data.fields) {
                    salesforceLeadPicklists = data.fields;
                    renderPicklistsDropdowns();
                }
            })
            .catch(err => {
                console.warn("Could not fetch remote Salesforce Lead picklists:", err);
            });
    }

    /**
     * Asynchronously fetch active Contact dropdown metadata from Salesforce API
     */
    function loadContactPicklists(forceRefresh = false) {
        const url = '/api/salesforce/contact-picklists' + (forceRefresh ? '?refresh=1' : '');
        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data && data.success && data.fields) {
                    salesforceContactPicklists = data.fields;
                    renderPicklistsDropdowns();
                }
            })
            .catch(err => {
                console.warn("Could not fetch remote Salesforce Contact picklists:", err);
            });
    }

    function mergePicklistFields(field1, field2) {
        if (!field1 && !field2) return null;
        if (!field1) return field2;
        if (!field2) return field1;
        const valsMap = new Map();
        (field1.values || []).forEach(v => {
            if (v && v.value) valsMap.set(v.value.trim().toLowerCase(), v);
        });
        (field2.values || []).forEach(v => {
            if (v && v.value && !valsMap.has(v.value.trim().toLowerCase())) {
                valsMap.set(v.value.trim().toLowerCase(), v);
            }
        });
        return {
            key: field1.key || field2.key,
            name: field1.name || field2.name,
            label: field1.label || field2.label,
            type: field1.type || field2.type,
            values: Array.from(valsMap.values())
        };
    }

    /**
     * Resolve active picklists meta based on current Object Type (Contact, Lead, or All)
     */
    function getActivePicklistsMeta() {
        let ownerField = null;
        let leadTypeField = null;
        let ctyField = null;

        if (currentCrmTypeFilter === 'Contact') {
            ownerField = (salesforceContactPicklists && salesforceContactPicklists['OwnerName']) || (salesforceLeadPicklists && salesforceLeadPicklists['OwnerName']);
            leadTypeField = (salesforceContactPicklists && salesforceContactPicklists['Lead_Type__c']) || (salesforceLeadPicklists && salesforceLeadPicklists['Lead_Type__c']);
            ctyField = (salesforceContactPicklists && salesforceContactPicklists['MailingCountry']) || (salesforceLeadPicklists && salesforceLeadPicklists['Country_Custom__c']);
        } else if (currentCrmTypeFilter === 'Lead') {
            ownerField = (salesforceLeadPicklists && salesforceLeadPicklists['OwnerName']) || (salesforceContactPicklists && salesforceContactPicklists['OwnerName']);
            leadTypeField = (salesforceLeadPicklists && salesforceLeadPicklists['Lead_Type__c']) || (salesforceContactPicklists && salesforceContactPicklists['Lead_Type__c']);
            ctyField = (salesforceLeadPicklists && salesforceLeadPicklists['Country_Custom__c']) || (salesforceContactPicklists && salesforceContactPicklists['MailingCountry']);
        } else {
            // All CRM Records: merge options from both Contact and Lead
            ownerField = mergePicklistFields(
                salesforceContactPicklists && salesforceContactPicklists['OwnerName'],
                salesforceLeadPicklists && salesforceLeadPicklists['OwnerName']
            );
            leadTypeField = mergePicklistFields(
                salesforceContactPicklists && salesforceContactPicklists['Lead_Type__c'],
                salesforceLeadPicklists && salesforceLeadPicklists['Lead_Type__c']
            );
            ctyField = mergePicklistFields(
                salesforceContactPicklists && salesforceContactPicklists['MailingCountry'],
                salesforceLeadPicklists && salesforceLeadPicklists['Country_Custom__c']
            );
        }

        const excludedLeadTypes = new Set(['buyer', 'seller', 'test']);

        // Supplement with distinct values from loaded records
        if (Array.isArray(allRecords) && allRecords.length > 0) {
            const recordsToInspect = currentCrmTypeFilter === 'all'
                ? allRecords
                : allRecords.filter(r => r.object_type === currentCrmTypeFilter);

            const ownerMap = new Map();
            recordsToInspect.forEach(r => {
                [r.owner_name, r.Custom_Owner__c, r.custom_owner].forEach(candidate => {
                    const val = (candidate || '').trim();
                    if (val && val.toLowerCase() !== 'none') {
                        const key = val.toLowerCase();
                        if (!ownerMap.has(key)) ownerMap.set(key, val);
                    }
                });
            });
            if (ownerMap.size > 0) {
                const sortedOwners = Array.from(ownerMap.values()).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
                ownerField = {
                    key: 'buyer_seller_name',
                    name: 'OwnerName',
                    label: 'Buyer & Seller Name',
                    values: sortedOwners.map(o => ({ label: o, value: o, active: true }))
                };
            }

            const leadTypeMap = new Map([['supplier', 'Supplier']]);
            if (leadTypeField && Array.isArray(leadTypeField.values)) {
                leadTypeField.values.forEach(v => {
                    const val = (v && v.value ? v.value : '').trim();
                    const key = val.toLowerCase();
                    if (val && !excludedLeadTypes.has(key) && !leadTypeMap.has(key)) {
                        leadTypeMap.set(key, val);
                    }
                });
            }
            recordsToInspect.forEach(r => {
                const rawVal = (r.Lead_Type__c || r.lead_type || '').trim();
                rawVal.split(/[;,]+/).forEach(part => {
                    const val = part.trim();
                    const key = val.toLowerCase();
                    if (val && key !== 'none' && !excludedLeadTypes.has(key) && !leadTypeMap.has(key)) {
                        leadTypeMap.set(key, val);
                    }
                });
            });
            leadTypeField = {
                key: 'lead_type',
                name: 'Lead_Type__c',
                label: 'Lead Type',
                values: Array.from(leadTypeMap.values()).map(v => ({ label: v, value: v, active: true }))
            };

            if (!ctyField || !ctyField.values || ctyField.values.length === 0) {
                const uniqueCountries = new Set();
                recordsToInspect.forEach(r => {
                    const val = (r.MailingCountry || r.Country_Custom__c || r.country || '').trim();
                    if (val && val.toLowerCase() !== 'none') {
                        uniqueCountries.add(val);
                    }
                });
                if (uniqueCountries.size > 0) {
                    ctyField = {
                        key: 'country',
                        name: 'Country',
                        label: 'Country',
                        values: Array.from(uniqueCountries).sort().map(c => ({ label: c, value: c, active: true }))
                    };
                }
            }
        }

        if (leadTypeField && Array.isArray(leadTypeField.values)) {
            leadTypeField = Object.assign({}, leadTypeField, {
                values: leadTypeField.values.filter(v => {
                    const key = (v && v.value ? v.value : '').trim().toLowerCase();
                    return key && !excludedLeadTypes.has(key);
                })
            });
        }

        if (!leadTypeField || !leadTypeField.values || leadTypeField.values.length === 0) {
            leadTypeField = {
                key: 'lead_type',
                name: 'Lead_Type__c',
                label: 'Lead Type',
                values: [
                    { label: 'Supplier', value: 'Supplier', active: true }
                ]
            };
        }

        return {
            owner: ownerField,
            leadType: leadTypeField,
            country: ctyField,
            allFields: Object.assign({}, salesforceLeadPicklists, salesforceContactPicklists)
        };
    }

    /**
     * Render the active picklist options for Buyer & Seller Name, Lead Type, and Country
     */
    function renderPicklistsDropdowns() {
        const meta = getActivePicklistsMeta();
        if (!meta.owner && !meta.leadType && !meta.country) return;

        // Remember currently checked values
        const prevOwners = new Set(Array.from(document.querySelectorAll('.filter-owner-checkbox:checked')).map(cb => cb.value));
        const prevLeadTypes = new Set(Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked')).map(cb => cb.value));
        const prevCountries = new Set(Array.from(document.querySelectorAll('.filter-country-checkbox:checked')).map(cb => cb.value));

        // 1. Buyer & Seller Name
        const ownerField = meta.owner;
        const ownerContainer = document.querySelector('#menu-filter-owner .owner-options-list');
        if (ownerField && ownerContainer) {
            const activeVals = (ownerField.values || []).filter(v => v.active !== false);
            if (activeVals.length > 0) {
                let html = '';
                activeVals.forEach((opt, idx) => {
                    const isChecked = prevOwners.has(opt.value) ? 'checked' : '';
                    html += `
                        <div class="form-check py-1 px-3 d-flex align-items-center gap-2 rounded-2 filter-owner-item">
                            <input class="form-check-input filter-owner-checkbox mt-0" type="checkbox"
                                value="${escapeHtml(opt.value)}" data-label="${escapeHtml(opt.label)}" id="owner-${idx}" ${isChecked} onchange="filterRecipients()">
                            <label class="form-check-label text-zinc-800" for="owner-${idx}" style="font-size: 0.8125rem; font-weight: 500; cursor: pointer;">
                                ${escapeHtml(opt.label)}
                            </label>
                        </div>
                    `;
                });
                ownerContainer.innerHTML = html;
            } else {
                ownerContainer.innerHTML = '<div class="text-zinc-400 p-2 text-center" style="font-size: 0.8125rem;">No buyers &amp; sellers available</div>';
            }
        }

        // 2. Lead Type
        const leadTypeField = meta.leadType;
        const leadTypeContainer = document.querySelector('#menu-filter-lead-type .lead-type-options-list');
        if (leadTypeField && leadTypeContainer) {
            const activeVals = (leadTypeField.values || []).filter(v => v.active !== false);
            if (activeVals.length > 0) {
                let html = '';
                activeVals.forEach((opt, idx) => {
                    const isChecked = prevLeadTypes.has(opt.value) ? 'checked' : '';
                    html += `
                        <div class="form-check py-1 px-3 d-flex align-items-center gap-2 rounded-2 filter-lead-type-item">
                            <input class="form-check-input filter-lead-type-checkbox mt-0" type="checkbox"
                                value="${escapeHtml(opt.value)}" data-label="${escapeHtml(opt.label)}" id="lead-type-${idx}" ${isChecked} onchange="filterRecipients()">
                            <label class="form-check-label text-zinc-800" for="lead-type-${idx}" style="font-size: 0.8125rem; font-weight: 500; cursor: pointer;">
                                ${escapeHtml(opt.label)}
                            </label>
                        </div>
                    `;
                });
                leadTypeContainer.innerHTML = html;
            } else {
                leadTypeContainer.innerHTML = '<div class="text-zinc-400 p-2 text-center" style="font-size: 0.8125rem;">No lead types available</div>';
            }
        }

        // 3. Country
        const ctyField = meta.country;
        const ctyContainer = document.querySelector('#menu-filter-country .country-options-list');
        if (ctyField && ctyContainer) {
            let activeVals = (ctyField.values || []).filter(v => v.active !== false);

            // Handle controlling field dependency if configured in Salesforce
            if (ctyField.controllerName && meta.allFields && meta.allFields[ctyField.controllerName]) {
                const controllerField = meta.allFields[ctyField.controllerName];
                const selectedControllerVals = Array.from(document.querySelectorAll(`.filter-${ctyField.controllerName.toLowerCase().replace(/__c$/, '')}-checkbox:checked`)).map(cb => cb.value);
                if (selectedControllerVals.length > 0) {
                    const controllerIndices = [];
                    (controllerField.values || []).forEach((cv, idx) => {
                        if (selectedControllerVals.includes(cv.value)) controllerIndices.push(idx);
                    });
                    activeVals = activeVals.filter(v => {
                        const validIndices = decodePicklistValidFor(v.validFor);
                        return !validIndices || validIndices.some(idx => controllerIndices.includes(idx));
                    });
                }
            }

            if (activeVals.length > 0) {
                let html = '';
                activeVals.forEach((cty, idx) => {
                    const isChecked = prevCountries.has(cty.value) ? 'checked' : '';
                    html += `
                        <div class="form-check py-1 px-3 d-flex align-items-center gap-2 rounded-2 filter-country-item">
                            <input class="form-check-input filter-country-checkbox mt-0" type="checkbox"
                                value="${escapeHtml(cty.value)}" data-label="${escapeHtml(cty.label)}" data-code="${escapeHtml(cty.code || '')}" id="cty-${idx}" ${isChecked} onchange="filterRecipients()">
                            <label class="form-check-label text-zinc-800" for="cty-${idx}" style="font-size: 0.8125rem; font-weight: 500; cursor: pointer;">
                                ${escapeHtml(cty.label)}
                            </label>
                        </div>
                    `;
                });
                ctyContainer.innerHTML = html;
            } else {
                ctyContainer.innerHTML = '<div class="text-zinc-400 p-2 text-center" style="font-size: 0.8125rem;">No active countries</div>';
            }
        }

        // Re-apply any active search filter after options are dynamically rendered
        const ownerSearch = document.getElementById('search-filter-owner');
        if (ownerSearch) filterDropdownMenuOptions(ownerSearch, 'menu-filter-owner', '.filter-owner-item');
        const leadTypeSearch = document.getElementById('search-filter-lead-type');
        if (leadTypeSearch) filterDropdownMenuOptions(leadTypeSearch, 'menu-filter-lead-type', '.filter-lead-type-item');
        const ctySearch = document.getElementById('search-filter-country');
        if (ctySearch) filterDropdownMenuOptions(ctySearch, 'menu-filter-country', '.filter-country-item');

        updateFilterLabels();
    }

    const renderLeadPicklistsDropdowns = renderPicklistsDropdowns;

    let currentCrmTypeFilter = 'all';

    function filterRecipientsType(type) {
        currentCrmTypeFilter = type;
        renderPicklistsDropdowns();
        loadRecipients(false);
    }

    function renderRecipients(records) {
        const list = document.getElementById('recipient-list');
        if (!list) return;

        updateFilterLabels();

        if (!Array.isArray(records) || records.length === 0) {
            list.innerHTML = '<li class="list-group-item text-center text-muted py-4" style="font-size: 0.8125rem;">No matching Salesforce records accessible.</li>';
            return;
        }

        let html = '';
        records.forEach(r => {
            const isChecked = selectedRecords.has(String(r.id)) ? 'checked' : '';
            let typeBadge = '<span class="badge bg-warning-soft text-amber-800 me-1" style="font-size: 0.65rem;">Lead</span>';
            if (r.object_type === 'Contact') {
                typeBadge = '<span class="badge bg-secondary-soft text-zinc-700 me-1" style="font-size: 0.65rem;">Contact</span>';
            } else if (r.object_type === 'Account') {
                typeBadge = '<span class="badge bg-primary-soft text-indigo-700 me-1" style="font-size: 0.65rem;">Account</span>';
            }
            
            let vBadge = '';
            if (r.owner_verification_status === 'verified') {
                vBadge = '<span class="badge bg-success-soft ms-1" style="font-size: 0.65rem;" title="Salesforce Owner Verified"><i class="bi bi-shield-check"></i> Verified</span>';
            } else if (r.owner_verification_status === 'changed') {
                vBadge = '<span class="badge bg-warning-soft text-amber-800 ms-1" style="font-size: 0.65rem;" title="Salesforce Owner Changed"><i class="bi bi-arrow-repeat"></i> Owner Changed</span>';
            }

            let warning = '';
            if (r.opted_out === 1 || r.opted_out === true) warning += ' <i class="bi bi-slash-circle text-rose-600 ms-1" title="Opted Out in Salesforce"></i>';
            if (r.consent_status !== 'valid') warning += ' <i class="bi bi-exclamation-triangle text-amber-600 ms-1" title="GDPR Non-compliant"></i>';

            const emailText = r.email ? ` &bull; <span class="text-indigo-600 font-monospace" style="font-size: 0.775rem;">${escapeHtml(r.email)}</span>` : '';
            const companyText = r.company ? ` &bull; <span class="text-zinc-600">${escapeHtml(r.company)}</span>` : '';
            const ownerVal = r.owner_name || r.Custom_Owner__c || r.custom_owner || 'None';
            const leadTypeVal = r.Lead_Type__c || r.lead_type || 'None';
            const cntVal = r.MailingCountry || r.Country_Custom__c || r.country || 'None';
            const detailsText = `<div class="text-zinc-500 mt-0.5" style="font-size: 0.74rem;">Type: <span class="text-zinc-800 fw-medium">${escapeHtml(leadTypeVal)}</span> &bull; Country: <span class="text-zinc-800 fw-medium">${escapeHtml(cntVal)}</span></div>`;

            html += `
                <li class="list-group-item d-flex align-items-center py-2.5 px-3 recipient-row" data-id="${r.id}">
                    <input class="form-check-input me-3 rec-checkbox mt-0" type="checkbox" value="${r.id}" ${isChecked} onchange="handleSelect(this)">
                    <div style="font-size: 0.8125rem;" class="flex-grow-1">
                        <div class="fw-semibold text-zinc-900">${typeBadge}${escapeHtml(r.name || ((r.first_name || '') + ' ' + (r.last_name || '')).trim() || r.email || 'Unnamed Record')}${companyText}${emailText}${vBadge}${warning}</div>
                        ${detailsText}
                    </div>
                </li>
            `;
        });
        list.innerHTML = html;
    }

    function filterRecipients() {
        if (recipientSearchDebounceTimer) {
            clearTimeout(recipientSearchDebounceTimer);
            recipientSearchDebounceTimer = null;
        }
        loadRecipients(false);
    }

    function debouncedFilterRecipients() {
        if (recipientSearchDebounceTimer) {
            clearTimeout(recipientSearchDebounceTimer);
        }
        recipientSearchDebounceTimer = setTimeout(() => {
            recipientSearchDebounceTimer = null;
            loadRecipients(false);
        }, 300);
    }

    function toggleSelectAll(select) {
        const checkboxes = document.querySelectorAll('.rec-checkbox:not(.d-none)');
        checkboxes.forEach(cb => {
            cb.checked = select;
            if (select) {
                selectedRecords.add(String(cb.value));
            } else {
                selectedRecords.delete(String(cb.value));
            }
        });
        if (!select) {
            selectedRecords.clear();
        }
        if (recipientMethod === 'crm') {
            document.getElementById('selected-count').innerText = `${selectedRecords.size} Selected`;
        }
        updateRecipientPaginationBar();
    }

    function handleSelect(cb) {
        if (cb.checked) {
            selectedRecords.add(String(cb.value));
        } else {
            selectedRecords.delete(String(cb.value));
        }
        if (recipientMethod === 'crm') {
            document.getElementById('selected-count').innerText = `${selectedRecords.size} Selected`;
        }
    }

    function runPreSendValidation() {
        let payload = {
            source_mode: @json($isPasteMode ? 'bulk' : 'crm')
        };

        if (recipientMethod === 'crm') {
            if (selectedRecords.size === 0) {
                alert("Please select at least one Salesforce recipient first.");
                return;
            }
            payload.recipient_ids = Array.from(selectedRecords);
            payload.selected_buyer_sellers = Array.from(document.querySelectorAll('.filter-owner-checkbox:checked')).map(cb => cb.value);
            payload.selected_lead_types = Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked')).map(cb => cb.value);
            payload.selected_countries = Array.from(document.querySelectorAll('.filter-country-checkbox:checked')).map(cb => cb.value);
        } else {
            const pastedEl = document.getElementById('pasted-emails');
            const pastedText = pastedEl ? pastedEl.value : '';
            const emails = pastedText.split(/[\n,]+/).map(e => e.trim()).filter(e => e.length > 0);
            if (emails.length === 0) {
                alert("Please paste email addresses first.");
                return;
            }
            payload.recipient_emails = emails;
        }

        fetch('/api/campaign/validate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                alert(data.error || `Authorization or validation error (HTTP ${res.status}).`);
                return;
            }
            document.getElementById('sum-selected').innerText = data.total_selected;
            document.getElementById('sum-approved').innerText = data.total_approved;
            document.getElementById('sum-blocked').innerText = data.total_blocked;
            document.getElementById('sum-duplicates').innerText = data.duplicates.length;

            const diffOwnerCount = (data.blocked_by_reason["DIFFERENT_OWNER"] || []).length;
            const optOutCount = (data.blocked_by_reason["EMAIL_OPT_OUT"] || []).length;
            const spamCount = (data.blocked_by_reason["GLOBAL_SUPPRESSION"] || []).length;

            const sumOwnerEl = document.getElementById('sum-owner-blocked');
            if (sumOwnerEl) sumOwnerEl.innerText = diffOwnerCount;
            const sumOptoutEl = document.getElementById('sum-optout-blocked');
            if (sumOptoutEl) sumOptoutEl.innerText = optOutCount;
            const sumSpamEl = document.getElementById('sum-spam-blocked');
            if (sumSpamEl) sumSpamEl.innerText = spamCount;

            document.getElementById('val-badge-total').innerText = `${data.total_approved} Deliverable`;

            const errList = document.getElementById('validation-error-list');
            let errHtml = '';

            data.duplicates.forEach(d => {
                errHtml += `
                    <li class="list-group-item d-flex justify-content-between align-items-center py-1.5 px-3 text-danger border-light-subtle" style="font-size: 0.78rem;">
                        <span><span class="badge bg-secondary-soft me-1">${escapeHtml(d.record_type || 'Raw')}</span><strong>${escapeHtml(d.name || d.email)}</strong> (${escapeHtml(d.email)})</span>
                        <span class="badge bg-danger-soft text-danger fw-semibold" style="font-size: 0.7rem; padding: 0.2rem 0.5rem;">Duplicate Entry</span>
                    </li>
                `;
            });

            const reasonLabels = {
                "EMAIL_OPT_OUT": "Salesforce Email Opt-Out (HasOptedOutOfEmail)",
                "GLOBAL_SUPPRESSION": "Global Suppression List",
                "DIFFERENT_OWNER": "Salesforce Ownership Check Failed (Wrong Owner)",
                "INVALID_EMAIL": "Invalid Email Address",
                "INACTIVE_RECORD": "Inactive Record Status",
                "MISSING_CONSENT": "GDPR Compliance Check Failed"
            };

            for (const [reason, list] of Object.entries(data.blocked_by_reason)) {
                list.forEach(r => {
                    const typeLabel = r.record_type ? `<span class="badge bg-secondary-soft me-1">${escapeHtml(r.record_type)}</span>` : '';
                    const vStatusLabel = (r.owner_verification_status && r.owner_verification_status !== 'unverified') ? `<span class="badge bg-light text-muted ms-1">${escapeHtml(r.owner_verification_status)}</span>` : '';
                    errHtml += `
                        <li class="list-group-item d-flex justify-content-between align-items-center py-1.5 px-3 text-danger border-light-subtle" style="font-size: 0.78rem;">
                            <span>${typeLabel}<strong>${escapeHtml(r.name || r.email)}</strong> (${escapeHtml(r.email)})${vStatusLabel}</span>
                            <span class="badge bg-danger-soft text-danger fw-semibold" style="font-size: 0.7rem; padding: 0.2rem 0.5rem;">${reasonLabels[reason] || reason}</span>
                        </li>
                    `;
                });
            }

            if (errHtml === '') {
                errHtml = '<li class="list-group-item text-center text-success py-2">All recipients are fully compliant and authorized! No blocks.</li>';
            }

            errList.innerHTML = errHtml;

            const btnSubmit = document.getElementById('btn-submit-send');
            if (data.total_approved === 0) {
                btnSubmit.disabled = true;
                btnSubmit.className = 'btn btn-secondary';
            } else {
                btnSubmit.disabled = false;
                btnSubmit.className = 'btn btn-primary';
            }

            const valCard = document.getElementById('validation-summary-card');
            valCard.classList.remove('d-none');
            valCard.scrollIntoView({ behavior: 'smooth' });
        })
        .catch(err => console.error("Validation error:", err));
    }

    function hideValidationSummary() {
        document.getElementById('validation-summary-card').classList.add('d-none');
    }

    function submitCampaign() {
        const subject = document.getElementById('subject').value;
        const sendingDomainEl = document.getElementById('sending-domain');
        const sending_domain = (sendingDomainEl && sendingDomainEl.value) ? sendingDomainEl.value : '{{ config('pabbly.sending_domain', 'mailer-b2bexportsllc.com') }}';
        const fromAddressEl = document.getElementById('from-address');
        const from_address = (fromAddressEl && fromAddressEl.value.trim()) ? fromAddressEl.value.trim() : '{{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}';
        const replyToEl = document.getElementById('reply-to');
        const defaultUserReplyTo = @json(trim(Auth::user()->email ?? session('email', config('pabbly.reply_to', 'support@b2bexportsllc.com'))));
        const reply_to = (replyToEl && replyToEl.value.trim()) ? replyToEl.value.trim() : defaultUserReplyTo;
        const body = getCampaignBodyContent();
        const scheduled_at = document.getElementById('schedule-datetime').value || null;
        const scheduled_timezone = document.getElementById('schedule-timezone')?.value || 'America/New_York';
        const templateId = document.getElementById('template-select').value || null;
        const signatureId = document.getElementById('signature-select').value || null;

        if (!subject || !body) {
            alert("Please provide both subject and body for the email.");
            return;
        }

        let bodyPayload;
        let reqHeaders = { 'Accept': 'application/json' };
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta) {
            reqHeaders['X-CSRF-TOKEN'] = csrfMeta.getAttribute('content');
        }

        if (attachedRawFiles.length > 0) {
            const formData = new FormData();
            formData.append('subject', subject);
            formData.append('source_mode', @json($isPasteMode ? 'bulk' : 'crm'));
            formData.append('sending_domain', sending_domain);
            formData.append('from_address', from_address);
            formData.append('reply_to', reply_to);
            formData.append('body', body);
            if (scheduled_at) {
                formData.append('scheduled_at', scheduled_at);
                formData.append('scheduled_timezone', scheduled_timezone);
            }
            if (templateId) formData.append('template_id', templateId);
            if (signatureId) formData.append('signature_id', signatureId);

            if (recipientMethod === 'crm') {
                const recipient_ids = Array.from(selectedRecords);
                if (recipient_ids.length === 0) {
                    alert("Please select recipients.");
                    return;
                }
                recipient_ids.forEach(id => formData.append('recipient_ids[]', id));
                Array.from(document.querySelectorAll('.filter-owner-checkbox:checked')).forEach(cb => formData.append('selected_buyer_sellers[]', cb.value));
                Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked')).forEach(cb => formData.append('selected_lead_types[]', cb.value));
                Array.from(document.querySelectorAll('.filter-country-checkbox:checked')).forEach(cb => formData.append('selected_countries[]', cb.value));
            } else {
                const pastedText = document.getElementById('pasted-emails').value;
                const emails = pastedText.split(/[\n,]+/).map(e => e.trim()).filter(e => e.length > 0);
                if (emails.length === 0) {
                    alert("Please paste email addresses.");
                    return;
                }
                emails.forEach(email => formData.append('recipient_emails[]', email));
            }

            attachedRawFiles.forEach(file => {
                formData.append('attachment_files[]', file);
            });
            attachedFilesList.forEach(name => {
                formData.append('attachments[]', name);
            });

            bodyPayload = formData;
        } else {
            reqHeaders['Content-Type'] = 'application/json';
            const payload = {
                subject,
                source_mode: @json($isPasteMode ? 'bulk' : 'crm'),
                sending_domain,
                from_address,
                reply_to,
                body,
                attachments: attachedFilesList,
                scheduled_at: scheduled_at,
                scheduled_timezone: scheduled_at ? scheduled_timezone : null,
                template_id: templateId,
                signature_id: signatureId
            };

            if (recipientMethod === 'crm') {
                const recipient_ids = Array.from(selectedRecords);
                if (recipient_ids.length === 0) {
                    alert("Please select recipients.");
                    return;
                }
                payload.recipient_ids = recipient_ids;
                payload.selected_buyer_sellers = Array.from(document.querySelectorAll('.filter-owner-checkbox:checked')).map(cb => cb.value);
                payload.selected_lead_types = Array.from(document.querySelectorAll('.filter-lead-type-checkbox:checked')).map(cb => cb.value);
                payload.selected_countries = Array.from(document.querySelectorAll('.filter-country-checkbox:checked')).map(cb => cb.value);
            } else {
                const pastedText = document.getElementById('pasted-emails').value;
                const emails = pastedText.split(/[\n,]+/).map(e => e.trim()).filter(e => e.length > 0);
                if (emails.length === 0) {
                    alert("Please paste email addresses.");
                    return;
                }
                payload.recipient_emails = emails;
            }

            bodyPayload = JSON.stringify(payload);
        }

        fetch('/api/campaign/send', {
            method: 'POST',
            headers: reqHeaders,
            body: bodyPayload
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.success) {
                if (data.status === 'pending_approval') {
                    let msg = '✅ Campaign submitted successfully!\n\n'
                        + '⏳ PENDING MANAGER APPROVAL\n\n'
                        + 'Your campaign has been placed on hold. No emails will be sent until your manager reviews and approves it.\n\n'
                        + 'You will be redirected to the campaign status page where you can track its approval progress.';

                    if (data.warning) {
                        msg += '\n\n⚠️ WARNING: ' + data.warning;
                    }

                    alert(msg);
                }
                window.location.href = `/campaign/${data.campaign_id}`;
            } else {
                let errorMsg = data.error || data.message || "Failed to submit campaign.";
                if (data.errors && typeof data.errors === 'object') {
                    errorMsg += '\n\n' + Object.values(data.errors).flat().join('\n');
                }
                alert(errorMsg);
            }
        })
        .catch(err => {
            console.error("Error creating campaign:", err);
            alert("Network error while submitting campaign: " + err.message);
        });
    }

    // --- Dynamic Personalization Merge Fields ---
    function insertMergeField(fieldTag) {
        if (currentEditorMode === 'html') {
            const ta = document.getElementById('html-source-editor');
            if (ta) {
                const start = ta.selectionStart || 0;
                const end = ta.selectionEnd || 0;
                const val = ta.value;
                ta.value = val.substring(0, start) + fieldTag + val.substring(end);
                ta.selectionStart = ta.selectionEnd = start + fieldTag.length;
                ta.focus();
            }
        } else if (currentEditorMode === 'preview') {
            setEditorMode('html');
            insertMergeField(fieldTag);
        } else {
            if (!quill) return;
            quill.focus();
            const range = quill.getSelection(true);
            const index = range ? range.index : quill.getLength();
            quill.insertText(index, fieldTag, 'user');
            quill.setSelection(index + fieldTag.length, 'user');
        }
    }

    // --- Template Management ---
    let savedTemplates = [];
    let savedSignatures = [];

    function loadTemplates() {
        fetch('/api/templates')
            .then(res => res.json())
            .then(data => {
                savedTemplates = data || [];
                const select = document.getElementById('template-select');
                select.innerHTML = '<option value="">-- No Template Selected --</option>';
                savedTemplates.forEach(t => {
                    const opt = document.createElement('option');
                    opt.value = t.id;
                    opt.textContent = t.name + (t.is_default ? ' (Default)' : '');
                    select.appendChild(opt);
                });
                onTemplateSelectionChange();
            })
            .catch(err => console.error("Error loading templates:", err));
    }

    function onTemplateSelectionChange() {
        const id = document.getElementById('template-select').value;
        const hasSelection = Boolean(id);
        const btnApply = document.getElementById('btn-apply-template');
        const btnPreview = document.getElementById('btn-preview-template');
        const btnEdit = document.getElementById('btn-edit-template');
        const btnDelete = document.getElementById('btn-delete-template');

        if (btnApply) btnApply.disabled = !hasSelection;
        if (btnPreview) btnPreview.disabled = !hasSelection;
        if (btnEdit) btnEdit.disabled = !hasSelection;
        if (btnDelete) btnDelete.disabled = !hasSelection;
    }

    function loadSelectedTemplate() {
        const select = document.getElementById('template-select');
        const id = select.value;
        if (!id) return;
        const tmpl = savedTemplates.find(t => t.id == id);
        if (tmpl) {
            document.getElementById('subject').value = tmpl.subject || '';
            const bodyContent = tmpl.body || '';

            // Store unmodified pristine HTML in the HTML source editor
            const htmlEditor = document.getElementById('html-source-editor');
            if (htmlEditor) {
                htmlEditor.value = bodyContent;
            }

            // Check if template contains HTML tables or rich marketing layout
            const isTableTemplate = /<table|<tbody|<tr|<td|<style|<div style=|max-width/i.test(bodyContent);

            if (isTableTemplate) {
                // DO NOT feed complex tables into Quill, as Quill strips/mutates nested tables!
                // Switch directly to HTML Source mode to keep the template 100% intact:
                setEditorMode('html');
                const prevBox = document.getElementById('editor-live-preview-box');
                if (prevBox) prevBox.innerHTML = bodyContent;
            } else {
                if (quill) {
                    quill.root.innerHTML = bodyContent;
                }
                setEditorMode('visual');
            }
        }
    }

    function previewSelectedTemplate() {
        const id = document.getElementById('template-select').value;
        if (!id) return;
        const tmpl = savedTemplates.find(t => t.id == id);
        if (tmpl) {
            document.getElementById('prev_tmpl_name').textContent = tmpl.name;
            document.getElementById('prev_tmpl_subject').textContent = tmpl.subject;
            document.getElementById('prev_tmpl_body').innerHTML = tmpl.body;
            const modalEl = document.getElementById('templatePreviewModal');
            if (modalEl) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            }
        }
    }

    function applyPreviewedTemplate() {
        loadSelectedTemplate();
        const modalEl = document.getElementById('templatePreviewModal');
        if (modalEl) {
            const modal = bootstrap.Modal.getInstance(modalEl);
            if (modal) modal.hide();
        }
    }

    function openCreateTemplateModal() {
        document.getElementById('tmpl_modal_id').value = '';
        document.getElementById('templateModalLabel').innerHTML = '<i class="bi bi-journal-bookmark-fill text-primary me-2"></i> Create Email Template';
        document.getElementById('tmpl_modal_name').value = '';
        document.getElementById('tmpl_modal_subject').value = (document.getElementById('subject') ? document.getElementById('subject').value : '');
        document.getElementById('tmpl_modal_body').value = getCampaignBodyContent();
        
        const modalEl = document.getElementById('templateModal');
        if (modalEl) {
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            modal.show();
        }
    }

    function openEditTemplateModal() {
        const id = document.getElementById('template-select').value;
        if (!id) return;
        const tmpl = savedTemplates.find(t => t.id == id);
        if (!tmpl) return;

        document.getElementById('tmpl_modal_id').value = tmpl.id;
        document.getElementById('templateModalLabel').innerHTML = '<i class="bi bi-pencil-square text-primary me-2"></i> Edit Email Template';
        document.getElementById('tmpl_modal_name').value = tmpl.name;
        document.getElementById('tmpl_modal_subject').value = tmpl.subject;
        document.getElementById('tmpl_modal_body').value = tmpl.body;

        const modalEl = document.getElementById('templateModal');
        if (modalEl) {
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            modal.show();
        }
    }

    function copyEditorContentToTemplateModal() {
        document.getElementById('tmpl_modal_subject').value = (document.getElementById('subject') ? document.getElementById('subject').value : '');
        document.getElementById('tmpl_modal_body').value = getCampaignBodyContent();
    }

    function saveTemplateFromModal() {
        const id = document.getElementById('tmpl_modal_id').value;
        const name = document.getElementById('tmpl_modal_name').value.trim();
        const subject = document.getElementById('tmpl_modal_subject').value.trim();
        const body = document.getElementById('tmpl_modal_body').value.trim();

        if (!name || !subject || !body) {
            alert("Name, Subject, and Body are all required.");
            return;
        }

        const url = id ? `/api/templates/${id}` : '/api/templates';
        const method = id ? 'PUT' : 'POST';

        fetch(url, {
            method: method,
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name, subject, body })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const modalEl = document.getElementById('templateModal');
                if (modalEl) {
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                }
                loadTemplates();
                setTimeout(() => {
                    const targetId = data.template_id || (data.template && data.template.id);
                    if (targetId) {
                        const select = document.getElementById('template-select');
                        if (select) {
                            select.value = targetId;
                            onTemplateSelectionChange();
                        }
                    }
                }, 400);
            } else {
                alert(data.error || "Failed to save template.");
            }
        })
        .catch(err => alert("Error saving template: " + err.message));
    }

    function saveAsTemplate() {
        openCreateTemplateModal();
    }

    function deleteSelectedTemplate() {
        const select = document.getElementById('template-select');
        const id = select.value;
        if (!id) {
            alert("Please select a template to delete.");
            return;
        }
        if (!confirm("Are you sure you want to permanently delete this template?")) {
            return;
        }
        fetch(`/api/templates/${id}`, { method: 'DELETE' })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert("Template deleted successfully!");
                    loadTemplates();
                } else {
                    alert(data.error || "Failed to delete template.");
                }
            })
            .catch(err => console.error("Error deleting template:", err));
    }

    // --- Signatures Management ---
    function loadSignatures() {
        fetch('/api/signatures')
            .then(res => res.json())
            .then(data => {
                savedSignatures = data || [];
                const select = document.getElementById('signature-select');
                select.innerHTML = '<option value="">-- No Signature Selected --</option>';
                let defaultSigId = null;

                savedSignatures.forEach(s => {
                    const opt = document.createElement('option');
                    opt.value = s.id;
                    opt.textContent = s.name + (s.is_default ? ' (Default)' : '');
                    if (s.is_default) {
                        defaultSigId = s.id;
                    }
                    select.appendChild(opt);
                });

                if (defaultSigId) {
                    select.value = defaultSigId;
                }
                onSignatureSelectionChange();
            })
            .catch(err => console.error("Error loading signatures:", err));
    }

    function onSignatureSelectionChange() {
        const id = document.getElementById('signature-select').value;
        const hasSelection = Boolean(id);
        const btnInsert = document.getElementById('btn-insert-sig');
        const btnPreview = document.getElementById('btn-preview-sig');
        if (btnInsert) btnInsert.disabled = !hasSelection;
        if (btnPreview) btnPreview.disabled = !hasSelection;
    }

    function insertHtmlIntoEditor(htmlContent) {
        if (!htmlContent) return;
        if (currentEditorMode === 'html') {
            const ta = document.getElementById('html-source-editor');
            if (ta) {
                const start = ta.selectionStart || 0;
                const end = ta.selectionEnd || 0;
                const val = ta.value;
                ta.value = val.substring(0, start) + htmlContent + val.substring(end);
                ta.selectionStart = ta.selectionEnd = start + htmlContent.length;
                ta.focus();
            }
        } else if (currentEditorMode === 'preview') {
            setEditorMode('html');
            insertHtmlIntoEditor(htmlContent);
        } else {
            if (!quill) return;
            quill.focus();
            const range = quill.getSelection(true);
            const index = range ? range.index : quill.getLength();
            quill.clipboard.dangerouslyPasteHTML(index, htmlContent, 'user');
        }
    }

    let currentPreviewSig = null;

    function previewSelectedSignature() {
        const id = document.getElementById('signature-select').value;
        if (!id) return;
        const sig = savedSignatures.find(s => s.id == id);
        if (sig) {
            currentPreviewSig = sig;
            document.getElementById('prev_sig_name').textContent = sig.name;
            switchPreviewSigStyle(sig.layout_style || 'saved');
            const modalEl = document.getElementById('signaturePreviewModal');
            if (modalEl) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            }
        }
    }

    function switchPreviewSigStyle(style) {
        if (!currentPreviewSig) return;
        const bodyEl = document.getElementById('prev_sig_body');
        const btnSingle = document.getElementById('btn_prev_style_single');
        const btnBar = document.getElementById('btn_prev_style_bar');
        const btnSaved = document.getElementById('btn_prev_style_saved');

        [btnSingle, btnBar, btnSaved].forEach(b => {
            if (b) {
                b.classList.remove('active', 'btn-secondary');
                b.classList.add('btn-outline-secondary');
            }
        });

        if (style === 'single_line') {
            bodyEl.innerHTML = currentPreviewSig.single_line_html || currentPreviewSig.rendered_html;
            if (btnSingle) {
                btnSingle.classList.add('active', 'btn-secondary');
                btnSingle.classList.remove('btn-outline-secondary');
            }
        } else if (style === 'single_line_bar') {
            bodyEl.innerHTML = currentPreviewSig.single_line_bar_html || currentPreviewSig.rendered_html;
            if (btnBar) {
                btnBar.classList.add('active', 'btn-secondary');
                btnBar.classList.remove('btn-outline-secondary');
            }
        } else {
            bodyEl.innerHTML = currentPreviewSig.rendered_html || currentPreviewSig.content || '';
            if (btnSaved) {
                btnSaved.classList.add('active', 'btn-secondary');
                btnSaved.classList.remove('btn-outline-secondary');
            }
        }
    }

    function insertSelectedSignatureSingleLine() {
        const id = document.getElementById('signature-select').value;
        if (!id) return;
        const sig = savedSignatures.find(s => s.id == id);
        if (sig && sig.single_line_html) {
            insertHtmlIntoEditor(sig.single_line_html);
        } else if (sig) {
            insertHtmlIntoEditor(sig.rendered_html || sig.content || '');
        }
    }

    function insertSelectedSignatureSingleLineBar() {
        const id = document.getElementById('signature-select').value;
        if (!id) return;
        const sig = savedSignatures.find(s => s.id == id);
        if (sig && sig.single_line_bar_html) {
            insertHtmlIntoEditor(sig.single_line_bar_html);
        } else if (sig) {
            insertHtmlIntoEditor(sig.rendered_html || sig.content || '');
        }
    }

    function insertSelectedSignatureTag() {
        const id = document.getElementById('signature-select').value;
        if (!id) return;
        insertMergeField('@{{Signature}}');
    }

    function insertSelectedSignature() {
        const id = document.getElementById('signature-select').value;
        if (!id) return;
        const sig = savedSignatures.find(s => s.id == id);
        if (sig && (sig.layout_style === 'single_line' || sig.layout_style === 'single_line_bar')) {
            if (sig.layout_style === 'single_line_bar') {
                insertSelectedSignatureSingleLineBar();
            } else {
                insertSelectedSignatureSingleLine();
            }
        } else {
            insertSelectedSignatureTag();
        }
    }

    function deleteSelectedSignature() {
        const select = document.getElementById('signature-select');
        const id = select.value;
        if (!id) {
            alert("Please select a signature to delete.");
            return;
        }
        if (!confirm("Are you sure you want to permanently delete this signature?")) {
            return;
        }
        fetch(`/api/signatures/${id}`, { method: 'DELETE' })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert("Signature deleted successfully!");
                    loadSignatures();
                } else {
                    alert(data.error || "Failed to delete signature.");
                }
            })
            .catch(err => console.error("Error deleting signature:", err));
    }

    // --- Live Personalized Email Preview ---
    function openLivePreviewModal() {
        const subject = document.getElementById('subject').value || '(No Subject)';
        const body = getCampaignBodyContent();
        const signatureId = document.getElementById('signature-select').value || null;

        const recSelect = document.getElementById('prev_recipient_select');
        recSelect.innerHTML = '';

        if (selectedRecords.size > 0) {
            const selectedIds = Array.from(selectedRecords);
            const missingIds = selectedIds.filter(id => !loadedRecordsMap.has(String(id))).slice(0, 25);
            const appendOpt = (rec) => {
                const opt = document.createElement('option');
                opt.value = rec.id;
                const rName = rec.name || ((rec.first_name || '') + ' ' + (rec.last_name || '')).trim() || rec.email || 'Unnamed Record';
                opt.textContent = `${rName} (${rec.email || 'No Email'}) [${rec.object_type || 'CRM'}]`;
                recSelect.appendChild(opt);
            };

            selectedIds.slice(0, 50).forEach(id => {
                const rec = loadedRecordsMap.get(String(id)) || allRecords.find(r => String(r.id) === String(id));
                if (rec) appendOpt(rec);
            });

            if (missingIds.length > 0 && recSelect.options.length < 25) {
                const params = new URLSearchParams();
                missingIds.forEach(id => params.append('ids[]', id));
                fetch(`/api/salesforce/recipients?${params.toString()}`)
                    .then(res => res.ok ? res.json() : [])
                    .then(recs => {
                        if (Array.isArray(recs)) {
                            recs.forEach(r => {
                                if (r && r.id !== undefined) {
                                    loadedRecordsMap.set(String(r.id), r);
                                }
                            });
                            const hadDemo = recSelect.options.length === 1 && recSelect.options[0].value === '';
                            if (hadDemo && recs.length > 0) recSelect.innerHTML = '';
                            recs.forEach(appendOpt);
                            refreshLivePreviewModal();
                        }
                    })
                    .catch(() => {});
            }
        }

        if (recSelect.options.length === 0) {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = 'Demo Contact: John Doe (john.doe@example.com)';
            recSelect.appendChild(opt);
        }

        refreshLivePreviewModal();
        const modalEl = document.getElementById('campaignPreviewModal');
        if (modalEl) {
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            modal.show();
        }
    }

    function refreshLivePreviewModal() {
        const subject = document.getElementById('subject').value || '(No Subject)';
        const body = getCampaignBodyContent();
        const signatureId = document.getElementById('signature-select').value || null;
        const recipientId = document.getElementById('prev_recipient_select').value || null;

        document.getElementById('prev_from_field').textContent = document.getElementById('from-address').value || '{{ config('pabbly.from_email', 'contact@mailer-b2bexportsllc.com') }}';
        const defaultUserReplyTo = @json(trim(Auth::user()->email ?? session('email', config('pabbly.reply_to', 'support@b2bexportsllc.com'))));
        const replyToVal = (document.getElementById('reply-to') ? document.getElementById('reply-to').value.trim() : '') || defaultUserReplyTo;
        const prevReplyTo = document.getElementById('prev_reply_to_field');
        if (prevReplyTo) {
            prevReplyTo.textContent = replyToVal;
        }

        fetch('/api/campaign/preview', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                subject: subject,
                body: body,
                signature_id: signatureId,
                recipient_id: recipientId
            })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                document.getElementById('prev_subject_field').textContent = data.resolved_subject;
                document.getElementById('prev_body_field').innerHTML = data.resolved_body;
                document.getElementById('prev_to_field').textContent = (data.recipient.full_name || 'Recipient') + ' <' + (data.recipient.email || '') + '>';
                document.getElementById('prev_rec_email').textContent = data.recipient.email || 'N/A';
                document.getElementById('prev_rec_company').textContent = data.recipient.company || 'N/A';
            }
        })
        .catch(err => console.error("Preview error:", err));
    }

    const timezones = [
        { name: "Atlanta (Georgia, USA) - EST/EDT", tz: "America/New_York" },
        { name: "San Francisco (California, USA) - PST/PDT", tz: "America/Los_Angeles" },
        { name: "London (United Kingdom) - GMT/BST", tz: "Europe/London" },
        { name: "Frankfurt (Germany) - CET/CEST", tz: "Europe/Berlin" },
        { name: "New Delhi (India) - IST", tz: "Asia/Kolkata" },
        { name: "Tokyo (Japan) - JST", tz: "Asia/Tokyo" },
        { name: "Sydney (Australia) - AEST/AEDT", tz: "Australia/Sydney" }
    ];

    function getScheduleDateInTimezone(datetimeStr, timeZone = 'America/New_York') {
        if (!datetimeStr || !datetimeStr.includes('T')) {
            return new Date();
        }
        const parts = datetimeStr.split('T');
        const dateParts = parts[0].split('-');
        const timeParts = parts[1].split(':');

        const year = parseInt(dateParts[0], 10);
        const month = parseInt(dateParts[1], 10);
        const day = parseInt(dateParts[2], 10);
        const hour = parseInt(timeParts[0], 10);
        const minute = parseInt(timeParts[1], 10);

        const tzFormatter = new Intl.DateTimeFormat('en-US', {
            timeZone: timeZone || 'America/New_York',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23'
        });

        const getZonedAsUtcMs = (utcMs) => {
            const p = {};
            tzFormatter.formatToParts(new Date(utcMs)).forEach(part => {
                if (part.type !== 'literal') p[part.type] = parseInt(part.value, 10);
            });
            return Date.UTC(p.year, p.month - 1, p.day, p.hour % 24, p.minute, p.second || 0);
        };

        const targetWallUtcMs = Date.UTC(year, month - 1, day, hour, minute, 0);
        let candidateMs = targetWallUtcMs;
        for (let i = 0; i < 2; i++) {
            const diff = getZonedAsUtcMs(candidateMs) - candidateMs;
            candidateMs = targetWallUtcMs - diff;
        }
        return new Date(candidateMs);
    }

    function getAtlantaDate(datetimeStr) {
        return getScheduleDateInTimezone(datetimeStr, 'America/New_York');
    }

    function updateSchedulePreview() {
        const dtInput = document.getElementById('schedule-datetime');
        const tzSelect = document.getElementById('schedule-timezone');
        const noteEl = document.getElementById('schedule-preview-note');
        if (!dtInput || !noteEl) return;

        const val = dtInput.value;
        if (!val) {
            noteEl.classList.add('d-none');
            noteEl.textContent = '';
            return;
        }

        const tz = tzSelect ? tzSelect.value : 'America/New_York';
        const utcDate = getScheduleDateInTimezone(val, tz);
        const localStr = utcDate.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
        const utcStr = utcDate.toLocaleString('en-US', { timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short' });

        noteEl.textContent = `Dispatch time: ${localStr} (Your Local) • ${utcStr} UTC`;
        noteEl.classList.remove('d-none');
    }

    function initScheduleTimezoneSelector() {
        const tzSelect = document.getElementById('schedule-timezone');
        if (!tzSelect) return;
        try {
            const localTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (localTz && !Array.from(tzSelect.options).some(opt => opt.value === localTz)) {
                const opt = document.createElement('option');
                opt.value = localTz;
                opt.textContent = `Local (${localTz})`;
                tzSelect.appendChild(opt);
            }
        } catch (e) {}
    }

    function showTimezoneChecker() {
        const datetimeInput = document.getElementById('schedule-datetime').value;
        if (!datetimeInput) {
            alert("Please select a scheduled date and time first.");
            return;
        }

        const selectedTz = document.getElementById('schedule-timezone')?.value || 'America/New_York';
        const utcDate = getScheduleDateInTimezone(datetimeInput, selectedTz);

        document.getElementById('tz-atlanta-input-label').innerText = new Date(utcDate).toLocaleString('en-US', {
            timeZone: selectedTz,
            dateStyle: 'medium',
            timeStyle: 'short'
        }) + ` (${selectedTz})`;

        const tbody = document.getElementById('timezone-conversion-table-body');
        let html = '';
        timezones.forEach(tzInfo => {
            const timeStr = utcDate.toLocaleString('en-US', {
                timeZone: tzInfo.tz,
                dateStyle: 'medium',
                timeStyle: 'short'
            });
            html += `
                <tr>
                    <td class="fw-semibold text-slate-800">${escapeHtml(tzInfo.name)}</td>
                    <td class="text-secondary">${escapeHtml(timeStr)}</td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

        const tzModal = new bootstrap.Modal(document.getElementById('timezoneModal'));
        tzModal.show();
    }

    function escapeHtml(text) {
        return text
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    window.onload = function() {
        initScheduleTimezoneSelector();
        loadSendingDomains();
        @if(!$isPasteMode && $canCreateCampaignMode)
        loadRecipients();
        loadLeadPicklists();
        loadContactPicklists();
        @endif
        loadTemplates();
        loadSignatures();

        if (recipientMethod === 'paste') {
            updatePastedCount();
            initCsvDropzone();
        }

        // Prevent closing of bootstrap dropdowns when clicking checkboxes inside them
        document.querySelectorAll('.dropdown-menu').forEach(menu => {
            menu.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        });

        // Autofocus dropdown search input on open
        ['btn-filter-owner', 'btn-filter-lead-type', 'btn-filter-country'].forEach(btnId => {
            const btn = document.getElementById(btnId);
            if (btn && btn.parentElement) {
                btn.parentElement.addEventListener('shown.bs.dropdown', function () {
                    const searchInput = this.querySelector('input[type="text"]');
                    if (searchInput) {
                        searchInput.focus();
                    }
                });
            }
        });
    };
</script>
@endsection