@extends('layouts.app')

@section('page_title', 'Role & Permission Management')

@section('content')
<div class="row g-4">
    <!-- Header Banner -->
    <div class="col-12">
        <div class="card bg-white shadow-sm border-0">
            <div class="card-body p-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <h5 class="fw-bold mb-1 text-zinc-900">
                        <i class="bi bi-shield-lock-fill text-primary me-2"></i> Role-Based Access Control (RBAC)
                    </h5>
                    <p class="text-muted small mb-0">
                        Powered by <code>spatie/laravel-permission</code>. Manage roles, configure granular permissions, and control Bulk Mail access independently for any role.
                    </p>
                </div>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="resetPermissionCache()">
                        <i class="bi bi-arrow-repeat me-1"></i> Flush Cache
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createRoleModal">
                        <i class="bi bi-shield-plus me-1"></i> Create Role
                    </button>
                    <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#createPermissionModal">
                        <i class="bi bi-key-fill me-1"></i> Create Permission
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Role Summary Cards -->
    <div class="col-12">
        <div class="row g-3" id="role-summary-cards">
            <!-- Rendered dynamically by JS for every role (Admin, Manager, Line Manager, Employee, custom) -->
            <div class="col-12 text-center py-3 text-muted small">
                <span class="spinner-border spinner-border-sm text-primary me-1"></span> Loading role summaries...
            </div>
        </div>
    </div>

    <!-- Permission Matrix Table -->
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center border-bottom">
                <div>
                    <h6 class="mb-0 fw-bold text-zinc-900">
                        <i class="bi bi-grid-3x3-gap-fill text-zinc-500 me-2"></i> Role & Permission Matrix
                    </h6>
                    <small class="text-muted">Every module permission toggle operates independently. Granting Bulk Email does not grant Create Campaign or vice versa.</small>
                </div>
                <button type="button" class="btn btn-outline-secondary btn-xs" onclick="loadMatrixData()">
                    <i class="bi bi-arrow-clockwise me-1"></i> Refresh
                </button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="matrix-table">
                        <thead class="table-light">
                            <tr id="matrix-module-row"></tr>
                            <tr id="matrix-header-row">
                                <th class="ps-4 py-3" style="min-width: 170px;">Role</th>
                                <th class="text-center py-3">Loading Permissions...</th>
                                <th class="text-end pe-4 py-3" style="min-width: 140px;">Save Changes</th>
                            </tr>
                        </thead>
                        <tbody id="matrix-body">
                            <tr>
                                <td colspan="10" class="text-center py-4 text-muted">
                                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                    Loading permissions matrix...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer bg-white py-3 px-4 border-top text-muted small d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-info-circle me-1 text-primary"></i> Administrator role retains protected full access. Non-admin roles receive only explicitly enabled module permissions.</span>
                <span class="badge bg-light text-dark border"><i class="bi bi-shield-check text-success me-1"></i> Spatie Synced &amp; Cache-Invalidated</span>
            </div>
        </div>
    </div>

    <!-- User Role Assignment Panel -->
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center border-bottom">
                <div>
                    <h6 class="mb-0 fw-bold text-zinc-900">
                        <i class="bi bi-people-fill text-zinc-500 me-2"></i> User Role Assignments &amp; Direct Overrides
                    </h6>
                    <small class="text-muted">Synchronizes Spatie role and legacy role column atomically, and surfaces any direct user-level permission overrides.</small>
                </div>
                <span class="badge bg-secondary-soft" id="user-count-badge">0 Users</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-4 py-3">User</th>
                                <th class="py-3">Email Address</th>
                                <th class="py-3">Current Spatie Role</th>
                                <th class="py-3">Legacy Role Column</th>
                                <th class="py-3">Direct Permissions</th>
                                <th class="py-3" style="width: 240px;">Change Role</th>
                                <th class="text-end pe-4 py-3" style="width: 190px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="users-role-table-body">
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">
                                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                    Loading user assignments...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <!-- Permissions Registry & Catalog Card -->
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center border-bottom flex-wrap gap-2">
                <div>
                    <h6 class="mb-0 fw-bold text-zinc-900">
                        <i class="bi bi-key-fill text-success me-2"></i> Permissions Catalog & Route Access
                    </h6>
                    <small class="text-muted">Master list of registered application and route permissions. Control access to endpoints like <code>/campaign/new</code>.</small>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-secondary-soft" id="perm-count-badge">0 Permissions</span>
                    <button type="button" class="btn btn-success btn-xs" data-bs-toggle="modal" data-bs-target="#createPermissionModal">
                        <i class="bi bi-plus-circle me-1"></i> New Permission
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-4 py-2.5" style="width: 260px;">Permission Name</th>
                                <th class="py-2.5" style="min-width: 220px;">Category & Description</th>
                                <th class="py-2.5" style="width: 100px;">Guard</th>
                                <th class="py-2.5" style="min-width: 240px;">Granted To Roles</th>
                                <th class="text-end pe-4 py-2.5" style="width: 120px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="permissions-catalog-body">
                            <tr>
                                <td colspan="5" class="text-center py-4 text-muted">
                                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                    Loading permissions catalog...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Create New Role -->
<div class="modal fade" id="createRoleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header py-3 px-4 border-bottom">
                <h6 class="modal-title fw-bold text-zinc-900"><i class="bi bi-plus-circle me-1.5 text-primary"></i> Create Application Role</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" style="font-size: 0.75rem;"></button>
            </div>
            <div class="modal-body py-3 px-4">
                <form id="create-role-form" onsubmit="submitCreateRole(event)">
                    <div class="mb-3">
                        <label for="new-role-name" class="form-label mb-1 fw-semibold">Role Name</label>
                        <input type="text" class="form-control" id="new-role-name" placeholder="e.g. SalesDirector, Auditor" required>
                        <div class="form-text small">Use PascalCase or standard alphanumeric names. Guard will be set to 'web'.</div>
                    </div>
                    <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm" id="btn-save-new-role">
                            <i class="bi bi-check-lg me-1"></i> Create Role
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Create New Permission -->
<div class="modal fade" id="createPermissionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header py-3 px-4 border-bottom">
                <h6 class="modal-title fw-bold text-zinc-900">
                    <i class="bi bi-key-fill me-1.5 text-success"></i> Create Application Permission
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" style="font-size: 0.75rem;"></button>
            </div>
            <div class="modal-body py-3 px-4">
                <form id="create-permission-form" onsubmit="submitCreatePermission(event)">
                    <div class="mb-3">
                        <label for="new-permission-name" class="form-label mb-1 fw-semibold">Permission Name</label>
                        <input type="text" class="form-control font-monospace" id="new-permission-name" placeholder="e.g. campaign.new or /campaign/new" required>
                        <div class="form-text small">Standard syntax: dot notation (<code>campaign.new</code>) or route path (<code>/campaign/new</code>).</div>
                    </div>

                    <!-- Quick Preset suggestions -->
                    <div class="mb-3">
                        <label class="form-label small text-muted mb-1 d-block">Quick Presets / Suggestions:</label>
                        <div class="d-flex flex-wrap gap-1.5">
                            <button type="button" class="btn btn-outline-secondary btn-xs font-monospace" onclick="setPermissionInput('/campaign/new')">/campaign/new</button>
                            <button type="button" class="btn btn-outline-secondary btn-xs font-monospace" onclick="setPermissionInput('campaign.new')">campaign.new</button>
                            <button type="button" class="btn btn-outline-secondary btn-xs font-monospace" onclick="setPermissionInput('campaign.create')">campaign.create</button>
                            <button type="button" class="btn btn-outline-secondary btn-xs font-monospace" onclick="setPermissionInput('campaign.export')">campaign.export</button>
                            <button type="button" class="btn btn-outline-secondary btn-xs font-monospace" onclick="setPermissionInput('campaign.delete')">campaign.delete</button>
                        </div>
                    </div>

                    <!-- Role grants -->
                    <div class="mb-3">
                        <label class="form-label mb-1 fw-semibold small">Grant To Roles On Creation</label>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" id="grant-perm-admin" checked disabled>
                            <label class="form-check-label small text-zinc-800" for="grant-perm-admin">
                                <strong>Admin</strong> <span class="text-muted">(Super-admin, auto-granted)</span>
                            </label>
                        </div>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" id="grant-perm-manager" name="role_grants" value="Manager">
                            <label class="form-check-label small text-zinc-800" for="grant-perm-manager">
                                <strong>Manager</strong> (Team Manager)
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="grant-perm-employee" name="role_grants" value="Employee">
                            <label class="form-check-label small text-zinc-800" for="grant-perm-employee">
                                <strong>Employee</strong> (Standard Sender)
                            </label>
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success btn-sm" id="btn-save-new-perm">
                            <i class="bi bi-check-lg me-1"></i> Create Permission
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Direct User Permission Overrides -->
<div class="modal fade" id="directPermissionsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-3 px-4 border-bottom">
                <h6 class="modal-title fw-bold text-zinc-900">
                    <i class="bi bi-key me-1.5 text-warning"></i> Direct User Permissions: <span id="dp-modal-username"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body py-3 px-4">
                <div class="alert alert-info py-2 px-3 small mb-3">
                    Direct permissions apply in addition to role permissions. Clear all overrides so the user inherits strictly from their assigned role.
                </div>
                <input type="hidden" id="dp-modal-user-id" value="">
                <div id="dp-modal-checkboxes" class="row g-2"></div>
            </div>
            <div class="modal-footer bg-light py-2 px-4 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-danger btn-sm" onclick="clearAllDirectPermissions()">
                    <i class="bi bi-eraser me-1"></i> Clear All Overrides
                </button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" id="btn-save-direct-perms" onclick="saveDirectPermissions()">
                        <i class="bi bi-save me-1"></i> Save Direct Overrides
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="roles-toast-container" class="position-fixed top-0 end-0 p-3" style="z-index: 1090; max-width: 420px;"></div>
@endsection

@section('extra_scripts')
<script>
    let matrixData = {
        roles: [],
        all_permissions: [],
        grouped_permissions: {},
        module_groups: [],
        protected_permissions: [],
        users: []
    };

    let matrixColumns = [];
    let matrixMetaByPerm = {};

    function showToast(type, message) {
        const container = document.getElementById('roles-toast-container');
        if (!container) return;
        const alertClass = type === 'success' ? 'alert-success' : (type === 'warning' ? 'alert-warning' : 'alert-danger');
        const el = document.createElement('div');
        el.className = `alert ${alertClass} alert-dismissible fade show shadow-sm small mb-2`;
        el.setAttribute('role', 'alert');
        el.innerHTML = `${escapeHtml(message)}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>`;
        container.appendChild(el);
        setTimeout(() => { if (el.parentNode) el.remove(); }, 5000);
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadMatrixData();
    });

    function loadMatrixData() {
        fetch('{{ route("api.admin.roles_permissions") }}')
            .then(async res => {
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.error || `HTTP ${res.status}`);
                }
                return data;
            })
            .then(data => {
                matrixData = data;
                computeMatrixColumns();
                renderMatrixHeaders();
                renderMatrix();
                renderPermissionsCatalog();
                renderUserAssignments();
                updateSummaryCards();
            })
            .catch(err => {
                console.error(err);
                showToast('danger', 'Failed to load role and permission data: ' + err.message);
            });
    }

    function computeMatrixColumns() {
        matrixMetaByPerm = {};
        const ordered = [];
        const seen = new Set();

        (matrixData.module_groups || []).forEach(group => {
            (group.permissions || []).forEach(meta => {
                if ((matrixData.all_permissions || []).some(p => p.name === meta.name) && !seen.has(meta.name)) {
                    ordered.push(meta.name);
                    seen.add(meta.name);
                    matrixMetaByPerm[meta.name] = {
                        module: group.module,
                        legacy: Boolean(group.legacy),
                        label: meta.label,
                        description: meta.description
                    };
                }
            });
        });

        (matrixData.all_permissions || []).forEach(p => {
            if (!seen.has(p.name)) {
                ordered.push(p.name);
                seen.add(p.name);
                matrixMetaByPerm[p.name] = {
                    module: 'Custom Permissions',
                    legacy: false,
                    label: p.name,
                    description: 'Custom application permission'
                };
            }
        });

        matrixColumns = ordered;
    }

    function getRoleBadgeHtml(roleName) {
        const lower = String(roleName || '').toLowerCase();
        if (lower === 'admin') {
            return '<span class="badge bg-danger-soft fw-semibold px-2 py-1"><i class="bi bi-shield-fill me-1"></i>Admin</span>';
        }
        if (lower === 'manager') {
            return '<span class="badge bg-success-soft fw-semibold px-2 py-1"><i class="bi bi-person-workspace me-1"></i>Manager</span>';
        }
        if (lower === 'line_manager' || lower === 'line manager') {
            return '<span class="badge bg-primary-soft fw-semibold px-2 py-1"><i class="bi bi-diagram-3 me-1"></i>Line Manager</span>';
        }
        if (lower === 'employee' || lower === 'user') {
            return '<span class="badge bg-secondary-soft fw-semibold px-2 py-1"><i class="bi bi-person me-1"></i>Employee</span>';
        }
        return `<span class="badge bg-info-soft text-dark fw-semibold px-2 py-1"><i class="bi bi-tag me-1"></i>${escapeHtml(roleName)}</span>`;
    }

    function updateSummaryCards() {
        const container = document.getElementById('role-summary-cards');
        if (!container) return;

        const roles = matrixData.roles || [];
        if (roles.length === 0) {
            container.innerHTML = '<div class="col-12 text-muted small">No roles available.</div>';
            return;
        }

        const totalPerms = (matrixData.all_permissions || []).length;
        const colClass = roles.length >= 4 ? 'col-md-6 col-xl-3' : 'col-md-4';

        container.innerHTML = roles.map(role => {
            const isAdmin = role.is_admin || String(role.name).toLowerCase() === 'admin';
            const perms = isAdmin ? (matrixData.all_permissions || []).map(p => p.name) : (role.permissions || []).map(p => p.name);
            const hasBulkView = isAdmin || perms.includes('bulk-mail.view');
            const hasBulkCompose = isAdmin || perms.includes('bulk-mail.create');
            const hasBulkSend = isAdmin || perms.includes('bulk-mail.send');
            const hasCampaignCreate = isAdmin || perms.includes('campaign.create');
            const displayName = role.display_name || role.name;

            return `<div class="${colClass}">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            ${getRoleBadgeHtml(role.name)}
                            <span class="badge ${isAdmin ? 'bg-success-soft' : 'bg-light text-dark border'}">${perms.length} / ${totalPerms}</span>
                        </div>
                        <h6 class="fw-bold mb-1">${escapeHtml(displayName)}</h6>
                        <div class="small text-zinc-600 mb-1">
                            Bulk Email:
                            <span class="${hasBulkView ? 'text-success fw-semibold' : 'text-muted'}">View ${hasBulkView ? '✓' : '✗'}</span> ·
                            <span class="${hasBulkCompose ? 'text-success fw-semibold' : 'text-muted'}">Compose ${hasBulkCompose ? '✓' : '✗'}</span> ·
                            <span class="${hasBulkSend ? 'text-success fw-semibold' : 'text-muted'}">Send ${hasBulkSend ? '✓' : '✗'}</span>
                        </div>
                        <div class="small text-zinc-600">
                            Create Campaign:
                            <span class="fw-semibold ${hasCampaignCreate ? 'text-indigo-700' : 'text-danger'}">${hasCampaignCreate ? 'Enabled' : 'Disabled'}</span>
                        </div>
                    </div>
                </div>
            </div>`;
        }).join('');
    }

    function renderMatrixHeaders() {
        const moduleRow = document.getElementById('matrix-module-row');
        const headerRow = document.getElementById('matrix-header-row');
        if (!headerRow) return;

        if (moduleRow) {
            const spans = [];
            matrixColumns.forEach(col => {
                const mod = (matrixMetaByPerm[col] && matrixMetaByPerm[col].module) || 'Other';
                const legacy = Boolean(matrixMetaByPerm[col] && matrixMetaByPerm[col].legacy);
                if (spans.length === 0 || spans[spans.length - 1].module !== mod) {
                    spans.push({ module: mod, legacy: legacy, count: 1 });
                } else {
                    spans[spans.length - 1].count++;
                }
            });

            let modHtml = `<th class="ps-4 py-2 small text-muted border-end">Module</th>`;
            spans.forEach(s => {
                modHtml += `<th colspan="${s.count}" class="text-center py-2 small fw-semibold border-end ${s.legacy ? 'bg-warning-subtle text-warning-emphasis' : 'text-zinc-700'}">${escapeHtml(s.module)}</th>`;
            });
            modHtml += `<th class="py-2"></th>`;
            moduleRow.innerHTML = modHtml;
        }

        let thHtml = `<th class="ps-4 py-3 border-end" style="min-width: 170px;">Role</th>`;

        matrixColumns.forEach(col => {
            const meta = matrixMetaByPerm[col] || {};
            const sub = meta.label ? `(${meta.label})` : '';
            const headerColor = meta.legacy ? 'text-warning-emphasis' : 'text-zinc-800';

            thHtml += `
                <th class="py-3 text-center border-end" style="min-width: 135px;" title="${escapeHtml(meta.description || col)}">
                    <div class="fw-bold ${headerColor}" style="font-size: 0.78rem;">
                        ${escapeHtml(col)}
                    </div>
                    <div class="small text-muted" style="font-size: 0.68rem;">${escapeHtml(sub)}</div>
                </th>
            `;
        });

        thHtml += `<th class="text-end pe-4 py-3" style="min-width: 120px;">Save Changes</th>`;

        headerRow.innerHTML = thHtml;
    }

    function renderMatrix() {
        const tbody = document.getElementById('matrix-body');
        if (!tbody) return;

        if (matrixData.roles.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" class="text-center py-4 text-muted">No roles found.</td></tr>';
            return;
        }

        let html = '';

        matrixData.roles.forEach(role => {
            const rolePermNames = (role.permissions || []).map(p => p.name);
            const isAdmin = role.is_admin || String(role.name).toLowerCase() === 'admin';
            const roleBadge = getRoleBadgeHtml(role.name);

            html += `<tr>
                <td class="ps-4 py-3 border-end">
                    <div class="d-flex align-items-center gap-2">
                        ${roleBadge}
                    </div>
                    <div class="small text-muted mt-0.5" style="font-size: 0.72rem;">Name: <code>${escapeHtml(role.name)}</code></div>
                </td>`;

            matrixColumns.forEach(col => {
                const isChecked = isAdmin || rolePermNames.includes(col);
                const meta = matrixMetaByPerm[col] || {};
                const checkboxClass = meta.legacy ? 'form-check-input border-warning' : 'form-check-input border-primary';
                const safeColId = col.replace(/[^a-zA-Z0-9]/g, '-');

                html += `<td class="text-center py-3 border-end ${meta.legacy ? 'bg-light' : ''}">
                    <div class="form-check form-switch d-inline-block">
                        <input class="${checkboxClass}"
                               type="checkbox"
                               id="perm-${role.id}-${safeColId}"
                               data-role-id="${role.id}"
                               data-perm="${escapeHtml(col)}"
                               ${isChecked ? 'checked' : ''}
                               ${isAdmin ? 'disabled title="Admin role has full access automatically"' : ''}
                               onchange="onPermissionToggled(${role.id}, '${escapeHtml(col)}', this.checked)">
                    </div>
                </td>`;
            });

            html += `<td class="text-end pe-4 py-3">
                ${isAdmin ?
                    '<span class="badge bg-light text-muted border"><i class="bi bi-lock me-1"></i>Protected (All)</span>' :
                    `<button class="btn btn-primary btn-xs" id="btn-save-role-${role.id}" onclick="saveRolePermissions(${role.id})">
                        <i class="bi bi-save me-1"></i> Save
                    </button>`
                }
            </td>
            </tr>`;
        });

        tbody.innerHTML = html;
    }

    function onPermissionToggled(roleId, perm, checked) {
        // Strict toggle independence: changing one permission never modifies sibling checkboxes.
    }

    function restoreRoleCheckboxes(role) {
        const persisted = (role.permissions || []).map(p => p.name);
        matrixColumns.forEach(col => {
            const safeColId = col.replace(/[^a-zA-Z0-9]/g, '-');
            const el = document.getElementById(`perm-${role.id}-${safeColId}`);
            if (el && !el.disabled) {
                el.checked = persisted.includes(col);
            }
        });
    }

    function saveRolePermissions(roleId) {
        const role = matrixData.roles.find(r => r.id === roleId);
        if (!role) return;

        const btn = document.getElementById(`btn-save-role-${roleId}`);
        const originalBtnText = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
        }

        const selectedPermissions = [];
        matrixColumns.forEach(col => {
            const safeColId = col.replace(/[^a-zA-Z0-9]/g, '-');
            const el = document.getElementById(`perm-${roleId}-${safeColId}`);
            if (el && el.checked) {
                selectedPermissions.push(col);
            }
        });

        fetch(`/api/admin/roles/${roleId}/permissions`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ permissions: selectedPermissions })
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `Save failed (HTTP ${res.status})`);
            }
            return data;
        })
        .then(res => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalBtnText;
            }
            role.permissions = (res.role && res.role.permissions)
                ? res.role.permissions
                : selectedPermissions.map(p => ({ name: p }));
            restoreRoleCheckboxes(role);
            renderPermissionsCatalog();
            updateSummaryCards();
            showToast('success', res.message || `Permissions for ${role.name} saved cleanly.`);
        })
        .catch(err => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalBtnText;
            }
            restoreRoleCheckboxes(role);
            console.error(err);
            showToast('danger', err.message || 'Failed to save permissions. Reverted to persisted state.');
        });
    }

    function renderPermissionsCatalog() {
        const tbody = document.getElementById('permissions-catalog-body');
        const countBadge = document.getElementById('perm-count-badge');
        if (!tbody) return;

        if (countBadge) {
            countBadge.textContent = `${matrixData.all_permissions.length} Permissions`;
        }

        if (!matrixData.all_permissions || matrixData.all_permissions.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-muted">No permissions found.</td></tr>';
            return;
        }

        const corePerms = matrixData.protected_permissions || [];
        let html = '';

        matrixColumns.forEach(col => {
            const permObj = matrixData.all_permissions.find(p => p.name === col);
            if (!permObj) return;

            const rolesWithPerm = matrixData.roles.filter(r => {
                if (r.is_admin || String(r.name).toLowerCase() === 'admin') return true;
                return (r.permissions || []).some(p => p.name === col);
            });

            const meta = matrixMetaByPerm[col] || {};
            const categoryDesc = meta.description || 'Custom application permission';
            const categoryBadge = meta.legacy
                ? '<span class="badge bg-warning-subtle text-warning-emphasis me-1">Legacy Alias</span>'
                : `<span class="badge bg-primary-soft me-1">${escapeHtml(meta.module || 'Custom')}</span>`;

            const rolesBadges = rolesWithPerm.map(r => getRoleBadgeHtml(r.name)).join(' ')
                || '<span class="text-muted small fst-italic">None</span>';

            const isCore = corePerms.includes(col);

            html += `<tr>
                <td class="ps-4 py-2.5">
                    <div class="d-flex align-items-center gap-1.5">
                        <code class="fw-bold ${meta.legacy ? 'text-warning-emphasis' : 'text-zinc-900'}">${escapeHtml(col)}</code>
                    </div>
                </td>
                <td class="py-2.5 small text-secondary">
                    ${categoryBadge} ${escapeHtml(categoryDesc)}
                </td>
                <td class="py-2.5 small font-monospace text-muted">
                    ${escapeHtml(permObj.guard_name || 'web')}
                </td>
                <td class="py-2.5">
                    ${rolesBadges}
                </td>
                <td class="text-end pe-4 py-2.5">
                    ${isCore ?
                        '<span class="badge bg-light text-muted border small"><i class="bi bi-lock me-1"></i>Core</span>' :
                        `<button type="button" class="btn btn-outline-danger btn-xs" onclick="deletePermission(${permObj.id}, '${escapeHtml(col)}')">
                            <i class="bi bi-trash me-1"></i> Delete
                        </button>`
                    }
                </td>
            </tr>`;
        });

        tbody.innerHTML = html;
    }

    function setPermissionInput(val) {
        const input = document.getElementById('new-permission-name');
        if (input) {
            input.value = val;
            input.focus();
        }
    }

    function submitCreatePermission(e) {
        e.preventDefault();
        const input = document.getElementById('new-permission-name');
        const btn = document.getElementById('btn-save-new-perm');
        const name = input.value.trim();

        if (!name) return;

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Creating...';

        fetch('{{ route("api.admin.permissions.create") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ name: name })
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(res => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Create Permission';
            showToast('success', res.message || `Permission '${name}' created successfully.`);
            input.value = '';
            const modal = bootstrap.Modal.getInstance(document.getElementById('createPermissionModal'));
            if (modal) modal.hide();
            loadMatrixData();
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Create Permission';
            console.error(err);
            showToast('danger', err.message || 'Failed to create permission.');
        });
    }

    function deletePermission(id, name) {
        if (!confirm(`Are you sure you want to delete permission '${name}'? This will remove it from all roles.`)) {
            return;
        }

        fetch(`/api/admin/permissions/${id}`, {
            method: 'DELETE',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(res => {
            showToast('success', res.message || `Permission '${name}' deleted.`);
            loadMatrixData();
        })
        .catch(err => {
            console.error(err);
            showToast('danger', err.message || 'Failed to delete permission.');
        });
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function renderUserAssignments() {
        const tbody = document.getElementById('users-role-table-body');
        const countBadge = document.getElementById('user-count-badge');
        if (!tbody) return;

        if (countBadge) {
            countBadge.textContent = `${matrixData.users.length} Users`;
        }

        if (matrixData.users.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">No users found.</td></tr>';
            return;
        }

        let html = '';
        matrixData.users.forEach(user => {
            const currentRole = user.spatie_role || 'None';
            const roleBadge = currentRole === 'None'
                ? '<span class="badge bg-warning-subtle text-warning-emphasis">None Assigned</span>'
                : getRoleBadgeHtml(currentRole);

            const initial = (user.username || '?').substring(0, 1).toUpperCase();
            const directPerms = user.direct_permissions || [];
            const directBadge = directPerms.length > 0
                ? `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning" title="${escapeHtml(directPerms.join(', '))}">${directPerms.length} override(s)</span>`
                : '<span class="badge bg-light text-muted border">None</span>';

            const mismatchBadge = user.role_mismatch
                ? '<span class="badge bg-danger-subtle text-danger ms-1" title="Legacy column and Spatie role differ">Mismatch</span>'
                : '';

            let optionsHtml = '';
            matrixData.roles.forEach(r => {
                const isSelected = r.name.toLowerCase() === currentRole.toLowerCase();
                optionsHtml += `<option value="${escapeHtml(r.name)}" ${isSelected ? 'selected' : ''}>${escapeHtml(r.display_name || r.name)}</option>`;
            });

            html += `<tr>
                <td class="ps-4 py-3">
                    <div class="d-flex align-items-center">
                        <div class="rounded-circle bg-zinc-100 text-zinc-700 fw-bold d-flex align-items-center justify-content-center me-2.5"
                             style="width: 32px; height: 32px; font-size: 0.8rem; border: 1px solid var(--border-color);">
                            ${initial}
                        </div>
                        <div>
                            <div class="fw-semibold text-zinc-900">${escapeHtml(user.username)}</div>
                            <div class="text-muted small" style="font-size: 0.75rem;">${escapeHtml(user.name || user.username)}</div>
                        </div>
                    </div>
                </td>
                <td class="py-3 text-zinc-600 font-monospace small">${escapeHtml(user.email)}</td>
                <td class="py-3" id="user-role-badge-${user.id}">${roleBadge}${mismatchBadge}</td>
                <td class="py-3" id="user-legacy-role-${user.id}"><span class="badge bg-light text-muted border">${escapeHtml(user.legacy_role)}</span></td>
                <td class="py-3" id="user-direct-perms-${user.id}">${directBadge}</td>
                <td class="py-3">
                    <select class="form-select form-select-sm" id="user-role-select-${user.id}">
                        ${optionsHtml}
                    </select>
                </td>
                <td class="text-end pe-4 py-3">
                    <div class="d-flex justify-content-end gap-1">
                        <button class="btn btn-outline-primary btn-xs" id="btn-assign-${user.id}" onclick="assignUserRole(${user.id})">
                            <i class="bi bi-arrow-repeat me-1"></i> Update
                        </button>
                        <button class="btn btn-outline-secondary btn-xs" onclick="openDirectPermissionsModal(${user.id})" title="Manage direct user permissions">
                            <i class="bi bi-key"></i>
                        </button>
                    </div>
                </td>
            </tr>`;
        });

        tbody.innerHTML = html;
    }

    function assignUserRole(userId) {
        const select = document.getElementById(`user-role-select-${userId}`);
        const btn = document.getElementById(`btn-assign-${userId}`);
        if (!select || !btn) return;

        const chosenRole = select.value;
        const originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

        fetch(`/api/admin/users/${userId}/assign-role`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ role: chosenRole })
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(res => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            showToast('success', res.message || 'User role updated successfully.');

            const userObj = matrixData.users.find(u => u.id === userId);
            if (userObj && res.user) {
                userObj.spatie_role = res.user.spatie_role;
                userObj.legacy_role = res.user.legacy_role;
                userObj.role_mismatch = false;
            }
            renderUserAssignments();
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            console.error(err);
            showToast('danger', err.message || 'Failed to update user role.');
            renderUserAssignments();
        });
    }

    function openDirectPermissionsModal(userId) {
        const userObj = matrixData.users.find(u => u.id === userId);
        if (!userObj) return;

        document.getElementById('dp-modal-user-id').value = userId;
        document.getElementById('dp-modal-username').textContent = `${userObj.username} (${userObj.display_role || userObj.spatie_role})`;
        const currentDirect = userObj.direct_permissions || [];
        const container = document.getElementById('dp-modal-checkboxes');

        container.innerHTML = matrixColumns.map(col => {
            const safeId = col.replace(/[^a-zA-Z0-9]/g, '-');
            const checked = currentDirect.includes(col) ? 'checked' : '';
            const meta = matrixMetaByPerm[col] || {};
            return `<div class="col-md-6">
                <div class="form-check p-2 border rounded">
                    <input class="form-check-input dp-perm-checkbox ms-0 me-2" type="checkbox" value="${escapeHtml(col)}" id="dp-cb-${safeId}" ${checked}>
                    <label class="form-check-label small" for="dp-cb-${safeId}">
                        <code>${escapeHtml(col)}</code>
                        <span class="text-muted d-block" style="font-size: 0.7rem;">${escapeHtml(meta.label || col)}</span>
                    </label>
                </div>
            </div>`;
        }).join('');

        const modal = new bootstrap.Modal(document.getElementById('directPermissionsModal'));
        modal.show();
    }

    function clearAllDirectPermissions() {
        document.querySelectorAll('.dp-perm-checkbox').forEach(cb => cb.checked = false);
    }

    function saveDirectPermissions() {
        const userId = parseInt(document.getElementById('dp-modal-user-id').value, 10);
        const btn = document.getElementById('btn-save-direct-perms');
        const selected = Array.from(document.querySelectorAll('.dp-perm-checkbox:checked')).map(cb => cb.value);

        btn.disabled = true;
        fetch(`/api/admin/users/${userId}/direct-permissions`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ permissions: selected })
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(res => {
            btn.disabled = false;
            const userObj = matrixData.users.find(u => u.id === userId);
            if (userObj) {
                userObj.direct_permissions = res.direct_permissions || [];
                userObj.effective_permissions = res.effective_permissions || [];
            }
            renderUserAssignments();
            const modal = bootstrap.Modal.getInstance(document.getElementById('directPermissionsModal'));
            if (modal) modal.hide();
            showToast('success', res.message || 'Direct user permissions saved.');
        })
        .catch(err => {
            btn.disabled = false;
            showToast('danger', err.message || 'Failed to save direct user permissions.');
        });
    }

    function submitCreateRole(e) {
        e.preventDefault();
        const input = document.getElementById('new-role-name');
        const btn = document.getElementById('btn-save-new-role');
        const name = input.value.trim();

        if (!name) return;

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Creating...';

        fetch('{{ route("api.admin.roles.create") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ name: name })
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(res => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Create Role';
            showToast('success', res.message || `Role ${name} created.`);
            input.value = '';
            const modal = bootstrap.Modal.getInstance(document.getElementById('createRoleModal'));
            if (modal) modal.hide();
            loadMatrixData();
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Create Role';
            console.error(err);
            showToast('danger', err.message || 'Failed to create role.');
        });
    }

    function resetPermissionCache() {
        fetch('{{ route("api.admin.roles.reset_cache") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || `HTTP ${res.status}`);
            }
            return data;
        })
        .then(() => {
            showToast('success', 'Spatie permission cache has been flushed successfully.');
            loadMatrixData();
        })
        .catch(err => {
            console.error(err);
            showToast('danger', err.message || 'Failed to flush permission cache.');
        });
    }
</script>
@endsection
