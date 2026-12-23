@extends('layouts.app')

@section('page_title', 'Campaign Audit & Telemetry')

@section('content')
<style>
    .stat-number-link {
        cursor: pointer;
        display: inline-block;
        transition: transform 0.15s ease, opacity 0.15s ease;
    }
    .stat-number-link:hover {
        opacity: 0.8;
        transform: scale(1.06);
        text-decoration: underline !important;
    }

    .campaign-sidebar-card {
        border-radius: var(--radius-card);
        background: #ffffff;
        border: 1px solid var(--border-color);
        transition: all 0.2s ease;
    }

    .campaign-sidebar-item {
        cursor: pointer;
        border-radius: 8px;
        transition: all 0.15s ease;
        text-decoration: none !important;
        display: block;
    }

    .campaign-sidebar-item:hover {
        background-color: #f4f4f5 !important;
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.04);
    }

    .campaign-sidebar-item.active-campaign {
        background-color: var(--active-pill-bg, #eef2ff) !important;
        border-color: var(--active-pill-border, #c7d2fe) !important;
        box-shadow: 0 1px 4px rgba(79, 70, 229, 0.08);
    }

    .sidebar-tab-btn {
        font-size: 0.75rem;
        padding: 4px 8px;
        border-radius: 6px;
        border: none;
        background: transparent;
        color: #71717a;
        font-weight: 500;
        transition: all 0.15s ease;
    }

    .sidebar-tab-btn.active {
        background: #ffffff !important;
        color: #09090b !important;
        font-weight: 600;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
    }
</style>

<div class="row g-4">
    <!-- Left: Campaigns Navigator Sidebar (Pending & Approved) -->
    <div class="col-xl-3 col-lg-4 col-12" id="campaigns-sidebar-col">
        <div class="card h-100 border" style="border-radius: var(--radius-card);">
            <!-- Sidebar Header & Toggle -->
            <div class="card-header bg-white py-3 px-3 d-flex justify-content-between align-items-center border-bottom">
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-bold text-zinc-900" style="font-size: 0.875rem;">
                        <i class="bi bi-layout-sidebar-inset text-primary me-1"></i> Campaigns
                    </span>
                    <span class="badge bg-secondary-soft text-zinc-700" id="sidebar-total-badge">{{ count($sidebarCampaigns ?? []) }}</span>
                </div>
                <a href="{{ route('campaign_list_view') }}" class="btn btn-outline-secondary btn-xs" title="View Full List">
                    <i class="bi bi-box-arrow-up-right"></i>
                </a>
            </div>

            <div class="p-2 border-bottom bg-light">
                <!-- Search Box -->
                <div class="input-group input-group-sm mb-2">
                    <span class="input-group-text bg-white border-end-0 text-zinc-400"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control border-start-0 ps-0" id="campaign-search-input" placeholder="Search campaigns..." oninput="filterCampaignsList()">
                    <button type="button" class="btn btn-outline-secondary border-start-0 d-none" id="btn-clear-search" onclick="clearCampaignSearch()"><i class="bi bi-x"></i></button>
                </div>

                <!-- Tabs: Pending / Approved / All -->
                <div class="sidebar-tab-pills d-flex p-1 bg-white rounded border">
                    <button type="button" class="sidebar-tab-btn flex-fill" id="tab-btn-pending" onclick="setSidebarFilter('pending')">
                        Pending (<span id="count-pending-badge">0</span>)
                    </button>
                    <button type="button" class="sidebar-tab-btn flex-fill" id="tab-btn-approved" onclick="setSidebarFilter('approved')">
                        Approved (<span id="count-approved-badge">0</span>)
                    </button>
                    <button type="button" class="sidebar-tab-btn flex-fill active" id="tab-btn-all" onclick="setSidebarFilter('all')">
                        All (<span id="count-all-badge">{{ count($sidebarCampaigns ?? []) }}</span>)
                    </button>
                </div>
            </div>

            <!-- Campaigns List Container -->
            <div class="card-body p-2" style="max-height: 600px; overflow-y: auto;" id="sidebar-campaigns-list">
                @if(isset($sidebarCampaigns) && count($sidebarCampaigns) > 0)
                    @foreach($sidebarCampaigns as $c)
                        <div class="campaign-sidebar-item p-2 mb-1.5 border {{ ($c->id === ($campaign_id ?? $campaignId ?? '')) ? 'active-campaign' : 'bg-white border-zinc-200' }}"
                             onclick="if ('{{ $c->id }}' !== campaignId) { window.location.href = '/campaign/{{ $c->id }}'; }">
                            <div class="d-flex justify-content-between align-items-start gap-1 mb-1">
                                <div class="text-truncate {{ ($c->id === ($campaign_id ?? $campaignId ?? '')) ? 'fw-bold text-indigo-950' : 'fw-semibold text-zinc-900' }}"
                                     style="font-size: 0.8rem;" title="{{ $c->subject }}">
                                    {{ $c->subject }}
                                </div>
                                @if($c->status === 'pending_line_manager')
                                    <span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Line Mgr</span>
                                @elseif($c->status === 'pending_manager')
                                    <span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Manager</span>
                                @elseif($c->status === 'pending_approval')
                                    <span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Pending</span>
                                @elseif($c->status === 'queued')
                                    <span class="badge bg-primary-soft text-indigo-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-send me-0.5"></i> Queued</span>
                                @elseif($c->status === 'sending')
                                    <span class="badge bg-primary-soft text-indigo-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-arrow-repeat me-0.5"></i> Sending</span>
                                @elseif($c->status === 'completed')
                                    <span class="badge bg-success-soft text-emerald-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-check2-circle me-0.5"></i> Approved</span>
                                @elseif($c->status === 'scheduled')
                                    <span class="badge bg-secondary-soft text-zinc-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-calendar me-0.5"></i> Sched</span>
                                @elseif($c->status === 'rejected')
                                    <span class="badge bg-danger-soft text-rose-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-x-circle me-0.5"></i> Rejected</span>
                                @else
                                    <span class="badge bg-secondary-soft text-zinc-600 flex-shrink-0" style="font-size: 0.65rem;">{{ $c->status }}</span>
                                @endif
                            </div>
                            <div class="d-flex justify-content-between align-items-center text-zinc-500" style="font-size: 0.7rem;">
                                <span>{{ $c->total_requested }} recipients</span>
                                <span>{{ $c->created_at->diffForHumans() }}</span>
                            </div>
                        </div>
                    @endforeach
                @else
                    <div class="text-center py-4 text-muted" style="font-size: 0.78rem;">No campaigns found.</div>
                @endif
            </div>

            <div class="card-footer bg-white py-2 px-3 border-top text-zinc-500" style="font-size: 0.72rem;">
                <span id="sidebar-status-summary">Showing {{ count($sidebarCampaigns ?? []) }} campaigns</span>
            </div>
        </div>
    </div>

    <!-- Right: Campaign Telemetry & Details -->
    <div class="col-xl-9 col-lg-8 col-12" id="campaign-main-col">
        <div class="row g-4">
            <!-- Approval Banner Alert -->
            <div class="col-12" id="approval-alert-container"></div>

            <!-- Manager Approval Actions Panel -->
            <div class="col-12 d-none" id="manager-approval-card">
                <div class="card border-warning-subtle" style="background-color: #fffbeb;">
                    <div class="card-body p-4">
                        <h6 class="fw-semibold text-amber-900 mb-1.5"><i
                                class="bi bi-shield-check me-1.5 text-amber-700"></i> Manager Authorization Required
                        </h6>
                        <p class="text-zinc-600 mb-3" style="font-size: 0.8125rem;">This campaign was created by team
                            member <strong><span id="camp-sender-username">...</span></strong> (<span
                                id="camp-sender-empid">...</span>) and requires authorization prior to queue dispatch.
                        </p>
                        <div class="d-flex align-items-center gap-2">
                            <button class="btn btn-primary btn-sm" onclick="managerDecision('approve')"><i
                                    class="bi bi-check-lg"></i> Approve Campaign</button>
                            <button class="btn btn-outline-danger btn-sm" onclick="managerDecision('reject')"><i
                                    class="bi bi-x"></i> Reject Campaign</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Campaign Summary Card -->
            <div class="col-12">
                <div class="card">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                            <div>
                                <div class="d-flex align-items-center gap-2 mb-1.5">
                                    <h5 class="fw-semibold text-zinc-900 mb-0" id="camp-subject">Loading Subject...</h5>
                                    <span id="camp-status-badge" class="badge bg-secondary-soft">Draft</span>
                                </div>
                                <p class="text-zinc-500 mb-3" id="camp-meta" style="font-size: 0.775rem;">Loading
                                    Metadata...</p>

                                <div id="camp-attachments-container"
                                    class="mb-3 d-flex flex-wrap align-items-center gap-1.5"></div>

                                <div class="d-flex align-items-center gap-3">
                                    <div class="progress" style="width: 140px; height: 6px; border-radius: 999px;"
                                        id="camp-progress-container">
                                        <div class="progress-bar" id="camp-progress-bar" role="progressbar"
                                            style="width: 0%; background-color: #09090b;"></div>
                                    </div>
                                    <small class="text-zinc-500 font-monospace" id="camp-progress-text"
                                        style="font-size: 0.75rem;">0% Complete</small>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <button class="btn btn-primary btn-sm d-none" id="btn-process-queued"
                                    onclick="toggleQueuedBatchRunner()" title="Process remaining queued emails for this campaign with unique Pabbly campaign names">
                                    <i class="bi bi-send-check"></i> <span id="btn-process-queued-label">Process Queued Emails</span>
                                </button>
                                <button class="btn btn-outline-secondary btn-sm" id="btn-toggle-sidebar"
                                    onclick="toggleSidebarView()" title="Toggle Campaigns Sidebar">
                                    <i class="bi bi-layout-sidebar-inset"></i> <span id="toggle-sidebar-label">Hide
                                        Sidebar</span>
                                </button>
                                <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-arrow-left"></i> Dashboard
                                </a>
                            </div>
                        </div>
                        <div id="queued-runner-status" class="alert alert-info py-2 px-3 mt-3 mb-0 d-none" style="font-size: 0.8rem;"></div>
                    </div>
                </div>
            </div>

            <!-- Stats summary cards -->
            <div class="col-12">
                <div class="row g-3">
                    <div class="col-6 col-md-3">
                        <div class="stat-card" style="cursor: pointer;" onclick="showStatEmailsModal('requested')"
                            title="Click to view recipient emails">
                            <span class="stat-label">Total Requested</span>
                            <div class="stat-value text-zinc-900"><a href="javascript:void(0)"
                                    onclick="event.stopPropagation(); showStatEmailsModal('requested')"
                                    class="text-decoration-none text-zinc-900 stat-number-link" id="sum-requested">0</a>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card" style="cursor: pointer;" onclick="showStatEmailsModal('approved')"
                            title="Click to view recipient emails">
                            <span class="stat-label text-emerald-700">Approved & Sent</span>
                            <div class="stat-value text-emerald-700"><a href="javascript:void(0)"
                                    onclick="event.stopPropagation(); showStatEmailsModal('approved')"
                                    class="text-decoration-none text-emerald-700 stat-number-link"
                                    id="sum-approved">0</a></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card" style="cursor: pointer;" onclick="showStatEmailsModal('blocked')"
                            title="Click to view recipient emails">
                            <span class="stat-label text-rose-700">Blocked (Ineligible)</span>
                            <div class="stat-value text-rose-700"><a href="javascript:void(0)"
                                    onclick="event.stopPropagation(); showStatEmailsModal('blocked')"
                                    class="text-decoration-none text-rose-700 stat-number-link" id="sum-blocked">0</a>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card" style="cursor: pointer;" onclick="showStatEmailsModal('delivered')"
                            title="Click to view recipient emails">
                            <span class="stat-label">Delivered Count</span>
                            <div class="stat-value text-zinc-900"><a href="javascript:void(0)"
                                    onclick="event.stopPropagation(); showStatEmailsModal('delivered')"
                                    class="text-decoration-none text-zinc-900 stat-number-link" id="sum-delivered">0</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Manager Stats & Compliance Audit -->
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h6 class="mb-0 fw-semibold text-zinc-900"><i
                                class="bi bi-shield-lock me-1.5 text-zinc-500"></i> Send-Time Compliance Audit Summary
                        </h6>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-3 col-6">
                                <div class="p-3 rounded-3 bg-zinc-50 border text-center stat-card"
                                    style="cursor: pointer;" onclick="showStatEmailsModal('suppression')"
                                    title="Click to view recipient emails">
                                    <span class="stat-label d-block text-rose-700 mb-1">Suppression Blocked</span>
                                    <span class="fs-5 fw-bold d-block"><a href="javascript:void(0)"
                                            onclick="event.stopPropagation(); showStatEmailsModal('suppression')"
                                            class="text-decoration-none text-rose-700 stat-number-link"
                                            id="mngr-stat-spam">0</a></span>
                                </div>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="p-3 rounded-3 bg-zinc-50 border text-center stat-card"
                                    style="cursor: pointer;" onclick="showStatEmailsModal('owner')"
                                    title="Click to view recipient emails">
                                    <span class="stat-label d-block text-amber-700 mb-1">Different Owner</span>
                                    <span class="fs-5 fw-bold d-block"><a href="javascript:void(0)"
                                            onclick="event.stopPropagation(); showStatEmailsModal('owner')"
                                            class="text-decoration-none text-amber-700 stat-number-link"
                                            id="mngr-stat-owner">0</a></span>
                                </div>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="p-3 rounded-3 bg-zinc-50 border text-center stat-card"
                                    style="cursor: pointer;" onclick="showStatEmailsModal('optout')"
                                    title="Click to view recipient emails">
                                    <span class="stat-label d-block text-amber-700 mb-1">Salesforce Opt-Out</span>
                                    <span class="fs-5 fw-bold d-block"><a href="javascript:void(0)"
                                            onclick="event.stopPropagation(); showStatEmailsModal('optout')"
                                            class="text-decoration-none text-amber-700 stat-number-link"
                                            id="mngr-stat-optout">0</a></span>
                                </div>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="p-3 rounded-3 bg-zinc-50 border text-center stat-card"
                                    style="cursor: pointer;" onclick="showStatEmailsModal('other_blocks')"
                                    title="Click to view recipient emails">
                                    <span class="stat-label d-block mb-1">Other Blocks</span>
                                    <span class="fs-5 fw-bold d-block"><a href="javascript:void(0)"
                                            onclick="event.stopPropagation(); showStatEmailsModal('other_blocks')"
                                            class="text-decoration-none text-zinc-900 stat-number-link"
                                            id="mngr-stat-other">0</a></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Campaign Body Content Preview Card (Delivered Email Preview) -->
            <div class="col-12">
                <div class="card">
                    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2 py-2.5">
                        <div class="d-flex align-items-center gap-2">
                            <h6 class="mb-0 fw-semibold text-zinc-900">
                                <i class="bi bi-file-earmark-richtext me-1.5 text-zinc-500"></i> Rendered Email Body
                            </h6>
                            <span class="badge bg-success-soft text-emerald-800" id="preview-mode-badge" style="font-size: 0.72rem;">
                                Delivered Preview
                            </span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <label for="preview-recipient-select" class="form-label mb-0 text-muted" style="font-size: 0.76rem; white-space: nowrap;">
                                Recipient:
                            </label>
                            <select id="preview-recipient-select" class="form-select form-select-sm" 
                                    style="font-size: 0.78rem; min-width: 220px; max-width: 340px;" 
                                    onchange="onPreviewRecipientChanged(this.value)">
                                <option value="">Loading recipients...</option>
                            </select>
                            <button type="button" class="btn btn-outline-secondary btn-xs" onclick="refreshEmailPreview()" title="Refresh Delivered Email Preview">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                        </div>
                    </div>
                    <!-- Email Metadata Sub-Header -->
                    <div class="px-3 py-2.5 bg-zinc-50 border-bottom" style="font-size: 0.8125rem;">
                        <div class="row g-2 align-items-center">
                            <div class="col-md-7 col-12">
                                <div class="d-flex align-items-baseline mb-1 text-truncate">
                                    <span class="text-zinc-500 fw-medium me-2" style="min-width: 62px; font-size: 0.75rem;">Subject:</span>
                                    <strong id="preview-subject-text" class="text-zinc-900 text-truncate">Loading subject...</strong>
                                </div>
                                <div class="d-flex align-items-baseline text-truncate">
                                    <span class="text-zinc-500 fw-medium me-2" style="min-width: 62px; font-size: 0.75rem;">From:</span>
                                    <span id="preview-from-info" class="text-zinc-800 text-truncate">
                                        <strong id="preview-from-name">...</strong>
                                        <span id="preview-from-email" class="text-zinc-500 ms-1 font-monospace" style="font-size: 0.74rem;">&lt;...&gt;</span>
                                    </span>
                                </div>
                            </div>
                            <div class="col-md-5 col-12">
                                <div class="d-flex align-items-baseline mb-1 text-truncate">
                                    <span class="text-zinc-500 fw-medium me-2" style="min-width: 62px; font-size: 0.75rem;">To:</span>
                                    <span id="preview-recipient-info" class="text-zinc-800 text-truncate fw-medium">Select recipient</span>
                                </div>
                                <div class="d-flex align-items-baseline text-truncate">
                                    <span class="text-zinc-500 fw-medium me-2" style="min-width: 62px; font-size: 0.75rem;">Reply-To:</span>
                                    <span id="preview-reply-to" class="text-zinc-600 font-monospace text-truncate" style="font-size: 0.74rem;">...</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- Sandboxed Email Viewport -->
                    <div class="card-body p-0 position-relative" style="background: #ffffff; border-radius: 0 0 8px 8px;">
                        <iframe id="preview-email-iframe"
                                sandbox="allow-popups allow-popups-to-escape-sandbox"
                                style="width: 100%; min-height: 250px; height: 380px; border: none; display: block; background: #ffffff;"
                                title="Rendered Email Body Preview">
                        </iframe>
                    </div>
                </div>
            </div>

            <!-- Recipient Logs & Transaction JSON Payload -->
            <div class="col-lg-8">
                <div class="card h-100">
                    <div class="card-header">
                        <h6 class="mb-0 fw-semibold text-zinc-900"><i class="bi bi-people me-1.5 text-zinc-500"></i>
                            Recipient-Level Telemetry Logs</h6>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive border-0" style="max-height: 480px; overflow-y: auto;">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-4">Recipient</th>
                                        <th>Decision</th>
                                        <th>Delivery Status</th>
                                        <th class="pe-4">Provider Message ID</th>
                                    </tr>
                                </thead>
                                <tbody id="recipient-logs-table-body">
                                    <tr>
                                        <td colspan="4" class="text-center text-muted py-4">Loading audit logs...</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card h-100">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span class="fw-semibold text-zinc-900"><i class="bi bi-code-slash me-1.5 text-zinc-500"></i>
                            Transaction Audit Payload</span>
                        <button class="btn btn-outline-secondary btn-xs" onclick="copyPayload()"><i
                                class="bi bi-copy"></i> Copy JSON</button>
                    </div>
                    <div class="card-body p-3">
                        <pre class="bg-zinc-50 p-3 rounded-3 text-zinc-700 border mb-0 font-monospace"
                            style="font-size: 0.72rem; max-height: 440px; overflow-y: auto;"
                            id="audit-payload-json">{}</pre>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Drilldown Recipient Emails Modal -->
    <div class="modal fade" id="statEmailsModal" tabindex="-1" aria-labelledby="statEmailsModalTitle"
        aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header py-3 px-4">
                    <div class="d-flex align-items-center gap-2">
                        <h6 class="modal-title fw-semibold text-zinc-900 mb-0" id="statEmailsModalTitle">Recipient
                            Emails</h6>
                        <span class="badge bg-primary-soft text-indigo-700 fw-semibold" id="statEmailsModalCount">0
                            Emails</span>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <!-- Search Box -->
                    <div class="mb-3">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white border-end-0 text-zinc-400"><i
                                    class="bi bi-search"></i></span>
                            <input type="text" id="statEmailsSearchInput" class="form-control border-start-0 ps-0"
                                placeholder="Filter emails, record IDs, or reasons..." oninput="filterModalEmails()">
                        </div>
                    </div>

                    <!-- Recipient Table -->
                    <div class="table-responsive" style="max-height: 380px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Recipient Email</th>
                                    <th>Owner ID</th>
                                    <th>Decision & Status</th>
                                </tr>
                            </thead>
                            <tbody id="statEmailsModalTableBody">
                                <tr>
                                    <td colspan="4" class="text-center py-4 text-muted">No emails loaded.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer py-2 px-4 bg-zinc-50 border-top d-flex justify-content-between">
                    <small class="text-zinc-500" id="statEmailsModalSummary">Showing 0 recipients</small>
                    <button type="button" class="btn btn-outline-secondary btn-sm"
                        data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    @endsection

    @section('extra_scripts')
    <script>
        const campaignId = "{{ $campaign_id ?? $campaignId ?? '' }}";
    let pollInterval = null;
    let currentCampaignLogs = [];
    let currentFilteredEmails = [];
    let selectedRecipientLogId = null;
    let isBatchRunnerActive = false;
    let stopBatchRunnerRequested = false;
    let sessionBatchDispatched = 0;
    let autoStartPending = true;
    let autoStartHaltedDueToError = false;
    let pauseRequestInFlight = false;
    let unloadGracePolls = 0;
    let serverQueueRunnerState = {};
    let activeSleepCancel = null;
    let serverCronStatus = {};
    const runnerSessionKey = `campaign_runner_id:${campaignId}`;
    let previousTabRunnerId = null;
    try {
        previousTabRunnerId = sessionStorage.getItem(runnerSessionKey);
    } catch (e) {}
    const currentRunnerId = (window.crypto && typeof window.crypto.randomUUID === 'function')
        ? window.crypto.randomUUID()
        : (`runner_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`);
    try {
        sessionStorage.setItem(runnerSessionKey, currentRunnerId);
    } catch (e) {}
    const canProcessQueued = @json(
        (auth()->user()?->can('bulk-mail.send') ?? false)
        || (auth()->user()?->can('campaign.create') ?? false)
        || (auth()->user()?->can('team-campaigns.approve') ?? false)
    );

    // Interactive Sidebar Campaigns State
    const serverSidebarData = @json($sidebarCampaigns ?? []);
    let allCampaignsList = Array.isArray(serverSidebarData) ? serverSidebarData : [];
    let currentSidebarFilter = localStorage.getItem('campaign_sidebar_filter') || '';
    let currentSearchQuery = '';

    function initSidebar() {
        if (!currentSidebarFilter) {
            const cur = allCampaignsList.find(c => c.id === campaignId);
            if (cur && ['pending_approval', 'pending_line_manager', 'pending_manager'].includes(cur.status)) {
                currentSidebarFilter = 'pending';
            } else {
                currentSidebarFilter = 'approved';
            }
        }
        setSidebarFilter(currentSidebarFilter, false);

        const savedVisibility = localStorage.getItem('campaign_sidebar_visible');
        if (savedVisibility === 'hidden') {
            applySidebarVisibility(false);
        }
    }

    function setSidebarFilter(filter, save = true) {
        currentSidebarFilter = filter;
        if (save) {
            localStorage.setItem('campaign_sidebar_filter', filter);
        }

        ['pending', 'approved', 'all'].forEach(f => {
            const btn = document.getElementById(`tab-btn-${f}`);
            if (btn) {
                if (f === filter) {
                    btn.classList.add('active');
                } else {
                    btn.classList.remove('active');
                }
            }
        });

        renderSidebarCampaigns();
    }

    function filterCampaignsList() {
        const input = document.getElementById('campaign-search-input');
        currentSearchQuery = (input.value || '').trim().toLowerCase();
        const clearBtn = document.getElementById('btn-clear-search');
        if (clearBtn) {
            if (currentSearchQuery) {
                clearBtn.classList.remove('d-none');
            } else {
                clearBtn.classList.add('d-none');
            }
        }
        renderSidebarCampaigns();
    }

    function clearCampaignSearch() {
        const input = document.getElementById('campaign-search-input');
        if (input) input.value = '';
        currentSearchQuery = '';
        const clearBtn = document.getElementById('btn-clear-search');
        if (clearBtn) clearBtn.classList.add('d-none');
        renderSidebarCampaigns();
    }

    function toggleSidebarView() {
        const sidebarCol = document.getElementById('campaigns-sidebar-col');
        if (!sidebarCol) return;
        const isCurrentlyHidden = sidebarCol.classList.contains('d-none');
        applySidebarVisibility(isCurrentlyHidden);
        localStorage.setItem('campaign_sidebar_visible', isCurrentlyHidden ? 'visible' : 'hidden');
    }

    function applySidebarVisibility(show) {
        const sidebarCol = document.getElementById('campaigns-sidebar-col');
        const mainCol = document.getElementById('campaign-main-col');
        const label = document.getElementById('toggle-sidebar-label');
        if (!sidebarCol || !mainCol) return;

        if (!show) {
            sidebarCol.classList.add('d-none');
            mainCol.className = 'col-12';
            if (label) label.innerText = 'Show Sidebar';
        } else {
            sidebarCol.classList.remove('d-none');
            mainCol.className = 'col-xl-9 col-lg-8 col-12';
            if (label) label.innerText = 'Hide Sidebar';
        }
    }

    function formatTimeAgo(dateStr) {
        if (!dateStr) return '';
        const dt = new Date(dateStr);
        if (isNaN(dt.getTime())) return '';
        const now = new Date();
        const diffMs = now - dt;
        const diffMin = Math.floor(diffMs / 60000);
        if (diffMin < 1) return 'Just now';
        if (diffMin < 60) return `${diffMin}m ago`;
        const diffHrs = Math.floor(diffMin / 60);
        if (diffHrs < 24) return `${diffHrs}h ago`;
        const diffDays = Math.floor(diffHrs / 24);
        if (diffDays === 1) return 'Yesterday';
        if (diffDays < 7) return `${diffDays}d ago`;
        return dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }

    function renderSidebarCampaigns() {
        const listContainer = document.getElementById('sidebar-campaigns-list');
        if (!listContainer) return;

        let pendingCount = 0;
        let approvedCount = 0;

        allCampaignsList.forEach(c => {
            const isP = (c.status === 'pending_approval' || c.status === 'pending_line_manager' || c.status === 'pending_manager');
            if (isP) {
                pendingCount++;
            } else if (c.status !== 'rejected') {
                approvedCount++;
            }
        });

        const countPendingBadge = document.getElementById('count-pending-badge');
        const countApprovedBadge = document.getElementById('count-approved-badge');
        const countAllBadge = document.getElementById('count-all-badge');
        const totalBadge = document.getElementById('sidebar-total-badge');

        if (countPendingBadge) countPendingBadge.innerText = pendingCount;
        if (countApprovedBadge) countApprovedBadge.innerText = approvedCount;
        if (countAllBadge) countAllBadge.innerText = allCampaignsList.length;
        if (totalBadge) totalBadge.innerText = allCampaignsList.length;

        let filtered = allCampaignsList.filter(c => {
            const isP = (c.status === 'pending_approval' || c.status === 'pending_line_manager' || c.status === 'pending_manager');
            if (currentSidebarFilter === 'pending') {
                if (!isP) return false;
            } else if (currentSidebarFilter === 'approved') {
                if (isP || c.status === 'rejected') return false;
            }

            if (currentSearchQuery) {
                const subj = (c.subject || '').toLowerCase();
                const user = (c.user && c.user.username ? c.user.username : (c.creator_username || '')).toLowerCase();
                if (!subj.includes(currentSearchQuery) && !user.includes(currentSearchQuery)) {
                    return false;
                }
            }

            return true;
        });

        const statusSummary = document.getElementById('sidebar-status-summary');
        if (statusSummary) {
            statusSummary.innerText = `Showing ${filtered.length} of ${allCampaignsList.length}`;
        }

        if (filtered.length === 0) {
            let emptyMsg = 'No campaigns found.';
            if (currentSearchQuery) {
                emptyMsg = `No campaigns match "${escapeHtml(currentSearchQuery)}"`;
            } else if (currentSidebarFilter === 'pending') {
                emptyMsg = 'No pending approval campaigns.';
            } else if (currentSidebarFilter === 'approved') {
                emptyMsg = 'No approved campaigns found.';
            }
            listContainer.innerHTML = `
                <div class="text-center py-4 px-2 text-muted" style="font-size: 0.78rem;">
                    <i class="bi bi-inbox fs-4 d-block text-zinc-300 mb-1"></i>
                    ${emptyMsg}
                </div>
            `;
            return;
        }

        let html = '';
        filtered.forEach(c => {
            const isCurrent = (c.id === campaignId);

            let badgeHtml = '';
            if (c.status === 'pending_line_manager') {
                badgeHtml = '<span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Line Mgr</span>';
            } else if (c.status === 'pending_manager') {
                badgeHtml = '<span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Manager</span>';
            } else if (c.status === 'pending_approval') {
                badgeHtml = '<span class="badge bg-warning-soft text-amber-900 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-clock me-0.5"></i> Pending</span>';
            } else if (c.status === 'queued') {
                badgeHtml = '<span class="badge bg-primary-soft text-indigo-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-send me-0.5"></i> Queued</span>';
            } else if (c.status === 'sending') {
                badgeHtml = '<span class="badge bg-primary-soft text-indigo-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-arrow-repeat me-0.5"></i> Sending</span>';
            } else if (c.status === 'completed') {
                badgeHtml = '<span class="badge bg-success-soft text-emerald-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-check2-circle me-0.5"></i> Approved</span>';
            } else if (c.status === 'scheduled') {
                badgeHtml = '<span class="badge bg-secondary-soft text-zinc-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-calendar me-0.5"></i> Sched</span>';
            } else if (c.status === 'rejected') {
                badgeHtml = '<span class="badge bg-danger-soft text-rose-700 flex-shrink-0" style="font-size: 0.65rem;"><i class="bi bi-x-circle me-0.5"></i> Rejected</span>';
            } else {
                badgeHtml = `<span class="badge bg-secondary-soft text-zinc-600 flex-shrink-0" style="font-size: 0.65rem;">${escapeHtml(c.status)}</span>`;
            }

            const sender = (c.user && c.user.username) ? c.user.username : (c.creator_username || '');
            const recCount = c.total_requested ?? 0;
            const timeAgo = formatTimeAgo(c.created_at);

            html += `
                <div class="campaign-sidebar-item p-2 mb-1.5 border ${isCurrent ? 'active-campaign' : 'bg-white border-zinc-200'}"
                     onclick="if ('${c.id}' !== campaignId) { window.location.href = '/campaign/${c.id}'; }">
                    <div class="d-flex justify-content-between align-items-start gap-1 mb-1">
                        <div class="text-truncate ${isCurrent ? 'fw-bold text-indigo-950' : 'fw-semibold text-zinc-900'}"
                             style="font-size: 0.8rem;" title="${escapeHtml(c.subject || 'Untitled Campaign')}">
                            ${escapeHtml(c.subject || 'Untitled Campaign')}
                        </div>
                        ${badgeHtml}
                    </div>
                    <div class="d-flex justify-content-between align-items-center text-zinc-500" style="font-size: 0.7rem;">
                        <span class="d-flex align-items-center gap-1">
                            <i class="bi bi-people" style="font-size: 0.68rem;"></i> ${recCount}
                            ${sender ? `<span class="text-zinc-400">&bull; by ${escapeHtml(sender)}</span>` : ''}
                        </span>
                        <span class="text-zinc-400" style="font-size: 0.68rem;">
                            ${timeAgo}
                        </span>
                    </div>
                    ${isCurrent ? `
                    <div class="mt-1 pt-1 border-top border-indigo-200 d-flex justify-content-between align-items-center" style="font-size: 0.68rem;">
                        <span class="text-indigo-700 fw-semibold"><i class="bi bi-eye-fill me-1"></i> Current Viewing</span>
                        <span class="badge bg-white text-indigo-700 border border-indigo-200" style="font-size: 0.62rem;">Active</span>
                    </div>` : ''}
                </div>
            `;
        });

        listContainer.innerHTML = html;
    }

    function refreshSidebarListAsync() {
        fetch('/api/campaigns/dropdown')
            .then(res => res.json())
            .then(data => {
                if (Array.isArray(data) && data.length > 0) {
                    allCampaignsList = data;
                    renderSidebarCampaigns();
                }
            })
            .catch(err => console.debug("Sidebar async sync error:", err));
    }

    function managerDecision(decision) {
        let remark = "";
        if (decision === 'reject') {
            remark = prompt("Explain why the campaign was rejected (rejection reason is required):");
            if (!remark) {
                alert("Rejection reason is required.");
                return;
            }
        } else {
            remark = prompt("Enter an optional approval remark:", "Approved");
            if (remark === null) return;
        }

        fetch('/api/campaign/approve', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ campaign_id: campaignId, decision, remark })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                alert(data.message);
                fetchCampaignDetails();
                refreshSidebarListAsync();
            } else {
                alert(data.error || "Failed to update campaign.");
            }
        })
        .catch(err => console.error("Error updating campaign status:", err));
    }

    function renderDeliveredEmailPreview(preview) {
        if (!preview) return;

        // Update preview subject
        const subjEl = document.getElementById('preview-subject-text');
        if (subjEl) subjEl.innerText = preview.subject || '(No Subject)';

        // Update Sender Name and Email
        const fromNameEl = document.getElementById('preview-from-name');
        if (fromNameEl) fromNameEl.innerText = preview.from_name || 'Sender';

        const fromEmailEl = document.getElementById('preview-from-email');
        if (fromEmailEl) fromEmailEl.innerText = preview.from_email ? `<${preview.from_email}>` : '';

        // Update Reply-To Address
        const replyToEl = document.getElementById('preview-reply-to');
        if (replyToEl) replyToEl.innerText = preview.reply_to || preview.from_email || 'support@b2bexportsllc.com';

        // Update recipient info in preview header
        const infoEl = document.getElementById('preview-recipient-info');
        if (infoEl) {
            let infoText = preview.recipient_email || 'No recipient email';
            if (preview.recipient_name && preview.recipient_name !== preview.recipient_email) {
                infoText = `${preview.recipient_name} <${preview.recipient_email}>`;
            }
            if (preview.is_sample) {
                infoText += ' (Sample Preview)';
            }
            infoEl.innerText = infoText;
        }

        // Update preview badge
        const badgeEl = document.getElementById('preview-mode-badge');
        if (badgeEl) {
            if (preview.is_sample) {
                badgeEl.className = 'badge bg-warning-soft text-amber-800';
                badgeEl.innerText = 'Draft Sample Preview';
            } else {
                badgeEl.className = 'badge bg-success-soft text-emerald-800';
                badgeEl.innerText = 'Delivered Preview';
            }
        }

        // Render full HTML document safely inside the sandboxed iframe
        const iframe = document.getElementById('preview-email-iframe');
        if (iframe) {
            iframe.srcdoc = preview.full_document || preview.html || '<i>(No content rendered)</i>';
            iframe.onload = function() {
                try {
                    const doc = iframe.contentDocument || iframe.contentWindow.document;
                    if (doc && doc.body) {
                        const newHeight = Math.min(Math.max(doc.body.scrollHeight + 30, 260), 650);
                        iframe.style.height = newHeight + 'px';
                    }
                } catch(e) {}
            };
        }
    }

    function syncRecipientSelector(logs, preferredLogId = null) {
        const select = document.getElementById('preview-recipient-select');
        if (!select) return;

        if (!logs || logs.length === 0) {
            select.innerHTML = '<option value="">(No recipients recorded)</option>';
            select.disabled = true;
            return;
        }

        select.disabled = false;
        const currentVal = selectedRecipientLogId !== null
            ? String(selectedRecipientLogId)
            : (preferredLogId !== null ? String(preferredLogId) : select.value);
        let optionsHtml = '';
        let matched = false;

        logs.forEach(l => {
            const isApproved = l.decision === 'approved';
            const statusLabel = isApproved ? (l.delivery_status || 'approved') : (l.decision_reason || 'blocked');
            const isSelected = String(l.id) === String(currentVal);
            if (isSelected) matched = true;

            optionsHtml += `<option value="${l.id}" ${isSelected ? 'selected' : ''}>${escapeHtml(l.email)} [${statusLabel}]</option>`;
        });

        select.innerHTML = optionsHtml;

        if (!matched && logs.length > 0) {
            const firstApproved = logs.find(l => l.decision === 'approved') || logs[0];
            selectedRecipientLogId = firstApproved.id;
            select.value = firstApproved.id;
        }
    }

    function onPreviewRecipientChanged(logId) {
        selectedRecipientLogId = logId;
        refreshEmailPreview();
    }

    function refreshEmailPreview() {
        const url = `/api/campaign/${campaignId}/preview` + (selectedRecipientLogId ? `?recipient_log_id=${selectedRecipientLogId}` : '');
        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data.preview) {
                    renderDeliveredEmailPreview(data.preview);
                }
            })
            .catch(err => console.error("Error refreshing email preview:", err));
    }

    function selectRecipientForPreview(logId) {
        selectedRecipientLogId = logId;
        const select = document.getElementById('preview-recipient-select');
        if (select) {
            select.value = logId;
        }
        refreshEmailPreview();
        const previewCard = document.getElementById('preview-email-iframe');
        if (previewCard) {
            previewCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    function fetchCampaignDetails() {
        const queryParam = selectedRecipientLogId ? `?recipient_log_id=${selectedRecipientLogId}` : '';
        fetch(`/api/campaign/${campaignId}${queryParam}`, {
            headers: { 'Accept': 'application/json' }
        })
            .then(async res => {
                const payload = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(payload.error || payload.message || `HTTP ${res.status}`);
                }
                return payload;
            })
            .then(data => {
                const c = data.campaign;
                const logs = data.recipient_logs;
                currentCampaignLogs = logs || [];
                serverCronStatus = data.cron_status || {};

                syncRecipientSelector(logs, data.rendered_preview ? data.rendered_preview.recipient_log_id : null);

                if (data.rendered_preview) {
                    renderDeliveredEmailPreview(data.rendered_preview);
                    if (data.rendered_preview.recipient_log_id && !selectedRecipientLogId) {
                        selectedRecipientLogId = data.rendered_preview.recipient_log_id;
                        const sel = document.getElementById('preview-recipient-select');
                        if (sel) sel.value = selectedRecipientLogId;
                    }
                }

                // Sync current campaign in sidebar list if status updated
                if (c && allCampaignsList) {
                    const idx = allCampaignsList.findIndex(item => item.id === c.id);
                    if (idx !== -1) {
                        const existing = allCampaignsList[idx];
                        if (existing.status !== c.status || existing.total_approved !== c.total_approved) {
                            existing.status = c.status;
                            existing.total_approved = c.total_approved;
                            existing.total_requested = c.total_requested;
                            renderSidebarCampaigns();
                        }
                    }
                }

                document.getElementById('camp-subject').innerText = c.subject;
                const createdDate = parseServerDate(c.created_at_iso || c.created_at);
                const dateStr = createdDate ? createdDate.toLocaleString() : (c.created_at || 'N/A');
                const scheduledDate = parseServerDate(c.scheduled_at_iso || c.scheduled_at);
                const schedMeta = scheduledDate ? ` • Scheduled: ${scheduledDate.toLocaleString()}` : '';
                const teamName = c.team || 'Unassigned';
                const managerName = c.manager_sf_name || c.manager_local_username || 'None';
                const replyTo = c.reply_to || (c.creator_email || (c.user && c.user.email ? c.user.email : 'support@b2bexportsllc.com'));
                document.getElementById('camp-meta').innerText = `From: ${c.from_address} • Reply-To: ${replyTo} • Domain: ${c.sending_domain} • Team: ${teamName} • Manager: ${managerName} • Created: ${dateStr}${schedMeta}`;

                const campBodyEl = document.getElementById('camp-body-content');
                if (campBodyEl) {
                    campBodyEl.innerHTML = c.body || '<i>(No body content)</i>';
                }

                document.getElementById('sum-requested').innerText = c.total_requested;
                document.getElementById('sum-approved').innerText = c.total_approved;
                document.getElementById('sum-blocked').innerText = c.total_blocked;

                const attachDiv = document.getElementById('camp-attachments-container');
                if (data.attachments_list && data.attachments_list.length > 0) {
                    let attachHtml = '<span class="stat-label mb-0 me-1">Attachments:</span>';
                    data.attachments_list.forEach(att => {
                        const sizeStr = att.formatted_size ? ` (${att.formatted_size})` : '';
                        attachHtml += `
                            <span class="attachment-tag">
                                <i class="bi bi-paperclip text-zinc-400"></i> ${escapeHtml(att.original_filename)}${sizeStr}
                                <a href="${att.download_url}" class="text-zinc-600 hover:text-zinc-900 ms-1" target="_blank" title="Download Attachment"><i class="bi bi-download"></i></a>
                            </span>
                        `;
                    });
                    attachDiv.innerHTML = attachHtml;
                } else if (c.attachments) {
                    try {
                        const files = JSON.parse(c.attachments);
                        if (files && files.length > 0) {
                            let attachHtml = '<span class="stat-label mb-0 me-1">Attachments:</span>';
                            files.forEach(f => {
                                attachHtml += `
                                    <span class="attachment-tag">
                                        <i class="bi bi-paperclip text-zinc-400"></i> ${escapeHtml(f)}
                                        <a href="/download/attachment/${campaignId}/${encodeURIComponent(f)}" class="text-zinc-600 hover:text-zinc-900 ms-1" target="_blank"><i class="bi bi-download"></i></a>
                                    </span>
                                `;
                            });
                            attachDiv.innerHTML = attachHtml;
                        } else {
                            attachDiv.innerHTML = '';
                        }
                    } catch(e) {
                        attachDiv.innerHTML = '';
                    }
                } else {
                    attachDiv.innerHTML = '';
                }

                let deliveredCount = 0;
                let processedCount = 0;
                logs.forEach(l => {
                    if (l.delivery_status in { 'delivered': 1, 'opened': 1, 'unsubscribed': 1 }) {
                        deliveredCount++;
                    }
                    if (l.delivery_status !== 'queued' && l.delivery_status !== 'pending_approval' && l.delivery_status !== 'scheduled') {
                        processedCount++;
                    }
                });
                document.getElementById('sum-delivered').innerText = deliveredCount;

                let spamCount = 0;
                let notOwnerCount = 0;
                let optOutCount = 0;
                let otherBlockCount = 0;

                logs.forEach(l => {
                    if (l.decision === 'blocked') {
                        if (l.decision_reason === 'GLOBAL_SUPPRESSION') spamCount++;
                        else if (l.decision_reason === 'DIFFERENT_OWNER') notOwnerCount++;
                        else if (l.decision_reason === 'EMAIL_OPT_OUT') optOutCount++;
                        else otherBlockCount++;
                    }
                });

                document.getElementById('mngr-stat-spam').innerText = spamCount;
                document.getElementById('mngr-stat-owner').innerText = notOwnerCount;
                document.getElementById('mngr-stat-optout').innerText = optOutCount;
                document.getElementById('mngr-stat-other').innerText = otherBlockCount;

                const alertContainer = document.getElementById('approval-alert-container');
                const approvalCard = document.getElementById('manager-approval-card');
                const currentUserId = {{ (int) (session('user_id') ?: (Auth::id() ?? 0)) }};
                const currentUserRole = @json(Auth::user()?->isAdminRole() ? 'admin' : (Auth::user()?->effectiveRoleSlug() ?? session('role', '')));
                const hasApprovePermission = @json(auth()->user()?->can('team-campaigns.approve') ?? false);

                const isPendingLine = (c.status === 'pending_line_manager');
                const isPendingMgr = (c.status === 'pending_manager');
                const isPendingLegacy = (c.status === 'pending_approval');
                const isPending = isPendingLine || isPendingMgr || isPendingLegacy;

                const senderUsername = document.getElementById('camp-sender-username');
                if (senderUsername) senderUsername.innerText = c.creator_name || c.creator_username || 'Unknown';
                const senderEmpId = document.getElementById('camp-sender-empid');
                if (senderEmpId) senderEmpId.innerText = c.creator_emp_id || 'N/A';

                // Authorization check
                let canApprove = false;
                if (hasApprovePermission && currentUserRole === 'admin') {
                    canApprove = isPending;
                } else if (hasApprovePermission && isPendingLine && currentUserRole === 'line_manager') {
                    canApprove = (c.current_approver_id == currentUserId || c.line_manager_id == currentUserId);
                } else if (hasApprovePermission && isPendingMgr && currentUserRole === 'manager') {
                    canApprove = (c.current_approver_id == currentUserId || c.manager_user_id == currentUserId);
                } else if (hasApprovePermission && isPendingLegacy) {
                    if (c.current_approver_id) {
                        canApprove = (c.current_approver_id == currentUserId);
                    } else if (currentUserRole === 'line_manager') {
                        canApprove = (c.line_manager_id == currentUserId);
                    } else if (currentUserRole === 'manager') {
                        canApprove = (c.manager_user_id == currentUserId && !c.line_manager_id);
                    }
                }

                if (approvalCard) {
                    if (canApprove) {
                        approvalCard.classList.remove('d-none');
                        const cardHeading = approvalCard.querySelector('h6');
                        if (cardHeading) {
                            if (isPendingLine || currentUserRole === 'line_manager') {
                                cardHeading.innerHTML = '<i class="bi bi-shield-check me-1.5 text-amber-700"></i> Line Manager Authorization Required';
                            } else {
                                cardHeading.innerHTML = '<i class="bi bi-shield-check me-1.5 text-amber-700"></i> Manager Authorization Required';
                            }
                        }
                    } else {
                        approvalCard.classList.add('d-none');
                    }
                }

                if (isPendingLine) {
                    const approver = c.current_approver_name || c.current_approver_username || 'Line Manager';
                    alertContainer.innerHTML = `
                        <div class="p-3 rounded-3 bg-warning-soft border border-warning-subtle d-flex align-items-center gap-2">
                            <i class="bi bi-clock-history text-amber-700"></i>
                            <span class="text-amber-900" style="font-size: 0.8125rem;"><strong>Pending Line Manager Approval:</strong> Awaiting Line Manager (<strong>${escapeHtml(approver)}</strong>) authorization.</span>
                        </div>
                    `;
                } else if (isPendingMgr) {
                    const approver = c.current_approver_name || c.current_approver_username || 'Manager';
                    alertContainer.innerHTML = `
                        <div class="p-3 rounded-3 bg-warning-soft border border-warning-subtle d-flex align-items-center gap-2">
                            <i class="bi bi-clock-history text-amber-700"></i>
                            <span class="text-amber-900" style="font-size: 0.8125rem;"><strong>Pending Manager Approval:</strong> Awaiting Manager (<strong>${escapeHtml(approver)}</strong>) authorization.</span>
                        </div>
                    `;
                } else if (isPendingLegacy) {
                    alertContainer.innerHTML = `
                        <div class="p-3 rounded-3 bg-warning-soft border border-warning-subtle d-flex align-items-center gap-2">
                            <i class="bi bi-clock-history text-amber-700"></i>
                            <span class="text-amber-900" style="font-size: 0.8125rem;"><strong>Pending Approval:</strong> This campaign is currently pending authorization.</span>
                        </div>
                    `;
                } else if (c.status === 'rejected') {
                    const rejecter = c.rejecter_name || c.rejecter_username || c.approver_name || c.approver_username || 'Approver';
                    const reason = c.rejection_reason || c.approval_remark || '';
                    const remarkText = reason ? `<br><span class="text-rose-700">Reason: ${escapeHtml(reason)}</span>` : '';
                    alertContainer.innerHTML = `
                        <div class="p-3 rounded-3 bg-danger-soft border border-danger-subtle d-flex align-items-center gap-2">
                            <i class="bi bi-x-circle text-rose-700"></i>
                            <span class="text-rose-900" style="font-size: 0.8125rem;"><strong>Rejected Campaign:</strong> Rejected by <strong>${escapeHtml(rejecter)}</strong>.${remarkText}</span>
                        </div>
                    `;
                } else if (c.status === 'scheduled') {
                    const schedDt = parseServerDate(c.scheduled_at_iso || c.scheduled_at);
                    const schedLabel = schedDt ? schedDt.toLocaleString() : 'Scheduled time';
                    const utcLabel = schedDt ? schedDt.toLocaleString('en-US', { timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short' }) + ' UTC' : '';
                    const isDueNow = !schedDt || schedDt.getTime() <= Date.now();
                    const countdownText = (!isDueNow && schedDt) ? ` (starts in ${formatCountdown(schedDt.getTime() - Date.now())})` : '';
                    const approverLine = c.approved_by
                        ? ` Approved by <strong>${escapeHtml(c.approver_name || c.approver_username || 'System')}</strong>.`
                        : '';
                    if (isDueNow) {
                        alertContainer.innerHTML = `
                            <div class="p-3 rounded-3 bg-info-subtle border border-info-subtle d-flex align-items-center gap-2">
                                <i class="bi bi-hourglass-split text-indigo-700"></i>
                                <span class="text-zinc-900" style="font-size: 0.8125rem;"><strong>Scheduled Dispatch Due:</strong> Scheduled time (${escapeHtml(schedLabel)}${utcLabel ? ' / ' + escapeHtml(utcLabel) : ''}) has arrived. Queuing recipients for dispatch...${approverLine}</span>
                            </div>
                        `;
                    } else {
                        alertContainer.innerHTML = `
                            <div class="p-3 rounded-3 bg-info-subtle border border-info-subtle d-flex align-items-center gap-2">
                                <i class="bi bi-calendar-check text-indigo-700"></i>
                                <span class="text-zinc-900" style="font-size: 0.8125rem;"><strong>Scheduled for Dispatch:</strong> Queued for <strong>${escapeHtml(schedLabel)}</strong>${utcLabel ? ` (${escapeHtml(utcLabel)})` : ''}${escapeHtml(countdownText)}.${approverLine}</span>
                            </div>
                        `;
                    }
                } else if (c.approved_by || ['queued', 'sending', 'completed'].includes(c.status)) {
                    const approver = c.approver_name || c.approver_username || 'System';
                    const remarkText = c.approval_remark ? `<br><span class="text-zinc-600">Remark: ${escapeHtml(c.approval_remark)}</span>` : '';
                    alertContainer.innerHTML = `
                        <div class="p-3 rounded-3 bg-success-soft border border-success-subtle d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle text-emerald-700"></i>
                            <span class="text-emerald-900" style="font-size: 0.8125rem;"><strong>Approved:</strong> Authorized by <strong>${escapeHtml(approver)}</strong>.${remarkText}</span>
                        </div>
                    `;
                } else {
                    alertContainer.innerHTML = '';
                }

                const bar = document.getElementById('camp-progress-bar');
                const badge = document.getElementById('camp-status-badge');
                
                let progressPercent = c.total_requested > 0 
                    ? Math.round((processedCount / c.total_requested) * 100) 
                    : 0;

                bar.style.width = progressPercent + '%';
                document.getElementById('camp-progress-text').innerText = `${progressPercent}% Complete`;

                if (c.status === 'completed') {
                    badge.className = 'badge bg-success-soft';
                    badge.innerText = 'Completed';
                    bar.style.backgroundColor = '#059669';
                    clearInterval(pollInterval);
                } else if (c.status === 'sending') {
                    badge.className = 'badge bg-primary-soft';
                    badge.innerText = 'Sending';
                } else if (c.status === 'queued') {
                    badge.className = 'badge bg-warning-soft';
                    badge.innerText = 'Queued';
                } else if (c.status === 'pending_line_manager') {
                    badge.className = 'badge bg-warning-soft';
                    badge.innerText = 'Pending Line Manager';
                    bar.style.backgroundColor = '#d97706';
                } else if (c.status === 'pending_manager') {
                    badge.className = 'badge bg-warning-soft';
                    badge.innerText = 'Pending Manager';
                    bar.style.backgroundColor = '#d97706';
                } else if (c.status === 'pending_approval') {
                    badge.className = 'badge bg-warning-soft';
                    badge.innerText = 'Pending Approval';
                    bar.style.backgroundColor = '#d97706';
                } else if (c.status === 'rejected') {
                    badge.className = 'badge bg-danger-soft';
                    badge.innerText = 'Rejected';
                    bar.style.backgroundColor = '#e11d48';
                    clearInterval(pollInterval);
                } else if (c.status === 'scheduled') {
                    badge.className = 'badge bg-secondary-soft';
                    badge.innerText = 'Scheduled';
                    bar.style.backgroundColor = '#09090b';
                } else {
                    badge.className = 'badge bg-secondary-soft';
                    badge.innerText = 'Draft';
                }

                renderLogs(logs);
                formatAuditPayload(c, logs);
                serverQueueRunnerState = data.queue_runner || {};
                if (isBatchRunnerActive && serverQueueRunnerState.paused && !stopBatchRunnerRequested) {
                    stopBatchRunnerRequested = true;
                    cancelRunnerSleep();
                }
                maybeAutoStartQueueRunner(c, logs, serverQueueRunnerState);
                updateQueuedRunnerButton(c, logs);
            })
            .catch(err => {
                console.error("Error fetching campaign details:", err);
                const alertEl = document.getElementById('approval-alert-container');
                if (alertEl) {
                    alertEl.innerHTML = `<div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle me-1.5"></i> Unable to load campaign details: ${escapeHtml(err.message || 'Server error')}</div>`;
                }
                const subj = document.getElementById('camp-subject');
                if (subj && subj.innerText === 'Loading Subject...') {
                    subj.innerText = 'Unable to load campaign';
                }
                clearInterval(pollInterval);
            });
    }

    function showStatEmailsModal(category) {
        if (!currentCampaignLogs || currentCampaignLogs.length === 0) {
            alert("Logs not loaded yet. Please wait...");
            return;
        }

        let title = 'Recipient Emails';
        let filtered = [];

        if (category === 'requested') {
            title = 'Total Requested Recipients';
            filtered = currentCampaignLogs;
        } else if (category === 'approved') {
            title = 'Approved & Sent Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'approved');
        } else if (category === 'blocked') {
            title = 'Blocked (Ineligible) Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'blocked');
        } else if (category === 'delivered') {
            title = 'Delivered Inboxes';
            filtered = currentCampaignLogs.filter(l => l.delivery_status in { 'delivered': 1, 'opened': 1, 'unsubscribed': 1 });
        } else if (category === 'suppression') {
            title = 'Global Suppression Blocked Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'blocked' && l.decision_reason === 'GLOBAL_SUPPRESSION');
        } else if (category === 'owner') {
            title = 'Different Owner Blocked Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'blocked' && l.decision_reason === 'DIFFERENT_OWNER');
        } else if (category === 'optout') {
            title = 'Salesforce Opt-Out Blocked Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'blocked' && l.decision_reason === 'EMAIL_OPT_OUT');
        } else if (category === 'other_blocks') {
            title = 'Other Policy Blocked Recipients';
            filtered = currentCampaignLogs.filter(l => l.decision === 'blocked' && !['GLOBAL_SUPPRESSION', 'DIFFERENT_OWNER', 'EMAIL_OPT_OUT'].includes(l.decision_reason));
        }

        currentFilteredEmails = filtered;
        document.getElementById('statEmailsModalTitle').innerText = title;
        document.getElementById('statEmailsModalCount').innerText = `${filtered.length} Emails`;
        document.getElementById('statEmailsSearchInput').value = '';

        renderModalEmailsTable(filtered);

        const myModal = new bootstrap.Modal(document.getElementById('statEmailsModal'));
        myModal.show();
    }

    function filterModalEmails() {
        const query = (document.getElementById('statEmailsSearchInput').value || '').toLowerCase().trim();
        if (!query) {
            renderModalEmailsTable(currentFilteredEmails);
            return;
        }

        const matches = currentFilteredEmails.filter(l => {
            return (l.email && l.email.toLowerCase().includes(query)) ||
                   (l.salesforce_record_id && l.salesforce_record_id.toLowerCase().includes(query)) ||
                   (l.record_owner_id && l.record_owner_id.toLowerCase().includes(query)) ||
                   (l.decision_reason && l.decision_reason.toLowerCase().includes(query)) ||
                   (l.delivery_status && l.delivery_status.toLowerCase().includes(query));
        });

        renderModalEmailsTable(matches);
    }

    function renderModalEmailsTable(items) {
        const tbody = document.getElementById('statEmailsModalTableBody');
        const summary = document.getElementById('statEmailsModalSummary');
        summary.innerText = `Showing ${items.length} of ${currentFilteredEmails.length} recipients`;

        if (!items || items.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-center py-4 text-muted">No matching recipient emails found.</td></tr>';
            return;
        }

        let html = '';
        items.forEach(l => {
            const decBadge = l.decision === 'approved'
                ? '<span class="badge bg-success-soft">Approved</span>'
                : '<span class="badge bg-danger-soft">Blocked</span>';

            let statusDetail = '';
            if (l.decision === 'blocked') {
                const reasonLabels = {
                    "EMAIL_OPT_OUT": "Salesforce Opt-Out",
                    "GLOBAL_SUPPRESSION": "Global Suppression List",
                    "DIFFERENT_OWNER": "Different Owner ID",
                    "INVALID_EMAIL": "Not in CRM",
                    "INACTIVE_RECORD": "Inactive Record",
                    "MISSING_CONSENT": "Missing GDPR Consent",
                    "COMPLIANCE_RULE": "Duplicate / Policy Block"
                };
                statusDetail = `<div class="text-rose-700 fw-medium" style="font-size: 0.76rem;">${reasonLabels[l.decision_reason] || l.decision_reason}</div>`;
            } else {
                statusDetail = `<div class="text-zinc-600 font-monospace" style="font-size: 0.74rem;">${l.delivery_status}</div>`;
            }

            html += `
                <tr>
                    <td class="ps-3">
                        <div class="fw-semibold text-zinc-900">${escapeHtml(l.email)}</div>
                    </td>
                    <td><span class="text-zinc-700" style="font-size: 0.78rem;">${escapeHtml(l.record_owner_id || 'N/A')}</span></td>
                    <td>
                        <div class="d-flex align-items-center gap-1.5 flex-wrap">
                            ${decBadge}
                            ${statusDetail}
                        </div>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    function renderLogs(logs) {
        const tbody = document.getElementById('recipient-logs-table-body');
        if (logs.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-center py-4 text-muted">No recipient logs found.</td></tr>';
            return;
        }

        let html = '';
        logs.forEach(l => {
            const decBadge = l.decision === 'approved'
                ? '<span class="badge bg-success-soft">Approved</span>'
                : '<span class="badge bg-danger-soft">Blocked</span>';

            let statusHtml = '';
            if (l.decision === 'blocked') {
                const reasonLabels = {
                    "EMAIL_OPT_OUT": "Salesforce Opt-Out",
                    "GLOBAL_SUPPRESSION": "Suppressed",
                    "DIFFERENT_OWNER": "Wrong Owner",
                    "INVALID_EMAIL": "Not in CRM",
                    "INACTIVE_RECORD": "Inactive Record",
                    "MISSING_CONSENT": "GDPR Missing Consent"
                };
                statusHtml = `<span class="text-rose-700" style="font-size: 0.775rem;"><i class="bi bi-slash-circle me-1"></i>${reasonLabels[l.decision_reason] || l.decision_reason}</span>`;
            } else {
                const statusBadges = {
                    "pending_approval": '<span class="badge bg-warning-soft">Pending Approval</span>',
                    "queued": '<span class="badge bg-warning-soft">Queued</span>',
                    "sent": '<span class="badge bg-secondary-soft">Sent</span>',
                    "delivered": '<span class="badge bg-success-soft">Delivered</span>',
                    "opened": '<span class="badge bg-secondary-soft text-zinc-900">Opened</span>',
                    "bounce": '<span class="badge bg-danger-soft">Bounced</span>',
                    "spam_complaint": '<span class="badge bg-danger-soft">Spam</span>',
                    "unsubscribed": '<span class="badge bg-secondary-soft">Unsubscribed</span>',
                    "failed": '<span class="badge bg-danger-soft">Failed</span>',
                    "scheduled": '<span class="badge bg-secondary-soft">Scheduled</span>'
                };
                const isRetrying = l.delivery_status === 'queued' && (l.next_retry_at || (l.error_message && (l.error_message.includes('Rate limit hit') || l.error_message.includes('scheduled for retry'))));
                if (isRetrying) {
                    statusHtml = '<span class="badge bg-warning-soft text-amber-800"><i class="bi bi-clock-history me-1"></i>Retrying</span>';
                } else if (l.delivery_status === 'bounce') {
                    const bt = String(l.bounce_type || '').toLowerCase();
                    if (bt === 'hard_bounce') {
                        statusHtml = '<span class="badge bg-danger-soft">Hard Bounce</span>';
                    } else if (bt === 'soft_bounce') {
                        statusHtml = '<span class="badge bg-warning-soft text-amber-800">Soft Bounce</span>';
                    } else {
                        statusHtml = statusBadges.bounce;
                    }
                } else {
                    statusHtml = statusBadges[l.delivery_status] || l.delivery_status;
                }
            }

            let errorText = '';
            if (l.error_message) {
                const isRetryWait = l.error_message.includes('Rate limit hit') || l.error_message.includes('scheduled for retry');
                const textColor = isRetryWait ? 'text-amber-700' : 'text-rose-600';
                const icon = isRetryWait ? 'bi-clock-history' : 'bi-exclamation-triangle';
                errorText = `<div class="${textColor}" style="font-size: 0.72rem; margin-top: 2px;"><i class="bi ${icon}"></i> ${escapeHtml(l.error_message)}</div>`;
            }

            html += `
                <tr style="cursor: pointer;" onclick="selectRecipientForPreview(${l.id})" title="Click to preview delivered email for this recipient">
                    <td class="ps-4">
                        <div class="fw-semibold text-zinc-900 d-flex align-items-center gap-1.5">
                            <span>${escapeHtml(l.email)}</span>
                            <span class="text-primary opacity-75" title="Preview recipient email" style="font-size: 0.75rem;"><i class="bi bi-eye"></i></span>
                        </div>
                    </td>
                    <td>${decBadge}</td>
                    <td>${statusHtml}</td>
                    <td class="pe-4">
                        <code class="text-zinc-600" style="font-size: 0.72rem;">${escapeHtml(l.provider_message_id || 'N/A')}</code>
                        ${errorText}
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    function formatAuditPayload(campaign, logs) {
        const payload = {
            "transaction_id": campaign.id,
            "campaign_id": campaign.id,
            "requested_by_user_id": campaign.user_id,
            "requested_at": campaign.created_at,
            "subject": campaign.subject,
            "sending_domain": campaign.sending_domain,
            "from_address": campaign.from_address,
            "reply_to": campaign.reply_to,
            "attachments": campaign.attachments ? JSON.parse(campaign.attachments) : [],
            "total_requested": campaign.total_requested,
            "total_approved": campaign.total_approved,
            "total_blocked": campaign.total_blocked,
            "validation_version": "v1.2-compliance-rules",
            "salesforce_validation_timestamp": campaign.created_at,
            "scheduled_at": campaign.scheduled_at_iso || campaign.scheduled_at || null,
            "status": campaign.status,
            "recipients_audit_summary": logs.map(l => ({
                "salesforce_record_id": l.salesforce_record_id,
                "salesforce_object": l.salesforce_object,
                "record_owner_id": l.record_owner_id,
                "decision": l.decision,
                "decision_reason": l.decision_reason,
                "delivery_status": l.delivery_status,
                "validated_at": l.validated_at
            }))
        };

        document.getElementById('audit-payload-json').textContent = JSON.stringify(payload, null, 2);
    }

    function copyPayload() {
        const text = document.getElementById('audit-payload-json').textContent;
        navigator.clipboard.writeText(text).then(() => {
            alert("Audit JSON copied!");
        });
    }

    function sleepMs(ms) {
        return new Promise(resolve => setTimeout(resolve, ms));
    }

    function cancelRunnerSleep() {
        if (typeof activeSleepCancel === 'function') {
            const cancel = activeSleepCancel;
            activeSleepCancel = null;
            cancel();
        }
    }

    function sleepInterruptibleMs(ms) {
        if (stopBatchRunnerRequested || ms <= 0) {
            return Promise.resolve();
        }
        return new Promise(resolve => {
            let done = false;
            const finish = () => {
                if (done) return;
                done = true;
                clearTimeout(timer);
                if (activeSleepCancel === finish) {
                    activeSleepCancel = null;
                }
                resolve();
            };
            const timer = setTimeout(finish, ms);
            activeSleepCancel = finish;
        });
    }

    function parseServerDate(dateStr) {
        if (!dateStr) return null;
        const raw = String(dateStr).trim();
        if (!raw) return null;
        if (/(Z|[+-]\d{2}:?\d{2})$/i.test(raw)) {
            const d = new Date(raw);
            return isNaN(d.getTime()) ? null : d;
        }
        const normalized = raw.includes('T') ? `${raw}Z` : `${raw.replace(' ', 'T')}Z`;
        const d = new Date(normalized);
        if (!isNaN(d.getTime())) return d;
        const fallback = new Date(raw);
        return isNaN(fallback.getTime()) ? null : fallback;
    }

    function formatCountdown(ms) {
        if (ms <= 0) return 'now';
        const totalSec = Math.ceil(ms / 1000);
        const hrs = Math.floor(totalSec / 3600);
        const mins = Math.floor((totalSec % 3600) / 60);
        const secs = totalSec % 60;
        const parts = [];
        if (hrs > 0) parts.push(`${hrs}h`);
        if (mins > 0 || hrs > 0) parts.push(`${mins}m`);
        parts.push(`${secs}s`);
        return parts.join(' ');
    }

    function countReadyQueuedRecipients(logs) {
        return Array.isArray(logs)
            ? logs.filter(l => l.decision === 'approved' && l.delivery_status === 'queued' && !l.sent_at).length
            : 0;
    }

    function countScheduledRecipients(logs) {
        return Array.isArray(logs)
            ? logs.filter(l => l.decision === 'approved' && l.delivery_status === 'scheduled' && !l.sent_at).length
            : 0;
    }

    function countQueuedRecipients(logs) {
        return countReadyQueuedRecipients(logs) + countScheduledRecipients(logs);
    }

    function isCampaignScheduleDue(campaign) {
        if (!campaign || campaign.status !== 'scheduled') return false;
        const schedDate = parseServerDate(campaign.scheduled_at_iso || campaign.scheduled_at);
        if (!schedDate) return true;
        return schedDate.getTime() <= Date.now();
    }

    function setQueueRunnerStatus(alertClass, text) {
        const statusEl = document.getElementById('queued-runner-status');
        if (!statusEl) return;
        statusEl.className = `${alertClass} py-2 px-3 mt-3 mb-0`;
        statusEl.innerText = text;
    }

    function clearQueueRunnerStatus() {
        const statusEl = document.getElementById('queued-runner-status');
        if (!statusEl) return;
        statusEl.className = 'alert alert-info py-2 px-3 mt-3 mb-0 d-none';
        statusEl.innerText = '';
    }

    function releaseRunnerLeaseBestEffort() {
        if (!campaignId || !currentRunnerId) return;
        fetch(`/api/campaign/${campaignId}/queue-runner/release`, {
            method: 'POST',
            keepalive: true,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ runner_id: currentRunnerId })
        }).catch(() => {});
    }

    function maybeAutoStartQueueRunner(campaign, logs, queueRunner) {
        if (!campaign) return;

        const queuedCount = countQueuedRecipients(logs);
        const runnerState = queueRunner || {};
        const isScheduled = campaign.status === 'scheduled';
        const scheduleDue = isScheduled && isCampaignScheduleDue(campaign);

        // Show visible queue status for waiting scheduled campaigns and keep polling for due time
        if (isScheduled && !scheduleDue) {
            const schedDate = parseServerDate(campaign.scheduled_at_iso || campaign.scheduled_at);
            const msRemaining = schedDate ? Math.max(0, schedDate.getTime() - Date.now()) : 0;
            const schedStr = schedDate ? schedDate.toLocaleString() : 'scheduled time';
            const cronHint = (serverCronStatus && serverCronStatus.cron_active === false)
                ? ' Keep this page open or run server cron for automatic dispatch at the scheduled time.'
                : ' Waiting for scheduled dispatch time...';
            setQueueRunnerStatus(
                'alert alert-info',
                `Scheduled Queue Status: ${queuedCount} recipient(s) queued for dispatch at ${schedStr} (starts in ${formatCountdown(msRemaining)}).${cronHint}`
            );
            return;
        }

        if (runnerState.paused) {
            autoStartPending = false;
            if (queuedCount > 0 && (['approved', 'queued', 'sending'].includes(campaign.status) || scheduleDue)) {
                setQueueRunnerStatus(
                    'alert alert-warning',
                    `Queue runner paused (${queuedCount} queued remaining). Click "Run Queued Emails" to resume.`
                );
            }
            return;
        }

        if (!isBatchRunnerActive && queuedCount > 0 && (['approved', 'queued', 'sending'].includes(campaign.status) || scheduleDue)) {
            if (!canProcessQueued) {
                setQueueRunnerStatus(
                    'alert alert-info',
                    `Queue Status: ${queuedCount} recipient(s) queued for dispatch.`
                );
            } else if (!runnerState.active && autoStartHaltedDueToError) {
                setQueueRunnerStatus(
                    'alert alert-warning',
                    `Queue Status: ${queuedCount} recipient(s) queued. Click "Run Queued Emails" to resume dispatch.`
                );
            }
        } else if (!isBatchRunnerActive && queuedCount === 0 && ['completed', 'rejected'].includes(campaign.status)) {
            clearQueueRunnerStatus();
        }

        if (!autoStartPending || autoStartHaltedDueToError || isBatchRunnerActive || stopBatchRunnerRequested) {
            return;
        }

        if (!canProcessQueued) {
            autoStartPending = false;
            return;
        }

        if (!['approved', 'queued', 'sending'].includes(campaign.status) && !scheduleDue) {
            autoStartPending = false;
            return;
        }

        if (queuedCount === 0) {
            autoStartPending = false;
            return;
        }

        if (runnerState.active) {
            const ownedByPreviousSelf = Boolean(
                previousTabRunnerId
                && runnerState.runner_id
                && runnerState.runner_id === previousTabRunnerId
                && unloadGracePolls < 2
            );
            if (!runnerState.lease_active || ownedByPreviousSelf) {
                if (ownedByPreviousSelf) {
                    unloadGracePolls += 1;
                }
                setQueueRunnerStatus(
                    'alert alert-info',
                    `Queue runner batch in progress (${queuedCount} queued remaining). Waiting to resume...`
                );
                return;
            }

            autoStartPending = false;
            setQueueRunnerStatus(
                'alert alert-info',
                `Queue runner is already active in another session (${queuedCount} queued remaining)...`
            );
            return;
        }

        autoStartPending = false;
        toggleQueuedBatchRunner({ auto: true });
    }

    function updateQueuedRunnerButton(campaign, logs) {
        const btn = document.getElementById('btn-process-queued');
        const label = document.getElementById('btn-process-queued-label');
        if (!btn || !label) return;

        const queuedCount = countQueuedRecipients(logs);
        const isScheduled = campaign.status === 'scheduled';
        const scheduleDue = isScheduled && isCampaignScheduleDue(campaign);
        const canRunStatus = ['approved', 'queued', 'sending', 'completed'].includes(campaign.status) || isScheduled;
        const runnerActiveAnywhere = isBatchRunnerActive || Boolean(serverQueueRunnerState && serverQueueRunnerState.active);

        if (!canProcessQueued || !canRunStatus || queuedCount === 0) {
            if (!isBatchRunnerActive) {
                btn.classList.add('d-none');
            }
            return;
        }

        btn.classList.remove('d-none');
        if (isScheduled && !scheduleDue) {
            btn.disabled = true;
            btn.className = 'btn btn-outline-secondary btn-sm';
            label.innerText = `Scheduled (${queuedCount} queued)`;
            btn.title = 'Campaign will automatically begin dispatching once the scheduled time arrives.';
            return;
        }

        btn.disabled = false;
        btn.title = 'Process remaining queued emails for this campaign with unique Pabbly campaign names';
        if (runnerActiveAnywhere) {
            btn.className = 'btn btn-warning btn-sm';
            label.innerText = (stopBatchRunnerRequested || pauseRequestInFlight)
                ? 'Stopping...'
                : `Pause Queue Runner (${queuedCount} left)`;
        } else {
            btn.className = 'btn btn-primary btn-sm';
            label.innerText = `Run Queued Emails (${queuedCount})`;
        }
    }

    async function requestPauseQueueRunner() {
        stopBatchRunnerRequested = true;
        autoStartPending = false;
        pauseRequestInFlight = true;
        cancelRunnerSleep();

        const label = document.getElementById('btn-process-queued-label');
        if (label) {
            label.innerText = 'Stopping...';
        }
        setQueueRunnerStatus(
            'alert alert-warning',
            isBatchRunnerActive ? 'Pausing after current batch finishes...' : 'Pausing queue runner...'
        );

        try {
            const res = await fetch(`/api/campaign/${campaignId}/queue-runner/pause`, {
                method: 'POST',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ runner_id: currentRunnerId })
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.queue_runner) {
                serverQueueRunnerState = data.queue_runner;
            }
        } catch (err) {
            console.error('Error pausing queue runner:', err);
        } finally {
            pauseRequestInFlight = false;
            if (!isBatchRunnerActive) {
                fetchCampaignDetails();
            }
        }
    }

    async function toggleQueuedBatchRunner(options = {}) {
        const isAutoStart = Boolean(options && options.auto);

        if (isBatchRunnerActive || (serverQueueRunnerState && serverQueueRunnerState.active)) {
            if (isAutoStart) {
                return;
            }
            return requestPauseQueueRunner();
        }

        if (!isAutoStart) {
            autoStartHaltedDueToError = false;
        }
        autoStartPending = false;
        isBatchRunnerActive = true;
        stopBatchRunnerRequested = false;
        sessionBatchDispatched = 0;

        const btn = document.getElementById('btn-process-queued');
        const label = document.getElementById('btn-process-queued-label');
        const initialQueued = countQueuedRecipients(currentCampaignLogs);
        if (btn) {
            btn.classList.remove('d-none');
            btn.className = 'btn btn-warning btn-sm';
        }
        if (label) {
            label.innerText = initialQueued > 0 ? `Pause Queue Runner (${initialQueued} left)` : 'Pause Queue Runner';
        }
        setQueueRunnerStatus(
            'alert alert-info',
            'Starting targeted dispatch with unique Pabbly campaign names for this campaign...'
        );

        let releasedOnServer = false;
        let haltedByDuplicate = false;

        try {
            let isFirstBatch = true;
            while (!stopBatchRunnerRequested) {
                const triggerMode = isFirstBatch ? (isAutoStart ? 'auto' : 'manual') : 'continue';
                const res = await fetch(`/api/campaign/${campaignId}/process-queued`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        batch_size: 3,
                        force: isFirstBatch && !isAutoStart,
                        resume: isFirstBatch && !isAutoStart,
                        trigger: triggerMode,
                        runner_id: currentRunnerId
                    })
                });
                isFirstBatch = false;
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.success) {
                    throw new Error(data.error || data.message || `HTTP ${res.status}`);
                }

                if (data.queue_runner) {
                    serverQueueRunnerState = data.queue_runner;
                }

                const rem = data.remaining_queued ?? 0;
                if (rem === 0 || data.paused) {
                    releasedOnServer = true;
                }

                if (data.already_running) {
                    haltedByDuplicate = true;
                    setQueueRunnerStatus(
                        'alert alert-info',
                        `Queue runner is already active in another session (${rem} queued remaining). Monitoring progress...`
                    );
                    fetchCampaignDetails();
                    break;
                }

                if (data.paused || (data.skipped && data.reason === 'paused')) {
                    stopBatchRunnerRequested = true;
                    setQueueRunnerStatus(
                        'alert alert-warning',
                        `Queue runner paused (${rem} queued remaining). Click "Run Queued Emails" to resume.`
                    );
                    fetchCampaignDetails();
                    break;
                }

                if (data.skipped) {
                    releasedOnServer = true;
                    fetchCampaignDetails();
                    break;
                }

                sessionBatchDispatched += (data.processed || 0);

                if (rem === 0) {
                    setQueueRunnerStatus(
                        'alert alert-success',
                        `Completed! Dispatched ${sessionBatchDispatched} queued email(s) for this campaign.`
                    );
                } else if (stopBatchRunnerRequested) {
                    setQueueRunnerStatus(
                        'alert alert-warning',
                        `Queue runner paused (${rem} queued remaining). Click "Run Queued Emails" to resume.`
                    );
                } else {
                    setQueueRunnerStatus(
                        'alert alert-info',
                        `Dispatched ${sessionBatchDispatched} email(s) so far (${rem} queued remaining)...`
                    );
                }

                fetchCampaignDetails();

                if (rem === 0 || stopBatchRunnerRequested) {
                    break;
                }

                if ((data.cooldown_seconds || 0) > 0) {
                    const waitSec = data.cooldown_seconds + 1;
                    setQueueRunnerStatus(
                        'alert alert-warning',
                        `Rate-limit cooldown active. Waiting ${waitSec}s before resuming (${rem} remaining)...`
                    );
                    await sleepInterruptibleMs(waitSec * 1000);
                    if (stopBatchRunnerRequested) {
                        setQueueRunnerStatus(
                            'alert alert-warning',
                            `Queue runner paused (${rem} queued remaining). Click "Run Queued Emails" to resume.`
                        );
                        break;
                    }
                } else if ((data.processed || 0) === 0 && (!Array.isArray(data.events) || data.events.length === 0)) {
                    setQueueRunnerStatus(
                        'alert alert-warning',
                        `No emails dispatched in last pass (${rem} queued remaining). Stopping.`
                    );
                    break;
                }
            }
        } catch (err) {
            autoStartHaltedDueToError = true;
            setQueueRunnerStatus(
                'alert alert-danger',
                `Queue runner error: ${err.message || 'Unknown error'}`
            );
        } finally {
            cancelRunnerSleep();
            if (!releasedOnServer && !haltedByDuplicate) {
                releaseRunnerLeaseBestEffort();
            }
            isBatchRunnerActive = false;
            stopBatchRunnerRequested = false;
            fetchCampaignDetails();
        }
    }

    function escapeHtml(text) {
        return text
            ? text
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;")
            : '';
    }

    window.addEventListener('pagehide', function () {
        if (!isBatchRunnerActive || !campaignId || !currentRunnerId) {
            return;
        }
        if (navigator.sendBeacon) {
            const fd = new FormData();
            fd.append('runner_id', currentRunnerId);
            navigator.sendBeacon(`/api/campaign/${campaignId}/queue-runner/release`, fd);
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            autoStartPending = true;
            autoStartHaltedDueToError = false;
            fetchCampaignDetails();
        }
    });

    window.onload = function() {
        if (typeof initSidebar === 'function') {
            initSidebar();
        }
        fetchCampaignDetails();
        pollInterval = setInterval(fetchCampaignDetails, 3000);
    };
</script>
@endsection
