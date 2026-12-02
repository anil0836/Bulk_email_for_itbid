<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use App\Support\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AdminRolePermissionController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Authorize manager/admin actions on Roles & Permissions endpoints.
     */
    private function requireRolesManage(bool $json = true): ?User
    {
        $user = Auth::user() ?: User::find(session('user_id'));
        if (!$user || !$user->can('roles.manage')) {
            if ($json) {
                return null;
            }
            abort(403, 'Unauthorized. Manage Roles & Permissions permission required.');
        }

        return $user;
    }

    /**
     * Display the Role & Permission Management View.
     */
    public function index(Request $request)
    {
        $this->requireRolesManage(false);

        return view('admin.roles');
    }

    /**
     * Get JSON data for roles, permissions matrix, and users.
     */
    public function apiData(Request $request)
    {
        if (!$this->requireRolesManage(true)) {
            return response()->json(['error' => 'Unauthorized. Manage Roles & Permissions permission required.'], 403);
        }

        $roles = Role::with('permissions')->orderBy('id', 'asc')->get()->map(function ($role) {
            return [
                'id' => $role->id,
                'name' => $role->name,
                'display_name' => PermissionCatalog::formatRoleDisplayName($role->name),
                'is_admin' => strtolower($role->name) === 'admin',
                'guard_name' => $role->guard_name,
                'permissions' => $role->permissions->values(),
            ];
        })->values();

        $permissions = Permission::orderBy('id', 'asc')->get();

        $groupedPermissions = [
            'campaign_bulk' => [
                'label' => 'Campaign & Bulk Mail Capabilities',
                'description' => 'Independent module permissions controlling Bulk Email (view/compose/send) and Create Campaign.',
                'items' => $permissions->filter(
                    fn ($p) => str_starts_with($p->name, 'bulk-mail')
                        || str_starts_with($p->name, 'campaign')
                        || str_starts_with($p->name, '/campaign')
                )->values(),
            ],
            'features' => [
                'label' => 'Application Features & Modules',
                'description' => 'Independent permissions governing Dashboard, Team Management, Administration, Suppressions, and CRM Directory.',
                'items' => $permissions->filter(
                    fn ($p) => !str_starts_with($p->name, 'bulk-mail')
                        && !str_starts_with($p->name, 'campaign')
                        && !str_starts_with($p->name, '/campaign')
                )->values(),
            ],
        ];

        $meta = PermissionCatalog::frontendMetadata();

        $users = User::with(['roles.permissions', 'permissions'])
            ->select('id', 'name', 'username', 'email', 'role', 'is_blocked', 'created_at')
            ->orderBy('id', 'asc')
            ->get()
            ->map(function ($u) {
                $spatieRole = $u->roles->first()?->name ?? 'None';
                $directPerms = $u->permissions->pluck('name')->values();
                $effectivePerms = $u->isAdminRole()
                    ? Permission::pluck('name')->values()
                    : $u->getAllPermissions()->pluck('name')->values();

                $expectedLegacy = $spatieRole !== 'None'
                    ? PermissionCatalog::toLegacyRoleColumn($spatieRole)
                    : (string) $u->role;

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $u->username,
                    'email' => $u->email,
                    'legacy_role' => $u->role,
                    'spatie_role' => $spatieRole,
                    'display_role' => PermissionCatalog::formatRoleDisplayName($spatieRole !== 'None' ? $spatieRole : $u->role),
                    'all_spatie_roles' => $u->roles->pluck('name'),
                    'direct_permissions' => $directPerms,
                    'effective_permissions' => $effectivePerms,
                    'role_mismatch' => $spatieRole === 'None' || strtolower((string) $u->role) !== strtolower($expectedLegacy),
                    'is_blocked' => (bool) $u->is_blocked,
                ];
            });

        return response()->json([
            'roles' => $roles,
            'all_permissions' => $permissions,
            'grouped_permissions' => $groupedPermissions,
            'module_groups' => $meta['groups'],
            'protected_permissions' => $meta['protected'],
            'users' => $users,
        ]);
    }

    /**
     * Synchronize permissions for a specific role.
     */
    public function syncRolePermissions(Request $request, $roleId)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized. Manage Roles & Permissions permission required.'], 403);
        }

        $role = Role::findOrFail($roleId);

        if (strtolower($role->name) === 'admin') {
            return response()->json([
                'success' => false,
                'error' => 'Administrator role permissions are protected and retain full system access.',
            ], 403);
        }

        $permissions = $request->input('permissions', []);

        if (!is_array($permissions)) {
            return response()->json(['error' => 'Permissions must be provided as an array.'], 400);
        }

        $requestedNames = array_values(array_unique(array_map('strval', $permissions)));
        $validPermissions = Permission::whereIn('name', $requestedNames)->pluck('name')->toArray();

        $invalid = array_values(array_diff($requestedNames, $validPermissions));
        if (!empty($invalid)) {
            return response()->json([
                'success' => false,
                'error' => 'Unknown permission(s): ' . implode(', ', $invalid),
            ], 422);
        }

        DB::transaction(function () use ($role, $validPermissions) {
            $role->syncPermissions($validPermissions);
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Update Role Permissions',
            "Updated permissions for role '{$role->name}'. Granted: " . (empty($validPermissions) ? 'None' : implode(', ', $validPermissions)),
            $request->ip()
        );

        $role->load('permissions');

        return response()->json([
            'success' => true,
            'message' => "Permissions for role '{$role->name}' updated successfully.",
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'display_name' => PermissionCatalog::formatRoleDisplayName($role->name),
                'permissions' => $role->permissions->values(),
            ],
        ]);
    }

    /**
     * Create a new role.
     */
    public function createRole(Request $request)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $name = trim((string) $request->input('name'));

        if (empty($name)) {
            return response()->json(['error' => 'Role name is required.'], 400);
        }

        if (Role::where('name', $name)->where('guard_name', 'web')->exists() || PermissionCatalog::findSpatieRole($name)) {
            return response()->json(['error' => "Role '{$name}' already exists."], 400);
        }

        $role = Role::create(['name' => $name, 'guard_name' => 'web']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Create Role',
            "Created new application role '{$name}'",
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => "Role '{$name}' created successfully.",
            'role' => $role,
        ]);
    }

    /**
     * Assign a Spatie role to a user and sync legacy role column atomically.
     */
    public function assignUserRole(Request $request, $userId)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $user = User::with(['roles', 'permissions'])->findOrFail($userId);
        $roleName = trim((string) $request->input('role'));

        if ($roleName === '') {
            return response()->json(['error' => 'Role name is required.'], 400);
        }

        $role = PermissionCatalog::findSpatieRole($roleName);
        if (!$role) {
            return response()->json(['error' => "Role '{$roleName}' does not exist."], 404);
        }

        $legacyRole = PermissionCatalog::toLegacyRoleColumn($role->name);
        if ($user->isAdminRole() && $legacyRole !== 'admin' && PermissionCatalog::countAdminUsersExcluding($user->id) === 0) {
            return response()->json([
                'success' => false,
                'error' => 'Cannot remove the Admin role from the last administrator account.',
            ], 422);
        }

        DB::transaction(function () use ($user, $role, $legacyRole) {
            $user->skipRoleColumnSync = true;
            $user->syncRoles([$role->name]);
            $user->role = $legacyRole;
            $user->save();
            $user->refreshPermissionState();
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Assign User Role',
            "Assigned role '{$role->name}' to user {$user->username} (ID: {$user->id})",
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => "User '{$user->username}' assigned to role '{$role->name}'.",
            'user' => [
                'id' => $user->id,
                'legacy_role' => $user->role,
                'spatie_role' => $role->name,
                'display_role' => PermissionCatalog::formatRoleDisplayName($role->name),
            ],
        ]);
    }

    /**
     * Inspect or synchronize direct user-level permissions (e.g. clearing residual direct overrides).
     */
    public function syncUserDirectPermissions(Request $request, $userId)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $user = User::with(['roles', 'permissions'])->findOrFail($userId);
        $permissions = $request->input('permissions', []);

        if (!is_array($permissions)) {
            return response()->json(['error' => 'Permissions must be provided as an array.'], 400);
        }

        $requestedNames = array_values(array_unique(array_map('strval', $permissions)));
        $validPermissions = Permission::whereIn('name', $requestedNames)->pluck('name')->toArray();

        $invalid = array_values(array_diff($requestedNames, $validPermissions));
        if (!empty($invalid)) {
            return response()->json([
                'success' => false,
                'error' => 'Unknown permission(s): ' . implode(', ', $invalid),
            ], 422);
        }

        DB::transaction(function () use ($user, $validPermissions) {
            $user->syncPermissions($validPermissions);
            $user->refreshPermissionState();
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Update User Direct Permissions',
            "Updated direct permissions for user {$user->username} (ID: {$user->id}): " . (empty($validPermissions) ? 'Cleared all direct overrides' : implode(', ', $validPermissions)),
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => empty($validPermissions)
                ? "All direct permission overrides cleared for '{$user->username}'."
                : "Direct permissions updated for '{$user->username}'.",
            'direct_permissions' => $user->permissions()->pluck('name')->values(),
            'effective_permissions' => $user->getAllPermissions()->pluck('name')->values(),
        ]);
    }

    /**
     * Create a new permission.
     */
    public function createPermission(Request $request)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $name = trim((string) $request->input('name'));

        if (empty($name)) {
            return response()->json(['success' => false, 'error' => 'Permission name is required.', 'message' => 'Permission name is required.'], 422);
        }

        if (!preg_match('/^[a-zA-Z0-9_\-\.\/]+$/', $name)) {
            return response()->json([
                'success' => false,
                'error' => 'Permission name can only contain letters, numbers, dots, dashes, slashes, and underscores.',
                'message' => 'Permission name format is invalid.',
            ], 422);
        }

        if (Permission::where('name', $name)->where('guard_name', 'web')->exists()) {
            return response()->json(['success' => false, 'error' => "Permission '{$name}' already exists.", 'message' => 'Permission already exists.'], 422);
        }

        $assignRoles = $request->input('assign_roles', []);
        if (!is_array($assignRoles)) {
            $assignRoles = [];
        }

        $permission = Permission::create(['name' => $name, 'guard_name' => 'web']);

        $adminRole = PermissionCatalog::findSpatieRole('Admin');
        if ($adminRole) {
            $adminRole->givePermissionTo($permission);
        }

        foreach ($assignRoles as $roleName) {
            $role = PermissionCatalog::findSpatieRole((string) $roleName);
            if ($role && $role->name !== 'Admin') {
                $role->givePermissionTo($permission);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Create Permission',
            "Created new application permission '{$name}'",
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => "Permission '{$name}' created successfully.",
            'permission' => $permission,
        ], 201);
    }

    /**
     * Delete a custom permission.
     */
    public function deletePermission(Request $request, $permissionId)
    {
        $admin = $this->requireRolesManage(true);
        if (!$admin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $permission = Permission::findOrFail($permissionId);

        if (in_array($permission->name, PermissionCatalog::protectedPermissionNames(), true)) {
            return response()->json([
                'success' => false,
                'error' => "System core permission '{$permission->name}' cannot be deleted.",
                'message' => 'Core system permissions cannot be deleted.',
            ], 403);
        }

        $permName = $permission->name;
        $permission->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->auditService->logActivity(
            $admin->id,
            'Delete Permission',
            "Deleted application permission '{$permName}'",
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => "Permission '{$permName}' deleted successfully.",
        ]);
    }

    /**
     * Manually flush Spatie permission cache.
     */
    public function resetCache(Request $request)
    {
        if (!$this->requireRolesManage(true)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return response()->json([
            'success' => true,
            'message' => 'Permission cache flushed successfully.',
        ]);
    }
}
