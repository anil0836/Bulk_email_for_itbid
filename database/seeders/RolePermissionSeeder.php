<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Seed independent module-level roles and permissions idempotently.
     */
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (PermissionCatalog::allPermissionNames() as $permName) {
            Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'web',
            ]);
        }

        $defaults = PermissionCatalog::defaultSeedPermissionsByRole();

        $adminRole = PermissionCatalog::findSpatieRole('Admin')
            ?? Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $adminRole->syncPermissions($defaults['Admin']);

        $managerRole = PermissionCatalog::findSpatieRole('Manager')
            ?? Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $managerRole->syncPermissions($defaults['Manager']);

        $lineManagerRole = PermissionCatalog::findSpatieRole('line_manager')
            ?? Role::firstOrCreate(['name' => 'Line Manager', 'guard_name' => 'web']);
        $lineManagerRole->syncPermissions($defaults['Line Manager']);

        $employeeRole = PermissionCatalog::findSpatieRole('Employee')
            ?? Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $employeeRole->syncPermissions($defaults['Employee']);

        // Synchronize users who do not yet have any Spatie role assigned
        User::query()->doesntHave('roles')->chunkById(100, function ($users) {
            foreach ($users as $user) {
                $user->syncSpatieRoleFromColumn();
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}
