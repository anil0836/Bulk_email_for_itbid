<?php

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Newly added granular module permissions introduced by the RBAC independence fix.
     */
    private array $newPermissions = [
        'dashboard.view',
        'campaigns.view',
        'campaign.reports',
        'team-campaigns.approve',
        'roles.manage',
        'crm-directory.view',
    ];

    /**
     * Run the migrations without truncating or overwriting existing role permissions.
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $newlyCreated = [];
        foreach (PermissionCatalog::allPermissionNames() as $name) {
            $perm = Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
            $newlyCreated[$name] = $perm->wasRecentlyCreated;
        }

        // Ensure core roles exist without creating duplicate Line Manager / line_manager rows
        $adminRole = PermissionCatalog::findSpatieRole('Admin')
            ?? Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $managerRole = PermissionCatalog::findSpatieRole('Manager')
            ?? Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $employeeRole = PermissionCatalog::findSpatieRole('Employee')
            ?? Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $lineManagerRole = PermissionCatalog::findSpatieRole('line_manager')
            ?? Role::firstOrCreate(['name' => 'Line Manager', 'guard_name' => 'web']);

        // Admin always retains all permissions
        $adminRole->givePermissionTo(PermissionCatalog::allPermissionNames());

        // Preserve existing non-admin role permissions completely; only seed newly created module view/approval defaults
        $nonAdminRoles = collect([$managerRole, $lineManagerRole, $employeeRole])->unique('id');
        foreach ($nonAdminRoles as $role) {
            foreach (['dashboard.view', 'campaigns.view', 'campaign.reports'] as $defaultViewPerm) {
                if ($newlyCreated[$defaultViewPerm] ?? false) {
                    $role->givePermissionTo($defaultViewPerm);
                }
            }

            if (($newlyCreated['team-campaigns.approve'] ?? false) && $role->hasPermissionTo('team-campaigns.view')) {
                $role->givePermissionTo('team-campaigns.approve');
            }
        }

        // Backfill missing Spatie role links for users that have no model_has_roles rows yet
        User::query()->doesntHave('roles')->chunkById(100, function ($users) {
            foreach ($users as $user) {
                $user->syncSpatieRoleFromColumn();
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations cleanly without touching historical permissions.
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::whereIn('name', $this->newPermissions)
            ->where('guard_name', 'web')
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
