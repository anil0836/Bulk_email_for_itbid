@extends('layouts.app')

@section('extra_head')

<!-- Leaflet Maps CSS -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<style>
    #geo-map {
        height: 380px;
        border-radius: var(--radius-card);
        z-index: 10;
        border: 1px solid var(--border-color);
    }

    .stat-card {
        background: #ffffff;
        border: 1px solid var(--border-color) !important;
        border-radius: var(--radius-card) !important;
        transition: all 0.15s ease-out;
        cursor: pointer;
    }

    .stat-card:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 12px -2px rgba(0, 0, 0, 0.05);
        border-color: #d4d4d8 !important;
    }

    .stat-label {
        font-size: 0.68rem;
        font-weight: 600;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        color: var(--text-secondary);
        margin-bottom: 0.25rem;
    }

    .stat-value {
        font-size: 1.45rem;
        font-weight: 700;
        letter-spacing: -0.03em;
        color: #09090b;
        line-height: 1.2;
    }

    .stat-card--bounce {
        cursor: default;
    }

    .stat-main-btn:focus-visible,
    .bounce-dropdown-toggle:focus-visible,
    .bounce-chip:focus-visible {
        outline: 2px solid var(--primary-color, #4f46e5);
        outline-offset: 2px;
        border-radius: 4px;
    }

    .bounce-dropdown-toggle {
        min-width: 26px;
        min-height: 26px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.72rem;
    }

    .bounce-chip {
        min-height: 24px;
        display: inline-flex;
        align-items: center;
        gap: 2px;
        font-size: 0.7rem;
        line-height: 1.1;
    }
</style>
@endsection

@section('page_title', 'Outbound Campaign Dashboard')

@section('content')
<div class="container-fluid px-0">

    <!-- Filters & Actions Header Bar (Stripe / Linear style) -->
    <div class="card mb-4">
        <div class="card-body py-3 px-4">
            <div class="row align-items-end g-3">
                <div class="col-md-2">
                    <label class="form-label mb-1">Start Date</label>
                    <input type="date" id="start-date" class="form-control">
                </div>
                <div class="col-md-2">
                    <label class="form-label mb-1">End Date</label>
                    <input type="date" id="end-date" class="form-control">
                </div>
                @php
                $dashUser = Auth::user() ?: \App\Models\User::find(session('user_id'));
                $canFilterTeam = $dashUser && ($dashUser->isAdminRole() || in_array($dashUser->effectiveRoleSlug(), ['manager', 'line_manager'], true) || $dashUser->isTeamManager());
                @endphp
                @if($canFilterTeam)
                <div class="col-md-3" id="team-member-col">
                    <label class="form-label mb-1">Team Member</label>
                    <select id="filter-user" class="form-select" onchange="onTeamMemberChange()">
                        <option value="">All Team Members</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label mb-1">Campaign Filter</label>
                    <select id="filter-campaign" class="form-select">
                        <option value="">All Campaigns</option>
                    </select>
                </div>
                @else
                <div class="col-md-4">
                    <label class="form-label mb-1">Campaign Filter</label>
                    <select id="filter-campaign" class="form-select">
                        <option value="">All Campaigns</option>
                    </select>
                </div>
                @endif
                <div
                    class="{{ $canFilterTeam ? 'col-md-1' : 'col-md-2' }}">
                    <button class="btn btn-primary w-100" id="btn-filter" onclick="loadDashboardData()"
                        title="Apply Filter">
                        <i class="bi bi-funnel"></i>
                    </button>
                </div>
                <div
                    class="{{ $canFilterTeam ? 'col-md-1' : 'col-md-2' }}">
                    <button class="btn btn-outline-secondary w-100" id="btn-clear" onclick="clearFilters()"
                        title="Reset Filter" aria-label="Reset Filters">
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3 pt-2" style="border-top: 1px solid var(--border-color); font-size: 0.78rem;">
                <div class="text-muted" id="bounce-sync-status" aria-live="polite">
                    Pabbly API bounce sync ready.
                </div>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-sync-bounces" onclick="syncPabblyBounces()">
                    <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Sync Bounces from Pabbly
                </button>
            </div>
        </div>
    </div>

    <!-- Quick Stats Grid (Row 1: Delivery Lifecycle - 6 Cards) -->
    <div class="row row-cols-2 row-cols-sm-3 row-cols-lg-6 g-3 mb-3">
        <!-- Stat 0: Total Email Triggered -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('triggered')">
                <div class="stat-label">Email Triggered</div>
                <div class="stat-value text-sky-600" style="color: #0284c7;" id="stat-triggered">0</div>
            </div>
        </div>
        <!-- Stat 1: Total Sent -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('total')">
                <div class="stat-label">Total Sent</div>
                <div class="stat-value" id="stat-sent">0</div>
            </div>
        </div>
        <!-- Stat 2: Delivered -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('delivered')">
                <div class="stat-label">Delivered</div>
                <div class="stat-value text-emerald-600" style="color: #059669;" id="stat-delivered">0</div>
            </div>
        </div>
        <!-- Stat 3: Opened Emails -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('opened')">
                <div class="stat-label">Opened Emails</div>
                <div class="stat-value text-indigo-600" style="color: #4f46e5;" id="stat-opened-count">0</div>
            </div>
        </div>
        <!-- Stat 4: Bounced (with Hard / Soft Bounce breakdown dropdown) -->
        <div class="col">
            <div class="card stat-card stat-card--bounce h-100 p-3">
                <div class="d-flex align-items-start justify-content-between gap-1">
                    <button type="button"
                        class="btn btn-link p-0 text-start text-decoration-none flex-grow-1 stat-main-btn"
                        onclick="openRecipientListModal('bounce')"
                        aria-label="View all bounced recipients">
                        <span class="stat-label d-block">Bounced</span>
                        <span class="stat-value d-block text-rose-600" style="color: #e11d48;" id="stat-bounced">0</span>
                    </button>
                    <div class="dropdown">
                        <button type="button"
                            class="btn btn-sm btn-outline-secondary py-0 px-1 bounce-dropdown-toggle"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                            aria-label="Hard and soft bounce breakdown">
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="min-width: 195px; font-size: 0.82rem;">
                            <li>
                                <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" onclick="openRecipientListModal('bounce')">
                                    <span><i class="bi bi-arrow-return-left me-1.5" style="color: #e11d48;" aria-hidden="true"></i>All Bounced</span>
                                    <span class="fw-semibold" id="menu-stat-bounced">0</span>
                                </button>
                            </li>
                            <li>
                                <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" onclick="openRecipientListModal('hard_bounce')">
                                    <span><i class="bi bi-x-octagon me-1.5" style="color: #e11d48;" aria-hidden="true"></i>Hard Bounce</span>
                                    <span class="fw-semibold" style="color: #e11d48;" id="menu-stat-hard-bounced">0</span>
                                </button>
                            </li>
                            <li>
                                <button type="button" class="dropdown-item d-flex justify-content-between align-items-center gap-3" onclick="openRecipientListModal('soft_bounce')">
                                    <span><i class="bi bi-exclamation-triangle me-1.5" style="color: #d97706;" aria-hidden="true"></i>Soft Bounce</span>
                                    <span class="fw-semibold" style="color: #d97706;" id="menu-stat-soft-bounced">0</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
                <div class="d-flex align-items-center flex-wrap gap-2 mt-1">
                    <button type="button" class="btn btn-link p-0 text-decoration-none bounce-chip" style="color: #e11d48;" onclick="openRecipientListModal('hard_bounce')">
                        Hard: <span class="fw-semibold" id="stat-hard-bounced">0</span>
                    </button>
                    <span class="text-muted" aria-hidden="true" style="font-size: 0.7rem;">&middot;</span>
                    <button type="button" class="btn btn-link p-0 text-decoration-none bounce-chip" style="color: #d97706;" onclick="openRecipientListModal('soft_bounce')">
                        Soft: <span class="fw-semibold" id="stat-soft-bounced">0</span>
                    </button>
                </div>
            </div>
        </div>
        <!-- Stat 5: Undelivered -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('failed')">
                <div class="stat-label">Undelivered</div>
                <div class="stat-value text-amber-600" style="color: #d97706;" id="stat-undelivered">0</div>
            </div>
        </div>
    </div>

    <div class="row row-cols-2 row-cols-sm-3 row-cols-lg-5 g-3 mb-4">
        <!-- Stat 6: Spam -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('spam')">
                <div class="stat-label">Spam</div>
                <div class="stat-value text-zinc-700" id="stat-spam">0</div>
            </div>
        </div>
        <!-- Stat 7: Number of Unsubscribe -->
        <div class="col">
            <div class="card stat-card h-100 p-3" onclick="openRecipientListModal('unsubscribed')">
                <div class="stat-label">Number of Unsubscribe</div>
                <div class="stat-value text-rose-600" style="color: #e11d48;" id="stat-unsubscribed-count">0</div>
            </div>
        </div>
        <!-- Stat 8: Open Rate -->
        <div class="col">
            <div class="card stat-card h-100 p-3" style="cursor: default;">
                <div class="stat-label">Open Rate</div>
                <div class="stat-value text-zinc-900" id="stat-openrate">0.00%</div>
            </div>
        </div>
        <!-- Stat 9: Click Rate -->
        <div class="col">
            <div class="card stat-card h-100 p-3" style="cursor: default;">
                <div class="stat-label">Click Rate</div>
                <div class="stat-value text-zinc-900" id="stat-clickrate">0.00%</div>
            </div>
        </div>
        <!-- Stat 10: Unsubscribed Rate -->
        <div class="col">
            <div class="card stat-card h-100 p-3">
                <div class="stat-label">Unsub Rate</div>
                <div class="stat-value text-zinc-900" id="stat-unsub">0.00%</div>
            </div>
        </div>
    </div>


    <!-- Geolocation Tracking Map Row -->
    <div class="row g-4 mb-4">
        <div class="col-12">
            <div class="card">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span class="fw-semibold text-zinc-900"><i class="bi bi-geo-alt me-1.5 text-zinc-500"></i> Email Delivery & Telemetry Map</span>
                    <div class="d-flex align-items-center flex-wrap gap-2" style="font-size: 0.72rem;">
                        <span class="d-inline-flex align-items-center gap-1 text-zinc-600"><span class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #16a34a;"></span> Delivered/Sent</span>
                        <span class="d-inline-flex align-items-center gap-1 text-zinc-600"><span class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #4f46e5;"></span> Opened</span>
                        <span class="d-inline-flex align-items-center gap-1 text-zinc-600"><span class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #d97706;"></span> Queued</span>
                        <span class="d-inline-flex align-items-center gap-1 text-zinc-600"><span class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #e11d48;"></span> Bounced/Failed</span>
                        <span class="d-inline-flex align-items-center gap-1 text-zinc-600"><span class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #0284c7;"></span> Direct/Pending Geo</span>
                        <span class="badge bg-secondary-soft">Global Dispatch Locations</span>
                    </div>
                </div>
                <div class="card-body p-3">
                    <div id="geo-map"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Detail Breakdown Tables Row -->
    <div class="row g-4 mb-4">
        <!-- Geolocation breakdown -->
        <div class="col-md-5">
            <div class="card h-100">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span class="fw-semibold text-zinc-900"><i class="bi bi-compass me-1.5 text-zinc-500"></i> Top Delivery & Engagement Hubs</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive border-0" style="max-height: 380px;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">City / Region / Country</th>
                                    <th class="text-center">Delivered</th>
                                    <th class="text-center pe-4">Opens</th>
                                </tr>
                            </thead>
                            <tbody id="geo-table-body">
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-4">No delivery geolocation logs
                                        available.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Campaign Progress -->
        <div class="col-md-7">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold text-zinc-900"><i class="bi bi-envelope me-1.5 text-zinc-500"></i> Outbound
                        Campaigns</span>
                    <div class="d-flex align-items-center gap-2">
                        @can('bulk-mail.view')
                        <a href="{{ route('campaign_bulk_view') }}" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-envelope-at"></i> Bulk Email
                        </a>
                        @endcan
                        @can('campaign.create')
                        <a href="{{ route('campaign_create_view') }}" class="btn btn-primary btn-sm">
                            <i class="bi bi-plus-lg"></i> New Campaign
                        </a>
                        @endcan
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive border-0" style="max-height: 380px;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">Campaign Topic</th>
                                    <th>Domain</th>
                                    <th>Dispatched</th>
                                    <th>Status</th>
                                    <th class="text-center pe-4">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="campaigns-table-body">
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">No outbound campaigns
                                        dispatched.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Analytics Breakdown Row -->
    <div class="row g-4 mb-4">
        <!-- Device Breakdown -->
        <div class="col-md-5">
            <div class="card h-100">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span class="fw-semibold text-zinc-900"><i class="bi bi-laptop me-1.5 text-zinc-500"></i> Device
                        Telemetry</span>
                    <span class="badge bg-secondary-soft">User-Agent Parser</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive border-0" style="max-height: 250px;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">Device Category</th>
                                    <th class="text-center pe-4">Opens Count</th>
                                </tr>
                            </thead>
                            <tbody id="device-table-body">
                                <tr>
                                    <td colspan="2" class="text-center text-muted py-4">No device logs available.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Link Clicks Breakdown -->
        <div class="col-md-7">
            <div class="card h-100">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span class="fw-semibold text-zinc-900"><i class="bi bi-link-45deg me-1.5 text-zinc-500"></i> Link
                        Clicks Breakdown</span>
                    <span class="badge bg-secondary-soft">Tracked Clicks</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive border-0" style="max-height: 250px;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">Target Destination URL</th>
                                    <th class="text-center">Unique</th>
                                    <th class="text-center pe-4">Total</th>
                                </tr>
                            </thead>
                            <tbody id="link-clicks-table-body">
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-4">No clicked links recorded.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Recipient List Modal -->
    <div class="modal fade" id="recipientListModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header py-3 px-4" style="border-bottom: 1px solid var(--border-color);">
                    <h6 class="modal-title fw-semibold text-zinc-900" id="recipientModalTitle">Recipient Emails</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"
                        style="font-size: 0.75rem;"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="table-responsive border-0" style="max-height: 400px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr id="recipientModalHeaderRow">
                                    <th scope="col" class="ps-4">Recipient Email</th>
                                    <th scope="col">Campaign Subject</th>
                                    <th scope="col" class="pe-4">Sent Timestamp</th>
                                </tr>
                            </thead>
                            <tbody id="recipientModalTableBody">
                                <!-- Loaded dynamically -->
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>
@endsection

@section('extra_scripts')
<!-- Leaflet Maps JS (async so it never blocks initial dashboard fetch) -->
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" async onload="if (typeof initMap === 'function') initMap();"></script>

<script>
    let myMap = null;
    let markerGroup = null;
    let pendingGeoPayload = null;
    let statsInFlight = false;
    let statsAbortController = null;

    const countryCoords = {
        // North America
        "US": [37.0902, -95.7129],
        "USA": [37.0902, -95.7129],
        "UNITED STATES": [37.0902, -95.7129],
        "UNITED STATES OF AMERICA": [37.0902, -95.7129],
        "CA": [56.1304, -106.3468],
        "CAN": [56.1304, -106.3468],
        "CANADA": [56.1304, -106.3468],
        "MX": [23.6345, -102.5528],
        "MEX": [23.6345, -102.5528],
        "MEXICO": [23.6345, -102.5528],

        // Europe
        "GB": [55.3781, -3.4360],
        "GBR": [55.3781, -3.4360],
        "UK": [55.3781, -3.4360],
        "UNITED KINGDOM": [55.3781, -3.4360],
        "GREAT BRITAIN": [55.3781, -3.4360],
        "DE": [51.1657, 10.4515],
        "DEU": [51.1657, 10.4515],
        "GERMANY": [51.1657, 10.4515],
        "FR": [46.2276, 2.2137],
        "FRA": [46.2276, 2.2137],
        "FRANCE": [46.2276, 2.2137],
        "NL": [52.1326, 5.2913],
        "NLD": [52.1326, 5.2913],
        "NETHERLANDS": [52.1326, 5.2913],
        "ES": [40.4637, -3.7492],
        "ESP": [40.4637, -3.7492],
        "SPAIN": [40.4637, -3.7492],
        "IT": [41.8719, 12.5674],
        "ITA": [41.8719, 12.5674],
        "ITALY": [41.8719, 12.5674],
        "BE": [50.5039, 4.4699],
        "BEL": [50.5039, 4.4699],
        "BELGIUM": [50.5039, 4.4699],
        "IE": [53.1424, -7.6921],
        "IRL": [53.1424, -7.6921],
        "IRELAND": [53.1424, -7.6921],
        "CH": [46.8182, 8.2275],
        "CHE": [46.8182, 8.2275],
        "SWITZERLAND": [46.8182, 8.2275],
        "SE": [60.1282, 18.6435],
        "SWE": [60.1282, 18.6435],
        "SWEDEN": [60.1282, 18.6435],
        "NO": [60.4720, 8.4689],
        "NOR": [60.4720, 8.4689],
        "NORWAY": [60.4720, 8.4689],
        "DK": [56.2639, 9.5018],
        "DNK": [56.2639, 9.5018],
        "DENMARK": [56.2639, 9.5018],
        "PL": [51.9194, 19.1451],
        "POL": [51.9194, 19.1451],
        "POLAND": [51.9194, 19.1451],
        "RU": [61.5240, 105.3188],
        "RUS": [61.5240, 105.3188],
        "RUSSIA": [61.5240, 105.3188],
        "BG": [42.7339, 25.4858],
        "BGR": [42.7339, 25.4858],
        "BULGARIA": [42.7339, 25.4858],
        "PT": [39.3999, -8.2245],
        "PRT": [39.3999, -8.2245],
        "PORTUGAL": [39.3999, -8.2245],
        "AT": [47.5162, 14.5501],
        "AUT": [47.5162, 14.5501],
        "AUSTRIA": [47.5162, 14.5501],
        "CZ": [49.8175, 15.4730],
        "CZE": [49.8175, 15.4730],
        "CZECH REPUBLIC": [49.8175, 15.4730],
        "CZECHIA": [49.8175, 15.4730],
        "RO": [45.9432, 24.9668],
        "ROU": [45.9432, 24.9668],
        "ROMANIA": [45.9432, 24.9668],
        "GR": [39.0742, 21.8243],
        "GRC": [39.0742, 21.8243],
        "GREECE": [39.0742, 21.8243],
        "TR": [38.9637, 35.2433],
        "TUR": [38.9637, 35.2433],
        "TURKEY": [38.9637, 35.2433],
        "UA": [48.3794, 31.1656],
        "UKR": [48.3794, 31.1656],
        "UKRAINE": [48.3794, 31.1656],

        // Asia / Pacific & Middle East
        "IN": [20.5937, 78.9629],
        "IND": [20.5937, 78.9629],
        "INDIA": [20.5937, 78.9629],
        "JP": [36.2048, 138.2529],
        "JPN": [36.2048, 138.2529],
        "JAPAN": [36.2048, 138.2529],
        "AU": [-25.2744, 133.7751],
        "AUS": [-25.2744, 133.7751],
        "AUSTRALIA": [-25.2744, 133.7751],
        "NZ": [-40.9006, 174.8860],
        "NZL": [-40.9006, 174.8860],
        "NEW ZEALAND": [-40.9006, 174.8860],
        "SG": [1.3521, 103.8198],
        "SGP": [1.3521, 103.8198],
        "SINGAPORE": [1.3521, 103.8198],
        "AE": [23.4241, 53.8478],
        "ARE": [23.4241, 53.8478],
        "UAE": [23.4241, 53.8478],
        "UNITED ARAB EMIRATES": [23.4241, 53.8478],
        "PK": [30.3753, 69.3451],
        "PAK": [30.3753, 69.3451],
        "PAKISTAN": [30.3753, 69.3451],
        "VN": [14.0583, 108.2772],
        "VNM": [14.0583, 108.2772],
        "VIETNAM": [14.0583, 108.2772],
        "VIET NAM": [14.0583, 108.2772],
        "TH": [15.8700, 100.9925],
        "THA": [15.8700, 100.9925],
        "THAILAND": [15.8700, 100.9925],
        "MY": [4.2105, 101.9758],
        "MYS": [4.2105, 101.9758],
        "MALAYSIA": [4.2105, 101.9758],
        "ID": [-0.7893, 113.9213],
        "IDN": [-0.7893, 113.9213],
        "INDONESIA": [-0.7893, 113.9213],
        "PH": [12.8797, 121.7740],
        "PHL": [12.8797, 121.7740],
        "PHILIPPINES": [12.8797, 121.7740],
        "CN": [35.8617, 104.1954],
        "CHN": [35.8617, 104.1954],
        "CHINA": [35.8617, 104.1954],
        "HK": [22.3193, 114.1694],
        "HONG KONG": [22.3193, 114.1694],
        "TW": [23.6978, 120.9605],
        "TAIWAN": [23.6978, 120.9605],
        "KR": [35.9078, 127.7669],
        "SOUTH KOREA": [35.9078, 127.7669],
        "SA": [23.8859, 45.0792],
        "SAU": [23.8859, 45.0792],
        "SAUDI ARABIA": [23.8859, 45.0792],
        "QA": [25.3548, 51.1839],
        "QATAR": [25.3548, 51.1839],
        "YE": [15.5527, 48.5164],
        "YEM": [15.5527, 48.5164],
        "YEMEN": [15.5527, 48.5164],
        "LA": [19.8563, 102.4955],
        "LAOS": [19.8563, 102.4955],
        "LAO PEOPLE'S DEMOCRATIC REPUBLIC": [19.8563, 102.4955],

        // South America
        "BR": [-14.2350, -51.9253],
        "BRA": [-14.2350, -51.9253],
        "BRAZIL": [-14.2350, -51.9253],
        "AR": [-38.4161, -63.6167],
        "ARG": [-38.4161, -63.6167],
        "ARGENTINA": [-38.4161, -63.6167],
        "CO": [4.5709, -74.2973],
        "COL": [4.5709, -74.2973],
        "COLOMBIA": [4.5709, -74.2973],
        "CL": [-35.6751, -71.5430],
        "CHL": [-35.6751, -71.5430],
        "CHILE": [-35.6751, -71.5430],

        // Africa
        "ZA": [-30.5595, 22.9375],
        "ZAF": [-30.5595, 22.9375],
        "SOUTH AFRICA": [-30.5595, 22.9375],
        "KE": [-0.0236, 37.9062],
        "KEN": [-0.0236, 37.9062],
        "KENYA": [-0.0236, 37.9062],
        "UG": [1.3733, 32.2903],
        "UGA": [1.3733, 32.2903],
        "UGANDA": [1.3733, 32.2903],
        "ZW": [-19.0154, 29.1549],
        "ZWE": [-19.0154, 29.1549],
        "ZIMBABWE": [-19.0154, 29.1549],
        "NG": [9.0820, 8.6753],
        "NGA": [9.0820, 8.6753],
        "NIGERIA": [9.0820, 8.6753],
        "EG": [26.8206, 30.8025],
        "EGY": [26.8206, 30.8025],
        "EGYPT": [26.8206, 30.8025]
    };

    const cityCoords = {
        "SAN FRANCISCO": [37.7749, -122.4194],
        "SAN JOSE": [37.3382, -121.8863],
        "HAWTHORNE": [33.9164, -118.3526],
        "MOUNTAIN VIEW": [37.3861, -122.0839],
        "REDMOND": [47.6740, -122.1215],
        "SEATTLE": [47.6062, -122.3321],
        "NEW YORK": [40.7128, -74.0060],
        "BROOKLYN": [40.6782, -73.9442],
        "LOS ANGELES": [34.0522, -118.2437],
        "CHICAGO": [41.8781, -87.6298],
        "DALLAS": [32.7767, -96.7970],
        "AUSTIN": [30.2672, -97.7431],
        "CONVERSE": [29.5180, -98.3161],
        "SAINT HEDWIG": [29.4233, -98.2275],
        "LONDON": [51.5074, -0.1278],
        "MANCHESTER": [53.4808, -2.2426],
        "CHESTER": [53.1934, -2.8931],
        "PARIS": [48.8566, 2.3522],
        "FRANKFURT": [50.1109, 8.6821],
        "FRANKFURT AM MAIN": [50.1109, 8.6821],
        "BERLIN": [52.5200, 13.4050],
        "AMSTERDAM": [52.3676, 4.9041],
        "BRUSSELS": [50.8503, 4.3517],
        "ZURICH": [47.3769, 8.5417],
        "GENEVA": [46.2044, 6.1432],
        "ROME": [41.9028, 12.4964],
        "MILAN": [45.4642, 9.1900],
        "MADRID": [40.4168, -3.7038],
        "MOSTOLES": [40.3223, -3.8650],
        "MÓSTOLES": [40.3223, -3.8650],
        "TORONTO": [43.6532, -79.3832],
        "SYDNEY": [-33.8688, 151.2093],
        "MELBOURNE": [-37.8136, 144.9631],
        "TOKYO": [35.6762, 139.6503],
        "SAGAMIHARA": [35.5712, 139.3733],
        "SAGAMIHARA CHUO WARD": [35.5712, 139.3733],
        "SINGAPORE": [1.3521, 103.8198],
        "MUMBAI": [19.0760, 72.8777],
        "DELHI": [28.6139, 77.2090],
        "NEW DELHI": [28.6139, 77.2090],
        "NOIDA": [28.5355, 77.3910],
        "GURUGRAM": [28.4595, 77.0266],
        "GURGAON": [28.4595, 77.0266],
        "BENGALURU": [12.9716, 77.5946],
        "PUNE": [18.5204, 73.8567],
        "CHENNAI": [13.0827, 80.2707],
        "HYDERABAD": [17.3850, 78.4867],
        "AHMEDABAD": [23.0225, 72.5714],
        "SAO PAULO": [-23.5505, -46.6333],
        "SÃO PAULO": [-23.5505, -46.6333],
        "SHARJAH": [25.3463, 55.4209],
        "DUBAI": [25.2048, 55.2708],
        "VIENTIANE": [17.9757, 102.6331],
        "TUY HOA": [13.0882, 109.3090],
        "TUY HÒA": [13.0882, 109.3090],
        "ANTWERPEN": [51.2194, 4.4025],
        "CHANDLER": [33.3062, -111.8413],
        "NAIROBI": [-1.2921, 36.8219],
    };

    function stableCoordJitter(seedStr, scale) {
        let hash = 0;
        for (let i = 0; i < seedStr.length; i++) {
            hash = ((hash << 5) - hash) + seedStr.charCodeAt(i);
            hash |= 0;
        }
        const latNorm = ((hash & 0xffff) / 65535) - 0.5;
        const lngNorm = (((hash >>> 16) & 0xffff) / 65535) - 0.5;
        return [latNorm * scale, lngNorm * scale];
    }

    function resolveLocationCoords(city, country) {
        const seed = `${city || ''}|${country || ''}`;
        if (city) {
            const cleanCity = city.trim().toUpperCase();
            if (cityCoords[cleanCity]) {
                const base = cityCoords[cleanCity];
                const [jLat, jLng] = stableCoordJitter(seed, 0.12);
                return [base[0] + jLat, base[1] + jLng];
            }
        }
        if (country) {
            const cleanCountry = country.trim().toUpperCase();
            if (countryCoords[cleanCountry]) {
                const base = countryCoords[cleanCountry];
                const [jLat, jLng] = stableCoordJitter(seed, 0.9);
                return [base[0] + jLat, base[1] + jLng];
            }
        }
        return null;
    }

    function initMap() {
        if (myMap || typeof L === 'undefined') return false;
        myMap = L.map('geo-map', { zoomControl: true, scrollWheelZoom: false }).setView([20, 0], 2);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 18,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank">OpenStreetMap</a> contributors'
        }).addTo(myMap);
        markerGroup = L.layerGroup().addTo(myMap);
        if (pendingGeoPayload) {
            const payload = pendingGeoPayload;
            pendingGeoPayload = null;
            renderGeoData(payload.geoData, payload.unlocatedSummary, payload.defaultDispatchCountry);
        }
        return true;
    }

    function loadCampaignDropdown() {
        const userSelect = document.getElementById('filter-user');
        let url = '/api/campaigns/dropdown';
        if (userSelect && userSelect.value) {
            url += '?team_member_id=' + encodeURIComponent(userSelect.value);
        }

        fetch(url)
            .then(res => res.json())
            .then(campaigns => {
                const select = document.getElementById('filter-campaign');
                const currentValue = select.value;
                select.innerHTML = '<option value="">All Campaigns</option>';
                campaigns.forEach(c => {
                    const opt = document.createElement('option');
                    opt.value = c.id;
                    opt.textContent = c.subject;
                    select.appendChild(opt);
                });
                select.value = currentValue;
            })
            .catch(err => console.error("Error loading campaigns dropdown:", err));
    }

    function onTeamMemberChange() {
        loadCampaignDropdown();
        loadDashboardData();
    }

    function clearFilters() {
        document.getElementById('start-date').value = '';
        document.getElementById('end-date').value = '';
        document.getElementById('filter-campaign').value = '';
        const userSelect = document.getElementById('filter-user');
        if (userSelect) userSelect.value = '';
        loadCampaignDropdown();
        loadDashboardData();
    }

    function loadDashboardData(resetMapBounds = true, isBackgroundPoll = false) {
        if (isBackgroundPoll && (statsInFlight || document.visibilityState === 'hidden')) {
            return;
        }
        if (resetMapBounds) {
            hasFittedMapBounds = false;
        }
        if (!isBackgroundPoll && statsAbortController) {
            statsAbortController.abort();
        }
        const controller = new AbortController();
        statsAbortController = controller;
        statsInFlight = true;

        const startDate = document.getElementById('start-date').value;
        const endDate = document.getElementById('end-date').value;
        const campaignId = document.getElementById('filter-campaign').value;
        const userSelect = document.getElementById('filter-user');

        const params = ['include_charts=0'];
        if (startDate) params.push(`start_date=${encodeURIComponent(startDate)}`);
        if (endDate) params.push(`end_date=${encodeURIComponent(endDate)}`);
        if (campaignId) params.push(`campaign_id=${encodeURIComponent(campaignId)}`);
        if (userSelect && userSelect.value) params.push(`team_member_id=${encodeURIComponent(userSelect.value)}`);
        const url = '/api/dashboard/stats?' + params.join('&');

        fetch(url, { signal: controller.signal })
            .then(res => res.json())
            .then(data => {
                // Populate team members dropdown if present
                if (data.team_members && userSelect && userSelect.options.length <= 1) {
                    const curr = userSelect.value;
                    userSelect.innerHTML = '<option value="">All Team Members</option>';
                    data.team_members.forEach(u => {
                        const opt = document.createElement('option');
                        opt.value = u.id;
                        opt.textContent = `${u.username} (${u.role.charAt(0).toUpperCase() + u.role.slice(1)})`;
                        userSelect.appendChild(opt);
                    });
                    userSelect.value = curr;
                }

                if (document.getElementById('stat-triggered')) {
                    document.getElementById('stat-triggered').textContent = (data.counters.total_triggered ?? (data.counters.total_sent + data.counters.undelivered) ?? 0).toLocaleString();
                }
                if (document.getElementById('stat-queued')) {
                    document.getElementById('stat-queued').textContent = (data.counters.queued || 0).toLocaleString();
                }
                document.getElementById('stat-sent').textContent = data.counters.total_sent.toLocaleString();
                document.getElementById('stat-delivered').textContent = data.counters.delivered.toLocaleString();
                if (document.getElementById('stat-opened-count')) {
                    document.getElementById('stat-opened-count').textContent = (data.counters.opened ?? data.counters.unique_opens ?? 0).toLocaleString();
                }
                const totalBounced = Number(data.counters.bounced || 0);
                const hardBounced = Number(data.counters.hard_bounced || 0);
                const softBounced = Number(data.counters.soft_bounced || 0);
                document.getElementById('stat-bounced').textContent = totalBounced.toLocaleString();
                if (document.getElementById('stat-hard-bounced')) {
                    document.getElementById('stat-hard-bounced').textContent = hardBounced.toLocaleString();
                }
                if (document.getElementById('stat-soft-bounced')) {
                    document.getElementById('stat-soft-bounced').textContent = softBounced.toLocaleString();
                }
                if (document.getElementById('menu-stat-bounced')) {
                    document.getElementById('menu-stat-bounced').textContent = totalBounced.toLocaleString();
                }
                if (document.getElementById('menu-stat-hard-bounced')) {
                    document.getElementById('menu-stat-hard-bounced').textContent = hardBounced.toLocaleString();
                }
                if (document.getElementById('menu-stat-soft-bounced')) {
                    document.getElementById('menu-stat-soft-bounced').textContent = softBounced.toLocaleString();
                }
                renderBounceSyncStatus(data.pabbly_bounce_sync);
                document.getElementById('stat-undelivered').textContent = data.counters.undelivered.toLocaleString();
                document.getElementById('stat-spam').textContent = data.counters.spam_marked.toLocaleString();
                if (document.getElementById('stat-unsubscribed-count')) {
                    document.getElementById('stat-unsubscribed-count').textContent = (data.counters.unsubscribed || 0).toLocaleString();
                }
                document.getElementById('stat-openrate').textContent = (Number(data.counters.open_rate) || 0).toFixed(2) + '%';
                document.getElementById('stat-clickrate').textContent = (Number(data.counters.click_rate) || 0).toFixed(2) + '%';
                document.getElementById('stat-unsub').textContent = (Number(data.counters.unsubscribe_rate) || 0).toFixed(2) + '%';

                renderGeoData(data.geo_data, data.unlocated_summary, data.default_dispatch_country);
                renderCampaignList(data.recent_campaigns);
                renderDeviceBreakdown(data.device_breakdown);
                renderLinkClicks(data.link_clicks);
            })
            .catch(err => {
                if (err && err.name === 'AbortError') return;
                console.error("Error loading stats:", err);
            })
            .finally(() => {
                if (statsAbortController === controller) {
                    statsInFlight = false;
                }
            });
    }

    function renderDeviceBreakdown(devices) {
        const tbody = document.getElementById('device-table-body');
        if (!devices || devices.length === 0) {
            tbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted py-4">No device logs available.</td></tr>';
            return;
        }
        let html = '';
        devices.forEach(d => {
            html += `
                <tr>
                    <td class="ps-4 fw-medium text-zinc-900">${escapeHtml(d.device_type)}</td>
                    <td class="text-center text-zinc-600 pe-4">${d.count.toLocaleString()}</td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    function renderLinkClicks(links) {
        const tbody = document.getElementById('link-clicks-table-body');
        if (!links || links.length === 0) {
            tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4">No clicked links recorded.</td></tr>';
            return;
        }
        let html = '';
        links.forEach(l => {
            html += `
                <tr>
                    <td class="ps-4 font-monospace text-zinc-800" style="font-size: 0.78rem; word-break: break-all;"><a href="${escapeHtml(l.url)}" target="_blank" class="text-decoration-none text-zinc-900">${escapeHtml(l.url)}</a></td>
                    <td class="text-center text-zinc-700 fw-medium">${l.unique_clicks.toLocaleString()}</td>
                    <td class="text-center text-zinc-600 pe-4">${l.click_count.toLocaleString()}</td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    let hasFittedMapBounds = false;

    function resolveGeoMarkerColor(row) {
        if (row.is_unresolved) return '#0284c7';
        const delivered = Number(row.delivered_count || 0);
        const opens = Number(row.open_count || 0);
        const failed = Number(row.failed_count || 0) + Number(row.bounced_count || 0);
        const queued = Number(row.queued_count || 0);

        if (failed > 0 && delivered === 0) return '#e11d48';
        if (queued > 0 && delivered === 0) return '#d97706';
        if (opens > 0) return '#4f46e5';
        return '#16a34a';
    }

    function buildGeoStatusBadgesHtml(row) {
        const lines = [];
        const delivered = Number(row.delivered_count || 0);
        const opens = Number(row.open_count || 0);
        const queued = Number(row.queued_count || 0);
        const bounced = Number(row.bounced_count || 0);
        const failed = Number(row.failed_count || 0);
        const unsub = Number(row.unsubscribed_count || 0);
        const spam = Number(row.spam_count || 0);

        lines.push(`<div style="font-size: 0.78rem; color: #16a34a; margin-bottom: 2px;"><i class="bi bi-check-circle me-1"></i> Delivered / Sent: <b>${delivered}</b></div>`);
        lines.push(`<div style="font-size: 0.78rem; color: #4f46e5; margin-bottom: 2px;"><i class="bi bi-envelope-open me-1"></i> Opened: <b>${opens}</b></div>`);
        if (queued > 0) lines.push(`<div style="font-size: 0.78rem; color: #d97706; margin-bottom: 2px;"><i class="bi bi-clock me-1"></i> Queued: <b>${queued}</b></div>`);
        if (bounced > 0) lines.push(`<div style="font-size: 0.78rem; color: #e11d48; margin-bottom: 2px;"><i class="bi bi-arrow-return-left me-1"></i> Bounced: <b>${bounced}</b></div>`);
        if (failed > 0) lines.push(`<div style="font-size: 0.78rem; color: #dc2626; margin-bottom: 2px;"><i class="bi bi-exclamation-octagon me-1"></i> Failed: <b>${failed}</b></div>`);
        if (unsub > 0) lines.push(`<div style="font-size: 0.78rem; color: #71717a; margin-bottom: 2px;"><i class="bi bi-person-x me-1"></i> Unsubscribed: <b>${unsub}</b></div>`);
        if (spam > 0) lines.push(`<div style="font-size: 0.78rem; color: #71717a;"><i class="bi bi-shield-exclamation me-1"></i> Spam: <b>${spam}</b></div>`);
        return lines.join('');
    }

    function renderGeoData(geoData, unlocatedSummary = null, defaultDispatchCountry = 'India') {
        const canDrawMap = !!(markerGroup && myMap && typeof L !== 'undefined');
        if (canDrawMap) {
            markerGroup.clearLayers();
        } else {
            pendingGeoPayload = { geoData, unlocatedSummary, defaultDispatchCountry };
        }
        const tableBody = document.getElementById('geo-table-body');
        const rows = Array.isArray(geoData) ? [...geoData] : [];
        const fallbackHubCountry = (defaultDispatchCountry || 'India').trim() || 'India';

        if (unlocatedSummary && Number(unlocatedSummary.total_count || 0) > 0) {
            rows.push(Object.assign({
                country: fallbackHubCountry,
                region: '',
                city: '',
                is_unresolved: true,
                label: `${fallbackHubCountry} (Direct Send — Geo Pending)`
            }, unlocatedSummary));
        }

        if (rows.length === 0) {
            tableBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4">No delivery geolocation logs available.</td></tr>';
            return;
        }

        let html = '';
        const markerBounds = [];

        rows.forEach(row => {
            const isUnresolved = !!row.is_unresolved;
            const city = row.city ? String(row.city).trim() : '';
            const region = row.region ? String(row.region).trim() : '';
            const country = row.country ? String(row.country).trim() : '';

            const parts = [city, region, country].filter(p => p && p !== 'Global' && p !== 'null');
            const locName = isUnresolved
                ? (row.label || `${fallbackHubCountry} (Direct Send — Geo Pending)`)
                : (parts.length > 0 ? parts.join(', ') : (country || 'Unknown Hub'));

            const delivered = Number.isFinite(Number(row.delivered_count)) ? Number(row.delivered_count) : 0;
            const opens = Number.isFinite(Number(row.open_count)) ? Number(row.open_count) : 0;
            const totalCount = Number.isFinite(Number(row.total_count)) ? Number(row.total_count) : (delivered + opens);

            html += `
                <tr>
                    <td class="ps-4">
                        <i class="bi ${isUnresolved ? 'bi-broadcast text-sky-600' : 'bi-geo-alt text-zinc-400'} me-2"></i>
                        <span class="text-zinc-900 fw-medium">${escapeHtml(locName)}</span>
                    </td>
                    <td class="text-center">
                        <span class="badge bg-success-soft text-success px-2 py-1 fw-semibold">${delivered}</span>
                    </td>
                    <td class="text-center pe-4">
                        <span class="badge bg-secondary-soft text-zinc-800 px-2 py-1 fw-medium">${opens}</span>
                    </td>
                </tr>
            `;

            if (canDrawMap) {
                const coords = isUnresolved
                    ? (resolveLocationCoords('unresolved_local_hub', fallbackHubCountry) || countryCoords['INDIA'])
                    : resolveLocationCoords(city, country);
                if (coords) {
                    const fillColor = resolveGeoMarkerColor(row);
                    const radius = Math.min(16, Math.max(6, Math.sqrt(Math.max(1, totalCount)) * 2.4));
                    const marker = L.circleMarker(coords, {
                        radius: radius,
                        fillColor: fillColor,
                        color: '#ffffff',
                        weight: 2,
                        opacity: 1,
                        fillOpacity: 0.9,
                        dashArray: isUnresolved ? '3, 3' : null
                    });

                    const tooltipText = `${locName} • Sent/Deliv: ${delivered}, Opened: ${opens}` +
                        (Number(row.queued_count || 0) > 0 ? `, Queued: ${row.queued_count}` : '') +
                        ((Number(row.bounced_count || 0) + Number(row.failed_count || 0)) > 0
                            ? `, Failed/Bounced: ${Number(row.bounced_count || 0) + Number(row.failed_count || 0)}`
                            : '');

                    marker.bindTooltip(escapeHtml(tooltipText), { direction: 'top', offset: [0, -6] });
                    marker.bindPopup(`
                        <div style="min-width: 175px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; padding: 2px 0;">
                            <div style="font-weight: 600; font-size: 0.85rem; margin-bottom: 6px; color: #09090b;">${escapeHtml(locName)}</div>
                            ${buildGeoStatusBadgesHtml(row)}
                        </div>
                    `);

                    marker.addTo(markerGroup);
                    markerBounds.push(coords);
                }
            }
        });
        tableBody.innerHTML = html;

        if (canDrawMap && !hasFittedMapBounds && markerBounds.length > 0 && myMap) {
            if (markerBounds.length === 1) {
                myMap.setView(markerBounds[0], 4);
            } else {
                myMap.fitBounds(L.latLngBounds(markerBounds), { padding: [35, 35], maxZoom: 4 });
            }
            hasFittedMapBounds = true;
        }
    }

    function renderCampaignList(campaigns) {
        const tableBody = document.getElementById('campaigns-table-body');
        if (campaigns.length === 0) {
            tableBody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No campaigns found.</td></tr>';
            return;
        }

        let html = '';
        campaigns.forEach(c => {
            let statusBadge = '';
            if (c.status === 'completed') {
                statusBadge = '<span class="badge badge-success-soft" style="color: #16a34a;">Completed</span>';
            } else if (c.status === 'sending') {
                statusBadge = '<span class="badge badge-info-soft" style="color: #2563eb;"><span class="spinner-grow spinner-grow-sm me-1" role="status"></span>Sending</span>';
            } else if (c.status === 'queued') {
                statusBadge = '<span class="badge badge-warning-soft" style="color: #d97706;">Queued</span>';
            } else if (c.status === 'scheduled') {
                statusBadge = '<span class="badge bg-primary-soft text-indigo-700"><i class="bi bi-calendar me-1"></i>Scheduled</span>';
            } else if (['pending_approval', 'pending_line_manager', 'pending_manager'].includes(c.status)) {
                statusBadge = '<span class="badge bg-warning-soft text-amber-900">Pending Approval</span>';
            } else if (c.status === 'rejected') {
                statusBadge = '<span class="badge bg-danger-soft text-rose-700">Rejected</span>';
            } else {
                statusBadge = `<span class="badge bg-secondary-soft">${escapeHtml(c.status || 'Draft')}</span>`;
            }

            const sendProgress = c.total_requested > 0 
                ? Math.round(((c.total_approved + c.total_blocked) / c.total_requested) * 100) 
                : 0;

            const createdRaw = String(c.created_at || '');
            const createdIso = /(Z|[+-]\d{2}:?\d{2})$/i.test(createdRaw) ? createdRaw : (createdRaw ? createdRaw.replace(' ', 'T') + 'Z' : '');
            const createdDt = createdIso ? new Date(createdIso) : new Date(c.created_at);
            const dateStr = !isNaN(createdDt.getTime())
                ? (createdDt.toLocaleDateString() + ' ' + createdDt.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'}))
                : createdRaw;

            let schedNote = '';
            if (c.status === 'scheduled' && c.scheduled_at) {
                const schedRaw = String(c.scheduled_at);
                const schedIso = /(Z|[+-]\d{2}:?\d{2})$/i.test(schedRaw) ? schedRaw : schedRaw.replace(' ', 'T') + 'Z';
                const schedDt = new Date(schedIso);
                if (!isNaN(schedDt.getTime())) {
                    schedNote = `<div class="text-indigo-600 font-monospace" style="font-size: 0.68rem;">Sched: ${schedDt.toLocaleString([], {month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit'})}</div>`;
                }
            }

            html += `
                <tr>
                    <td class="ps-4">
                        <div class="fw-semibold text-zinc-900">${escapeHtml(c.subject)}</div>
                        <small class="text-zinc-500" style="font-size: 0.74rem;">Created by ${c.username}</small>
                        ${schedNote}
                    </td>
                    <td><span class="badge bg-secondary-soft font-monospace">${escapeHtml(c.sending_domain)}</span></td>
                    <td class="text-zinc-500" style="font-size: 0.78rem;">${dateStr}</td>
                    <td>
                        <div class="mb-1">${statusBadge}</div>
                        <div class="progress" style="height: 4px; width: 80px; background-color: #f4f4f5;">
                            <div class="progress-bar" role="progressbar" style="width: ${sendProgress}%; background-color: #09090b;" aria-valuenow="${sendProgress}" aria-valuemin="0" aria-valuemax="100"></div>
                        </div>
                    </td>
                    <td class="text-center pe-4">
                        ${@json(auth()->user()?->can('campaign.reports') ?? false)
                            ? `<a href="/campaign/${c.id}" class="btn btn-outline-secondary btn-xs"><i class="bi bi-shield-check"></i> Audit</a>`
                            : `<span class="text-zinc-400 small">—</span>`}
                    </td>
                </tr>
            `;
        });
        tableBody.innerHTML = html;
    }

    function renderBounceSyncStatus(syncInfo) {
        const el = document.getElementById('bounce-sync-status');
        if (!el) return;
        if (!syncInfo || !syncInfo.synced_at) {
            el.textContent = 'Pabbly API bounce sync has not run yet. Click "Sync Bounces from Pabbly" to fetch hard & soft bounces.';
            return;
        }
        const dt = new Date(syncInfo.synced_at);
        const ts = !isNaN(dt.getTime()) ? dt.toLocaleString() : syncInfo.synced_at;
        const pTotal = Number(syncInfo.pabbly_total_bounced || 0).toLocaleString();
        const pHard = Number(syncInfo.pabbly_hard_bounced || 0).toLocaleString();
        const pSoft = Number(syncInfo.pabbly_soft_bounced || 0).toLocaleString();
        el.textContent = `Pabbly API synced: ${ts} • Account bounces: ${pTotal} (Hard: ${pHard}, Soft: ${pSoft})`;
    }

    function syncPabblyBounces() {
        const btn = document.getElementById('btn-sync-bounces');
        const statusEl = document.getElementById('bounce-sync-status');
        const campaignId = document.getElementById('filter-campaign') ? document.getElementById('filter-campaign').value : '';
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Syncing...';
        }
        if (statusEl) {
            statusEl.textContent = 'Syncing hard and soft bounces from Pabbly API...';
        }

        fetch('/api/dashboard/sync-pabbly-bounces', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify(campaignId ? { campaign_id: campaignId } : {})
        })
            .then(async res => {
                const payload = await res.json().catch(() => ({}));
                if (!res.ok || !payload.success) {
                    throw new Error(payload.error || 'Sync failed.');
                }
                return payload;
            })
            .then(payload => {
                if (statusEl) {
                    statusEl.textContent = `Synced ${Number(payload.pabbly_fetched_bounced || 0).toLocaleString()} Pabbly bounces (Hard: ${Number(payload.pabbly_hard_bounced || 0).toLocaleString()}, Soft: ${Number(payload.pabbly_soft_bounced || 0).toLocaleString()}) • Updated ${Number(payload.logs_updated || 0).toLocaleString()} log(s).`;
                }
                loadDashboardData(false);
            })
            .catch(err => {
                console.error('Bounce sync error:', err);
                if (statusEl) {
                    statusEl.textContent = `Bounce sync error: ${err.message || 'Unable to reach Pabbly API.'}`;
                }
            })
            .finally(() => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Sync Bounces from Pabbly';
                }
            });
    }

    function openRecipientListModal(statusType) {
        const startDate = document.getElementById('start-date').value;
        const endDate = document.getElementById('end-date').value;
        const campaignId = document.getElementById('filter-campaign').value;
        const userSelect = document.getElementById('filter-user');
        const isBounceView = ['bounce', 'hard_bounce', 'soft_bounce'].includes(statusType);
        const colSpan = isBounceView ? 4 : 3;

        const headerRow = document.getElementById('recipientModalHeaderRow');
        if (headerRow) {
            headerRow.innerHTML = isBounceView
                ? '<th scope="col" class="ps-4">Recipient Email</th><th scope="col">Campaign Subject</th><th scope="col">Bounce Type / Reason</th><th scope="col" class="pe-4">Timestamp</th>'
                : '<th scope="col" class="ps-4">Recipient Email</th><th scope="col">Campaign Subject</th><th scope="col" class="pe-4">Sent Timestamp</th>';
        }

        let url = `/api/dashboard/recipient-list?status=${encodeURIComponent(statusType)}`;
        if (startDate) url += `&start_date=${encodeURIComponent(startDate)}`;
        if (endDate) url += `&end_date=${encodeURIComponent(endDate)}`;
        if (campaignId) url += `&campaign_id=${encodeURIComponent(campaignId)}`;
        if (userSelect && userSelect.value) url += `&team_member_id=${encodeURIComponent(userSelect.value)}`;

        const labels = {
            'triggered': 'Total Emails Triggered (All Dispatches)',
            'queued': 'Total Mail Queued (Pending Dispatch)',
            'total': 'Total Attempted Dispatches',
            'delivered': 'Delivered Recipient Inboxes',
            'opened': 'Opened Recipient Inboxes',
            'bounce': 'All Bounced Recipient Addresses',
            'hard_bounce': 'Hard Bounced Recipient Addresses',
            'soft_bounce': 'Soft Bounced Recipient Addresses',
            'failed': 'Undelivered (SMTP Errors)',
            'spam': 'Spam Complaints',
            'unsubscribed': 'Unsubscribed Recipients'
        };

        document.getElementById('recipientModalTitle').innerText = labels[statusType] || 'Recipient Emails';
        const tbody = document.getElementById('recipientModalTableBody');
        tbody.innerHTML = `<tr><td colspan="${colSpan}" class="text-center py-4 text-muted">Fetching email list...</td></tr>`;

        const myModal = new bootstrap.Modal(document.getElementById('recipientListModal'));
        myModal.show();

        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (!Array.isArray(data) || data.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="${colSpan}" class="text-center py-4 text-muted">No recipients matching this status.</td></tr>`;
                    return;
                }

                let html = '';
                data.forEach(r => {
                    const tsRaw = isBounceView ? (r.bounced_at || r.sent_at || r.created_at) : (r.sent_at || r.created_at);
                    const dateStr = tsRaw ? new Date(tsRaw).toLocaleString() : 'Queued';

                    let bounceCell = '';
                    if (isBounceView) {
                        const bt = String(r.bounce_type || '').toLowerCase();
                        const badge = bt === 'hard_bounce'
                            ? '<span class="badge bg-danger-soft" style="color: #e11d48;">Hard Bounce</span>'
                            : (bt === 'soft_bounce'
                                ? '<span class="badge bg-warning-soft" style="color: #d97706;">Soft Bounce</span>'
                                : '<span class="badge bg-secondary-soft">Bounced</span>');
                        const reason = r.error_message
                            ? `<div class="text-muted mt-1" style="font-size: 0.72rem;">${escapeHtml(r.error_message)}</div>`
                            : '';
                        bounceCell = `<td>${badge}${reason}</td>`;
                    }

                    html += `
                        <tr>
                            <td class="ps-4 fw-medium text-zinc-900">${escapeHtml(r.email)}</td>
                            <td class="text-zinc-700">${escapeHtml(r.campaign_subject)}</td>
                            ${bounceCell}
                            <td class="pe-4 text-zinc-500">${escapeHtml(dateStr)}</td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
            })
            .catch(err => {
                console.error("Error loading recipients modal:", err);
                tbody.innerHTML = `<tr><td colspan="${colSpan}" class="text-center py-4 text-danger">Failed to load emails.</td></tr>`;
            });
    }

    function escapeHtml(text) {
        if (text === null || text === undefined) return '';
        return String(text)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    document.addEventListener('DOMContentLoaded', function() {
        loadCampaignDropdown();
        loadDashboardData(true);
        initMap();
        setInterval(() => loadDashboardData(false, true), 10000);
    });
    window.addEventListener('load', function() {
        initMap();
    });
</script>
@endsection