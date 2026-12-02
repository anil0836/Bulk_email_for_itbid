<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    protected $fillable = [
        'emp_id',
        'username',
        'name',
        'email',
        'password',
        'role',
        'manager_id',
        'assigned_server_id',
        'assigned_domain_id',
        'is_blocked',
        'daily_limit',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_blocked' => 'boolean',
            'daily_limit' => 'integer',
        ];
    }

    /**
     * Guard flag used when Spatie role assignment updates legacy role column directly.
     */
    public bool $skipRoleColumnSync = false;

    /**
     * Explicit guard for Spatie Role & Permission lookups.
     */
    protected string $guard_name = 'web';

    protected static function booted(): void
    {
        static::created(function (User $user) {
            if (!$user->skipRoleColumnSync) {
                $user->syncSpatieRoleFromColumn();
            }
        });

        static::saved(function (User $user) {
            if (!$user->skipRoleColumnSync && $user->wasChanged('role')) {
                $user->syncSpatieRoleFromColumn();
            }
        });
    }

    /**
     * Map and synchronize legacy role column to Spatie roles using syncRoles
     * so stale role assignments do not accumulate when changing roles.
     */
    public function syncSpatieRoleFromColumn(): void
    {
        try {
            $roleObj = \App\Support\PermissionCatalog::findSpatieRole((string) $this->role);

            if ($roleObj) {
                $currentRoles = $this->roles()->pluck('name')->all();
                if ($currentRoles !== [$roleObj->name]) {
                    $this->syncRoles([$roleObj->name]);
                    $this->refreshPermissionState();
                }
            }
        } catch (\Throwable $e) {
            // Ignore during early migrations or if permission tables are not ready
        }
    }

    /**
     * Clear in-memory Spatie role/permission relation caches on the User instance.
     */
    public function refreshPermissionState(): self
    {
        $this->unsetRelation('roles');
        $this->unsetRelation('permissions');

        return $this;
    }

    /**
     * Determine whether this user holds the privileged Admin role.
     */
    public function isAdminRole(): bool
    {
        if (method_exists($this, 'hasRole')) {
            if ($this->roles->isNotEmpty() || $this->roles()->exists()) {
                return $this->hasRole('Admin') || $this->hasRole('admin');
            }
        }

        return strtolower(trim((string) $this->role)) === 'admin';
    }

    /**
     * Resolve effective normalized legacy role ('admin', 'manager', 'line_manager', 'user', or custom slug).
     */
    public function effectiveRoleSlug(): string
    {
        $spatieRole = method_exists($this, 'getRoleNames')
            ? $this->getRoleNames()->first()
            : null;

        if ($spatieRole !== null && $spatieRole !== '') {
            return \App\Support\PermissionCatalog::toLegacyRoleColumn($spatieRole);
        }

        return \App\Support\PermissionCatalog::toLegacyRoleColumn((string) $this->role);
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function directReports()
    {
        return $this->hasMany(User::class, 'manager_id');
    }

    public function assignedServer()
    {
        return $this->belongsTo(Server::class, 'assigned_server_id');
    }

    public function assignedDomain()
    {
        return $this->belongsTo(SendingDomain::class, 'assigned_domain_id');
    }

    public function campaigns()
    {
        return $this->hasMany(Campaign::class, 'user_id');
    }

    public function managedCampaigns()
    {
        return $this->hasMany(Campaign::class, 'manager_user_id');
    }

    public function isTeamManager(): bool
    {
        return app(\App\Services\TeamService::class)->isTeamManager($this);
    }

    public function managedTeams(): array
    {
        return app(\App\Services\TeamService::class)->getManagedTeamsForUser($this);
    }

    public function getTeamAttribute(): ?string
    {
        return app(\App\Services\TeamService::class)->resolveUserTeam($this);
    }

    public function signatures()
    {
        return $this->hasMany(UserSignature::class, 'user_id');
    }

    public function templates()
    {
        return $this->hasMany(CampaignTemplate::class, 'user_id');
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class, 'user_id');
    }
}
