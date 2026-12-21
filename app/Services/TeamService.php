<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\SalesforceSfUser;
use App\Models\SalesforceUser;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TeamService
{
    /**
     * Per-instance cache of Schema::hasTable() results.
     *
     * @var array<string, bool>
     */
    protected array $tableExistsCache = [];

    /**
     * Per-instance cache of resolved teams keyed by user identifier.
     *
     * @var array<string, ?string>
     */
    protected array $userTeamCache = [];

    /**
     * Per-instance cache of managed teams keyed by user identifier.
     *
     * @var array<string, array<string>>
     */
    protected array $managedTeamsCache = [];

    protected function hasTable(string $table): bool
    {
        if (!array_key_exists($table, $this->tableExistsCache)) {
            $this->tableExistsCache[$table] = Schema::hasTable($table);
        }

        return $this->tableExistsCache[$table];
    }

    /**
     * Resolves the Team name for a given user.
     */
    public function resolveUserTeam(User|int|string|null $user): ?string
    {
        if (!$user) {
            return null;
        }

        $cacheKey = $user instanceof User
            ? 'id:' . $user->id
            : (is_numeric($user) ? 'id:' . (int) $user : 'str:' . (string) $user);

        if (array_key_exists($cacheKey, $this->userTeamCache)) {
            return $this->userTeamCache[$cacheKey];
        }

        // Prevent cycles if manager_id forms a loop
        $this->userTeamCache[$cacheKey] = null;

        $localUser = null;
        $username = null;
        $email = null;
        $empId = null;

        if ($user instanceof User) {
            $localUser = $user;
            $username = $user->username;
            $email = $user->email;
            $empId = $user->emp_id;
        } elseif (is_numeric($user)) {
            $localUser = User::find($user);
            if ($localUser) {
                $username = $localUser->username;
                $email = $localUser->email;
                $empId = $localUser->emp_id;
            }
        } else {
            $username = (string) $user;
            $email = (string) $user;
        }

        $hasSfUsersTable = $this->hasTable('salesforce_sf_users');
        $hasStdUsersTable = $this->hasTable('salesforce_users');

        // 1. Look up in salesforce_sf_users by email, emp_code, or name
        if ($hasSfUsersTable) {
            $sfUser = SalesforceSfUser::where(function ($q) use ($email, $username, $empId) {
                if ($email) {
                    $q->where('emp_email', $email);
                }
                if ($username) {
                    $q->orWhere('name', $username);
                }
                if ($empId) {
                    $q->orWhere('emp_code', $empId);
                }
            })
            ->whereNotNull('team')
            ->where('team', '!=', '')
            ->first();

            if ($sfUser && !empty($sfUser->team)) {
                return $this->userTeamCache[$cacheKey] = trim($sfUser->team);
            }
        }

        // 2. Check if the user is a Manager in salesforce_users where first_name is a team
        if ($hasStdUsersTable && $hasSfUsersTable) {
            $sfManager = SalesforceUser::where(function ($q) use ($email, $username) {
                if ($email) {
                    $q->where('email', $email);
                }
                if ($username) {
                    $q->orWhere('username', $username)
                      ->orWhere('first_name', $username);
                }
            })
            ->whereNotNull('first_name')
            ->where('first_name', '!=', '')
            ->first();

            if ($sfManager) {
                $teamName = trim($sfManager->first_name);
                $teamExists = SalesforceSfUser::where('team', $teamName)->exists();
                if ($teamExists) {
                    return $this->userTeamCache[$cacheKey] = $teamName;
                }
            }
        }

        // 3. Check if username or first word of name directly matches a known team
        if ($hasSfUsersTable && $username) {
            $directTeam = SalesforceSfUser::where('team', $username)->first();
            if ($directTeam) {
                return $this->userTeamCache[$cacheKey] = $directTeam->team;
            }
        }

        // 4. Fallback to local manager's name/team if present
        if ($localUser && $localUser->manager_id) {
            $manager = User::find($localUser->manager_id);
            if ($manager) {
                $mgrTeam = $this->resolveUserTeam($manager);
                if ($mgrTeam) {
                    return $this->userTeamCache[$cacheKey] = $mgrTeam;
                }
                return $this->userTeamCache[$cacheKey] = ($manager->name ?: $manager->username);
            }
        }

        return $this->userTeamCache[$cacheKey] = null;
    }

    /**
     * Resolves Team Manager information given a team name.
     * Team is matched with first_name of salesforce_users.
     */
    public function resolveTeamManager(?string $team): ?array
    {
        if (empty($team) || !Schema::hasTable('salesforce_users')) {
            return null;
        }

        $cleanTeam = trim($team);

        // Match team with first_name in salesforce_users
        $sfManager = SalesforceUser::where('first_name', $cleanTeam)
            ->orWhere('first_name', 'like', $cleanTeam)
            ->orWhere('name', 'like', $cleanTeam . ' %')
            ->first();

        if (!$sfManager) {
            return null;
        }

        // Resolve local User for this Salesforce manager
        $localUser = User::where('email', $sfManager->email)
            ->orWhere('username', $sfManager->username)
            ->orWhere('username', $sfManager->first_name)
            ->first();

        return [
            'salesforce_id' => $sfManager->salesforce_id,
            'name' => $sfManager->name,
            'first_name' => $sfManager->first_name,
            'last_name' => $sfManager->last_name,
            'email' => $sfManager->email,
            'username' => $sfManager->username,
            'local_user_id' => $localUser?->id,
            'local_user' => $localUser,
            'salesforce_user' => $sfManager,
        ];
    }

    /**
     * Returns all team names managed by a given user.
     */
    public function getManagedTeamsForUser(User|int|string|null $user): array
    {
        if (!$user) {
            return [];
        }

        $cacheKey = $user instanceof User
            ? 'id:' . $user->id
            : (is_numeric($user) ? 'id:' . (int) $user : 'str:' . (string) $user);

        if (array_key_exists($cacheKey, $this->managedTeamsCache)) {
            return $this->managedTeamsCache[$cacheKey];
        }

        $localUser = $user instanceof User ? $user : User::find($user);
        $role = $localUser ? $localUser->effectiveRoleSlug() : null;
        $username = $localUser ? $localUser->username : (string) $user;
        $email = $localUser ? $localUser->email : (string) $user;

        $hasSfUsersTable = $this->hasTable('salesforce_sf_users');
        $hasStdUsersTable = $this->hasTable('salesforce_users');

        // Admin manages all teams
        if ($localUser && $localUser->isAdminRole()) {
            if (!$hasSfUsersTable) {
                return $this->managedTeamsCache[$cacheKey] = [];
            }

            return $this->managedTeamsCache[$cacheKey] = SalesforceSfUser::whereNotNull('team')
                ->where('team', '!=', '')
                ->distinct()
                ->pluck('team')
                ->toArray();
        }

        $managedTeams = [];

        // 1. Check if user maps to salesforce_users where first_name is a team in salesforce_sf_users
        if ($hasStdUsersTable && $hasSfUsersTable) {
            $firstNames = SalesforceUser::where(function ($q) use ($email, $username) {
                if ($email) {
                    $q->where('email', $email);
                }
                if ($username) {
                    $q->orWhere('username', $username)
                      ->orWhere('first_name', $username);
                }
            })
            ->whereNotNull('first_name')
            ->where('first_name', '!=', '')
            ->pluck('first_name')
            ->unique()
            ->values()
            ->all();

            if (!empty($firstNames)) {
                $existingTeams = SalesforceSfUser::whereIn('team', $firstNames)
                    ->distinct()
                    ->pluck('team')
                    ->all();
                foreach ($existingTeams as $team) {
                    if (!in_array($team, $managedTeams, true)) {
                        $managedTeams[] = $team;
                    }
                }
            }
        }

        // 2. Direct match by username / first_name in salesforce_sf_users teams
        if ($hasSfUsersTable && $username) {
            $sfTeams = SalesforceSfUser::where('team', $username)->distinct()->pluck('team')->toArray();
            foreach ($sfTeams as $t) {
                if (!in_array($t, $managedTeams, true)) {
                    $managedTeams[] = $t;
                }
            }
        }

        // 3. Check direct subordinates via local users table (if effective role === 'manager' or 'line_manager')
        if ($localUser && in_array($role, ['manager', 'line_manager'], true)) {
            $subordinateIds = User::where('manager_id', $localUser->id)->pluck('id')->toArray();

            // If manager, also check recursive subordinates (e.g. users under line managers)
            if ($localUser->role === 'manager' && !empty($subordinateIds)) {
                $subLineManagerIds = User::whereIn('id', $subordinateIds)->where('role', 'line_manager')->pluck('id')->toArray();
                if (!empty($subLineManagerIds)) {
                    $subUserIds = User::whereIn('manager_id', $subLineManagerIds)->pluck('id')->toArray();
                    $subordinateIds = array_unique(array_merge($subordinateIds, $subUserIds));
                }
            }

            foreach ($subordinateIds as $subId) {
                $subTeam = $this->resolveUserTeam($subId);
                if ($subTeam && !in_array($subTeam, $managedTeams, true)) {
                    $managedTeams[] = $subTeam;
                }
            }
            // If still empty, add manager's own team or manager username
            if (empty($managedTeams)) {
                $selfTeam = $this->resolveUserTeam($localUser);
                if ($selfTeam) {
                    $managedTeams[] = $selfTeam;
                }
            }
        }

        return $this->managedTeamsCache[$cacheKey] = $managedTeams;
    }

    /**
     * Checks if a user is a Team Manager.
     */
    public function isTeamManager(User|int|string|null $user): bool
    {
        if (!$user) {
            return false;
        }

        $localUser = $user instanceof User ? $user : User::find($user);
        if ($localUser && ($localUser->isAdminRole() || in_array($localUser->effectiveRoleSlug(), ['manager', 'line_manager'], true))) {
            return true;
        }

        $teams = $this->getManagedTeamsForUser($user);
        return count($teams) > 0;
    }

    /**
     * Retrieves all team members for a manager (both local User records and SF_User__c profiles).
     */
    public function getTeamMembersForManager(User $user, ?array $precomputedTeams = null): Collection
    {
        if ($user->isAdminRole()) {
            return User::whereIn('role', ['user', 'line_manager', 'manager'])->select('id', 'username', 'emp_id', 'email', 'name', 'role')->get();
        }

        $teams = $precomputedTeams ?? $this->getManagedTeamsForUser($user);

        // Find all SF Users in those teams
        $hasSfUsersTable = $this->hasTable('salesforce_sf_users') && !empty($teams);
        $sfEmails = $hasSfUsersTable ? SalesforceSfUser::whereIn('team', $teams)->whereNotNull('emp_email')->pluck('emp_email')->toArray() : [];
        $sfCodes = $hasSfUsersTable ? SalesforceSfUser::whereIn('team', $teams)->whereNotNull('emp_code')->pluck('emp_code')->toArray() : [];
        $sfNames = $hasSfUsersTable ? SalesforceSfUser::whereIn('team', $teams)->whereNotNull('name')->pluck('name')->toArray() : [];

        // Direct and recursive subordinates
        $directSubordinateIds = User::where('manager_id', $user->id)->pluck('id')->toArray();
        $allSubordinateIds = $directSubordinateIds;
        if ($user->effectiveRoleSlug() === 'manager' && !empty($directSubordinateIds)) {
            $subSubIds = User::whereIn('manager_id', $directSubordinateIds)->pluck('id')->toArray();
            $allSubordinateIds = array_unique(array_merge($allSubordinateIds, $subSubIds));
        }

        $members = User::where(function ($q) use ($user, $teams, $sfEmails, $sfCodes, $sfNames, $allSubordinateIds) {
            $q->whereIn('id', $allSubordinateIds)
              ->orWhereIn('email', $sfEmails)
              ->orWhereIn('emp_id', $sfCodes)
              ->orWhereIn('username', $sfNames);
        })
        ->where('id', '!=', $user->id)
        ->select('id', 'username', 'emp_id', 'email', 'name', 'role')
        ->distinct()
        ->get();

        return $members;
    }

    /**
     * Checks if a manager has authority over a specific user.
     */
    public function isManagerOfUser(User $manager, User $member): bool
    {
        if ($manager->id === $member->id) {
            return true;
        }

        if ($manager->isAdminRole()) {
            return true;
        }

        if ($member->manager_id === $manager->id) {
            return true;
        }

        // Support two-tier hierarchy: Manager -> Line Manager -> Employee
        if ($manager->effectiveRoleSlug() === 'manager' && $member->manager_id) {
            $lineMgr = User::find($member->manager_id);
            if ($lineMgr && $lineMgr->manager_id === $manager->id) {
                return true;
            }
        }

        $managedTeams = $this->getManagedTeamsForUser($manager);
        $memberTeam = $this->resolveUserTeam($member);

        return $memberTeam && in_array($memberTeam, $managedTeams);
    }

    /**
     * Backfills a Campaign model with its team, manager_salesforce_id, and manager_user_id.
     */
    public function backfillCampaign(Campaign $campaign): void
    {
        if (!$campaign->user_id) {
            return;
        }

        $user = $campaign->user ?: User::find($campaign->user_id);
        if (!$user) {
            return;
        }

        $team = $campaign->team ?: $this->resolveUserTeam($user);
        $manager = $this->resolveTeamManager($team);

        $campaign->update([
            'team' => $team,
            'manager_salesforce_id' => $manager ? $manager['salesforce_id'] : $campaign->manager_salesforce_id,
            'manager_user_id' => $manager && $manager['local_user_id'] ? $manager['local_user_id'] : ($campaign->manager_user_id ?: $user->manager_id),
        ]);
    }
}
