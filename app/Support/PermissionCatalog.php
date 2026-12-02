<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Canonical catalog of independent module permissions and role normalization helpers.
 */
class PermissionCatalog
{
    /**
     * Granular module permissions organized by functional module.
     *
     * @return array<string, array<string, array{label: string, description: string}>>
     */
    public static function moduleGroups(): array
    {
        return [
            'Dashboard' => [
                'dashboard.view' => [
                    'label' => 'View Dashboard',
                    'description' => 'Access the outbound analytics dashboard and delivery metrics.',
                ],
            ],
            'Bulk Email' => [
                'bulk-mail.view' => [
                    'label' => 'Bulk Email View',
                    'description' => 'View the Bulk Email workspace and download sample CSV templates.',
                ],
                'bulk-mail.create' => [
                    'label' => 'Bulk Email Compose',
                    'description' => 'Upload/parse CSV lists, paste emails, and validate bulk recipients.',
                ],
                'bulk-mail.send' => [
                    'label' => 'Bulk Email Send',
                    'description' => 'Dispatch emails from the Bulk Email workspace.',
                ],
                'bulk-mail.manage' => [
                    'label' => 'Manage Bulk Email Tools',
                    'description' => 'Access simulator and advanced bulk-mail management controls.',
                ],
            ],
            'Campaigns' => [
                'campaigns.view' => [
                    'label' => 'View Campaigns',
                    'description' => 'View My Campaigns directory and filter campaign history.',
                ],
                'campaign.create' => [
                    'label' => 'Create Campaign',
                    'description' => 'Access Create Campaign wizard, query CRM recipients, and launch CRM campaigns.',
                ],
                'campaign.reports' => [
                    'label' => 'View Campaign Reports',
                    'description' => 'Open detailed campaign telemetry, delivery logs, and rendered previews.',
                ],
            ],
            'Content & Replies' => [
                'templates.manage' => [
                    'label' => 'Manage Templates',
                    'description' => 'Create, update, and delete saved email templates.',
                ],
                'signatures.manage' => [
                    'label' => 'Manage Signatures',
                    'description' => 'Access Signatures workspace and create, edit, delete, or set default signatures.',
                ],
                'inbound-replies.view' => [
                    'label' => 'View Inbound Replies',
                    'description' => 'View incoming tracked email replies.',
                ],
            ],
            'Management' => [
                'team-campaigns.view' => [
                    'label' => 'View Team Campaigns',
                    'description' => 'View subordinate campaign submissions and team members.',
                ],
                'team-campaigns.approve' => [
                    'label' => 'Approve Team Campaigns',
                    'description' => 'Approve or reject pending subordinate campaigns.',
                ],
            ],
            'Administration' => [
                'roles.manage' => [
                    'label' => 'Manage Roles & Permissions',
                    'description' => 'Configure role matrices, user role assignments, and direct permissions.',
                ],
                'users.manage' => [
                    'label' => 'Manage Users & Limits',
                    'description' => 'Create, update, block, and configure sending limits for users.',
                ],
                'infrastructure.manage' => [
                    'label' => 'Manage IPs & Domains',
                    'description' => 'Configure SMTP servers, sending domains, and CRM API settings.',
                ],
            ],
            'Email Suppressions' => [
                'email-suppressions.view' => [
                    'label' => 'View Suppressions',
                    'description' => 'View and export the global email suppression registry.',
                ],
                'email-suppressions.create' => [
                    'label' => 'Add Suppression',
                    'description' => 'Manually add email addresses to global suppression.',
                ],
                'email-suppressions.import' => [
                    'label' => 'Import Suppression CSV',
                    'description' => 'Bulk import suppressed addresses from CSV files.',
                ],
                'email-suppressions.resubscribe' => [
                    'label' => 'Resubscribe Suppressed',
                    'description' => 'Remove active suppressions and re-enable recipients.',
                ],
            ],
            'CRM Directory' => [
                'crm-directory.view' => [
                    'label' => 'View CRM Directory',
                    'description' => 'View synced Salesforce Leads, Accounts, Contacts, and Users.',
                ],
            ],
        ];
    }

    /**
     * Deprecated legacy permissions preserved in DB for audit/backward-compatibility.
     * They do NOT implicitly grant access to other modules or actions.
     *
     * @return array<string, array{label: string, description: string}>
     */
    public static function legacyPermissions(): array
    {
        return [
            'bulk-mail' => [
                'label' => 'Legacy Bulk Mail Flag',
                'description' => 'Deprecated legacy flag. Does not grant Bulk Email send/compose or Campaign creation.',
            ],
            'campaign.new' => [
                'label' => 'Legacy Campaign Alias (campaign.new)',
                'description' => 'Deprecated alias replaced by Create Campaign (campaign.create).',
            ],
            '/campaign/new' => [
                'label' => 'Legacy Route Alias (/campaign/new)',
                'description' => 'Deprecated alias replaced by Create Campaign (campaign.create).',
            ],
        ];
    }

    /**
     * Flat list of all canonical + legacy permission names.
     *
     * @return string[]
     */
    public static function allPermissionNames(): array
    {
        $names = [];
        foreach (self::moduleGroups() as $perms) {
            foreach (array_keys($perms) as $name) {
                $names[] = $name;
            }
        }
        foreach (array_keys(self::legacyPermissions()) as $legacy) {
            if (!in_array($legacy, $names, true)) {
                $names[] = $legacy;
            }
        }
        return $names;
    }

    /**
     * Core permission names protected from accidental deletion in Admin UI.
     *
     * @return string[]
     */
    public static function protectedPermissionNames(): array
    {
        return self::allPermissionNames();
    }

    /**
     * Default permission set seeded for standard roles in fresh test/seed runs.
     * Note: Production live role assignments must NEVER be overwritten by migrations.
     *
     * @return array<string, string[]>
     */
    public static function defaultSeedPermissionsByRole(): array
    {
        return [
            'Admin' => self::allPermissionNames(),
            'Manager' => [
                'dashboard.view',
                'bulk-mail.view',
                'bulk-mail.create',
                'bulk-mail.send',
                'bulk-mail.manage',
                'campaigns.view',
                'campaign.create',
                'campaign.reports',
                'signatures.manage',
                'templates.manage',
                'inbound-replies.view',
                'team-campaigns.view',
                'team-campaigns.approve',
            ],
            'Line Manager' => [
                'dashboard.view',
                'bulk-mail.view',
                'bulk-mail.create',
                'bulk-mail.send',
                'campaigns.view',
                'campaign.reports',
                'signatures.manage',
                'templates.manage',
                'inbound-replies.view',
                'team-campaigns.view',
                'team-campaigns.approve',
            ],
            'Employee' => [
                'dashboard.view',
                'bulk-mail.view',
                'bulk-mail.create',
                'bulk-mail.send',
                'campaigns.view',
                'campaign.reports',
                'signatures.manage',
                'templates.manage',
                'inbound-replies.view',
            ],
        ];
    }

    /**
     * Normalize a Spatie or legacy role string into the legacy `users.role` column value.
     */
    public static function toLegacyRoleColumn(?string $roleName): string
    {
        $normalized = strtolower(trim((string) $roleName));

        return match ($normalized) {
            'admin', 'administrator' => 'admin',
            'manager' => 'manager',
            'line manager', 'line_manager', 'linemanager' => 'line_manager',
            'employee', 'user', '' => 'user',
            default => $normalized,
        };
    }

    /**
     * Human-friendly display label for any role name.
     */
    public static function formatRoleDisplayName(?string $roleName): string
    {
        $trimmed = trim((string) $roleName);
        if ($trimmed === '') {
            return 'Employee';
        }

        return match (strtolower($trimmed)) {
            'admin' => 'Admin',
            'manager' => 'Manager',
            'line_manager', 'line manager' => 'Line Manager',
            'employee', 'user' => 'Employee',
            default => $trimmed,
        };
    }

    /**
     * Find an existing Spatie Role row in DB matching a legacy column value or Spatie role name
     * without creating duplicate `line_manager` vs `Line Manager` roles.
     */
    public static function findSpatieRole(?string $roleInput): ?Role
    {
        $raw = trim((string) $roleInput);
        if ($raw === '') {
            $raw = 'Employee';
        }

        $exact = Role::where('name', $raw)->where('guard_name', 'web')->first();
        if ($exact) {
            return $exact;
        }

        $lower = strtolower($raw);
        $candidates = match ($lower) {
            'admin', 'administrator' => ['admin', 'Admin'],
            'manager' => ['manager', 'Manager'],
            'line_manager', 'line manager', 'linemanager' => ['line_manager', 'Line Manager'],
            'employee', 'user' => ['Employee', 'employee'],
            default => [$raw, ucfirst($lower), $lower],
        };

        $rows = Role::where('guard_name', 'web')->get();
        foreach ($candidates as $candidate) {
            $match = $rows->first(fn (Role $r) => strcasecmp($r->name, $candidate) === 0);
            if ($match) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Check whether a collection of users contains another active Admin besides the given user ID.
     */
    public static function countAdminUsersExcluding(?int $excludeUserId = null): int
    {
        $query = User::query()->with('roles');
        if ($excludeUserId !== null) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->get()->filter(fn (User $u) => $u->isAdminRole())->count();
    }

    /**
     * Metadata list helper for UI rendering (grouped canonical + legacy).
     *
     * @return array<string, mixed>
     */
    public static function frontendMetadata(): array
    {
        $modules = [];
        foreach (self::moduleGroups() as $groupName => $items) {
            $modules[] = [
                'module' => $groupName,
                'legacy' => false,
                'permissions' => collect($items)->map(fn ($meta, $name) => [
                    'name' => $name,
                    'label' => $meta['label'],
                    'description' => $meta['description'],
                ])->values()->all(),
            ];
        }

        $legacy = [
            'module' => 'Legacy Aliases (Non-Authoritative)',
            'legacy' => true,
            'permissions' => collect(self::legacyPermissions())->map(fn ($meta, $name) => [
                'name' => $name,
                'label' => $meta['label'],
                'description' => $meta['description'],
            ])->values()->all(),
        ];

        return [
            'groups' => array_merge($modules, [$legacy]),
            'protected' => self::protectedPermissionNames(),
        ];
    }
}
