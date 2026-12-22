<?php

namespace App\Models\User;

use App\Enums\Supplier\SupplierStatus;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Inventory\Supplier;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\Organization\TeamInvitation;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use HasTeams {
        switchTeam as traitSwitchTeam;
    }
    use Notifiable;
    use SoftDeletes;
    use TwoFactorAuthenticatable;

    protected static function newFactory()
    {
        return \Database\Factories\UserFactory::new();
    }

    protected $fillable = [
        'name',
        'email',
        'password',
        'password_change_required',
        'organization_id',
        'current_team_id',
        'employee_id',
        'phone',
        'department',
        'job_title',
        'hire_date',
        'is_active',
        'last_login_at',
        'password_expires_at',
        'preferences',
        'permissions',
        'bio',
        'timezone',
        'language',
        'notification_settings',
        'metadata',
        'is_supplier',
        'supplier_id',
        'supplier_status',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'hire_date' => 'date',
        'last_login_at' => 'datetime',
        'is_active' => 'boolean',
        'password_change_required' => 'boolean',
        'preferences' => 'array',
        'permissions' => 'array',
        'notification_settings' => 'array',
        'is_supplier' => 'boolean',
        'supplier_status' => SupplierStatus::class,
    ];

    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * The user's organization id, or a 403 when the account has none.
     */
    public function requireOrganizationId(): int
    {
        if ($this->organization_id === null) {
            abort(403, 'Your account is not linked to an organization.');
        }

        return (int) $this->organization_id;
    }

    /**
     * Enhanced Relationships
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function managedTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'team_lead_id');
    }

    public function createdTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'created_by');
    }

    public function userTeams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'user_teams')
            ->withPivot('role_id', 'joined_at', 'is_active', 'permissions')
            ->withTimestamps();
    }

    public function activeTeams(): BelongsToMany
    {
        return $this->userTeams()->wherePivot('is_active', true);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('organization_id', 'team_id', 'expires_at')
            ->withTimestamps();
    }

    public function assignRole(Role $role, ?int $organizationId = null, ?int $teamId = null): void
    {
        if (! $this->roles()->wherePivot('role_id', $role->id)->wherePivot('organization_id', $organizationId)->wherePivot('team_id', $teamId)->exists()) {
            $this->roles()->attach($role->id, [
                'organization_id' => $organizationId,
                'team_id' => $teamId,
            ]);

            $this->dispatchRoleChange($role, 'assigned', $organizationId);
        }
    }

    /**
     * Highest roles.level among the roles this user holds in their organization (0 when none).
     */
    public function highestRoleLevel(): int
    {
        $ownerLevel = null;
        $highest = 0;

        foreach ($this->roles()->wherePivot('organization_id', $this->organization_id)->get() as $role) {
            $level = (int) $role->level;

            // Organization-scoped (custom) roles are tenant-editable data: never let one outrank the owner role
            if ($role->organization_id !== null) {
                $ownerLevel ??= (int) (Role::whereNull('organization_id')->where('slug', 'organization_owner')->value('level') ?? 1000);
                $level = min($level, $ownerLevel - 1);
            }

            $highest = max($highest, $level);
        }

        return $highest;
    }

    /**
     * Whether this user may hand $role to somebody in their own organization (invite or assign).
     * Blocks privilege escalation: nobody grants a role above their own level, super_admin is
     * only grantable by a super_admin, and roles of other organizations or inactive roles are never grantable.
     */
    public function canGrantRole(Role $role): bool
    {
        if (! $role->is_active) {
            return false;
        }

        if ($role->organization_id !== null && (int) $role->organization_id !== (int) $this->organization_id) {
            return false;
        }

        if ($role->slug === 'super_admin') {
            return $this->hasRole('super_admin');
        }

        if ((int) $role->level > $this->highestRoleLevel()) {
            return false;
        }

        // Nobody hands out permissions they do not hold themselves (custom roles carry arbitrary permission sets)
        return $this->ungrantablePermissions($role->permissions ?? []) === [];
    }

    /**
     * Permissions that only a holder may hand on. '*' is super_admin only. For owner/admin, hasPermission() is
     * true for everything within their organization, except these keys, which they must hold explicitly:
     * 'roles.edit_system' rewrites roles shared by every tenant and 'admin.access' opens the admin area.
     */
    public const RESTRICTED_PERMISSIONS = ['*', 'roles.edit_system', 'admin.access'];

    public function canGrantPermission(string $permission): bool
    {
        if ($this->hasRole('super_admin')) {
            return true;
        }

        if ($permission === '*') {
            return false;
        }

        if (in_array($permission, self::RESTRICTED_PERMISSIONS, true)) {
            return in_array($permission, $this->getEffectivePermissions(), true);
        }

        return $this->hasPermission($permission);
    }

    /**
     * The subset of $permissions this user may not hand on.
     *
     * @return array<int, string>
     */
    public function ungrantablePermissions(array $permissions): array
    {
        return array_values(array_filter(
            array_unique($permissions),
            fn ($permission) => ! is_string($permission) || ! $this->canGrantPermission($permission)
        ));
    }

    /**
     * Whether this user may act on (edit, reset the password of, deactivate, delete) $target: same organization
     * and the target does not outrank them. Equal level is allowed; super_admin may manage anybody, in any organization.
     * Callers decide separately what self-service is allowed.
     */
    public function canManageUser(User $target): bool
    {
        if ($this->hasRole('super_admin')) {
            return true;
        }

        if ($this->organization_id === null || (int) $target->organization_id !== (int) $this->organization_id) {
            return false;
        }

        return $target->highestRoleLevel() <= $this->highestRoleLevel();
    }

    /**
     * Why $requested cannot become $target's direct permissions, or null when allowed (or unchanged).
     * Never your own; needs roles.assign_users; never a user who outranks you; additions must be known keys
     * ($knownKeys) that you hold yourself ('*' only for super_admin). Removals are always fine.
     */
    public function permissionChangeError(User $target, array $requested, array $knownKeys): ?string
    {
        $requested = array_values(array_unique($requested));
        $current = array_values(array_unique($target->permissions ?? []));
        $added = array_values(array_diff($requested, $current));

        if ($added === [] && array_diff($current, $requested) === []) {
            return null;
        }

        if ($this->id === $target->id) {
            return 'You cannot change your own permissions.';
        }

        if (! $this->hasPermission('roles.assign_users')) {
            return 'You do not have permission to change user permissions.';
        }

        if (! $this->canManageUser($target)) {
            return 'You cannot change the permissions of a user who outranks you.';
        }

        foreach ($added as $permission) {
            $known = is_string($permission) && (in_array($permission, $knownKeys, true) || ($permission === '*' && $this->hasRole('super_admin')));
            if (! $known) {
                return 'Unknown permission requested.';
            }
        }

        if ($this->ungrantablePermissions($added) !== []) {
            return 'You cannot grant a permission you do not hold yourself.';
        }

        return null;
    }

    /**
     * Replace the roles this user holds in their own organization with $role. Roles pivoted to other
     * organizations are left alone.
     */
    public function replaceOrganizationRoles(Role $role): void
    {
        $this->roles()->wherePivot('organization_id', $this->organization_id)->detach();
        $this->roles()->attach($role->id, ['organization_id' => $this->organization_id, 'team_id' => null]);
    }

    /**
     * Why this user may not move $target onto $newRole, or null when the change is allowed.
     * Rules: needs roles.assign_users; not on yourself; only roles you could grant yourself (see canGrantRole);
     * never a user who currently outranks you; never demote the last organization owner.
     */
    public function roleChangeError(User $target, Role $newRole): ?string
    {
        if ((int) $target->organization_id !== (int) $this->organization_id) {
            return 'You can only change roles of users in your own organization.';
        }

        if ($this->id === $target->id) {
            return 'You cannot change your own role.';
        }

        if (! $this->hasPermission('roles.assign_users')) {
            return 'You do not have permission to assign roles.';
        }

        if (! $this->canGrantRole($newRole)) {
            return 'You cannot assign a role above your own or outside your organization.';
        }

        if ($target->highestRoleLevel() > $this->highestRoleLevel() && ! $this->hasRole('super_admin')) {
            return 'You cannot change the role of a user who outranks you.';
        }

        $staysOwner = $newRole->slug === 'organization_owner' && $newRole->organization_id === null;
        if (! $staysOwner && $target->isLastActiveOrganizationOwner()) {
            return 'This is the last organization owner; assign another owner first.';
        }

        return null;
    }

    /**
     * Active, non-deleted users holding the SYSTEM organization_owner role in $organizationId.
     */
    protected static function activeOwnersQuery(int $organizationId)
    {
        return static::query()
            ->where('users.organization_id', $organizationId)
            ->where('users.is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.slug', 'organization_owner')
                ->whereNull('roles.organization_id')
                ->where('user_roles.organization_id', $organizationId));
    }

    /**
     * Whether another ACTIVE, non-deleted user in the same organization holds the organization_owner role.
     */
    public function hasOtherOrganizationOwner(): bool
    {
        return $this->organization_id !== null
            && static::activeOwnersQuery((int) $this->organization_id)->where('users.id', '!=', $this->id)->exists();
    }

    /**
     * Whether this user is the only active organization owner of their organization, i.e. removing, demoting
     * or deactivating them (or moving them elsewhere) would leave the organization without one.
     *
     * With $lock = true the organization's owner rows are locked FOR UPDATE (call inside DB::transaction) and the
     * count is re-read in a fresh statement, so two owners demoting each other concurrently serialize and the
     * second one sees the first one's committed change.
     */
    public function isLastActiveOrganizationOwner(bool $lock = false): bool
    {
        if ($this->organization_id === null) {
            return false;
        }

        $organizationId = (int) $this->organization_id;

        if ($lock) {
            static::activeOwnersQuery($organizationId)->orderBy('users.id')->lockForUpdate()->pluck('users.id');
        }

        $ids = static::activeOwnersQuery($organizationId)->pluck('users.id');

        return $ids->contains($this->id) && $ids->count() === 1;
    }

    public function removeRole(Role $role, ?int $organizationId = null): void
    {
        $detached = $this->roles()->wherePivot('organization_id', $organizationId)->detach($role->id);
        if ($detached > 0) {
            $this->dispatchRoleChange($role, 'removed', $organizationId);
        }
    }

    protected function dispatchRoleChange(Role $role, string $action, ?int $organizationId): void
    {
        $orgId = $organizationId ?? $this->organization_id;
        if (! $orgId) {
            return;
        }

        $actor = auth()->user();
        $actorName = $actor && $actor->id !== $this->id ? $actor->name : null;

        app(\App\Services\NotificationService::class)->dispatchEvent(
            eventKey: 'security.role.changed',
            organizationId: (int) $orgId,
            args: [
                (string) ($this->name ?? $this->email),
                $action,
                (string) $role->name,
                $actorName,
            ],
            relatedId: $this->id.':'.$role->id.':'.$action,
        );
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(UserActivityLog::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(\App\Models\Notification\DeviceToken::class);
    }

    public function sentTeamInvitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class, 'invited_by');
    }

    public function createdProducts(): HasMany
    {
        return $this->hasMany(Product::class, 'created_by');
    }

    public function capturedIntakeItems(): HasMany
    {
        return $this->hasMany(ProductIntakeQueue::class, 'captured_by');
    }

    public function processedIntakeItems(): HasMany
    {
        return $this->hasMany(ProductIntakeQueue::class, 'processed_by');
    }

    /**
     * Team Management Methods
     */
    public function joinTeam(Team $team, Role $role, array $permissions = []): bool
    {
        if ($this->isMemberOfTeam($team)) {
            return false;
        }

        if ($team->isAtCapacity()) {
            return false;
        }

        $this->userTeams()->attach($team->id, [
            'role_id' => $role->id,
            'joined_at' => now(),
            'is_active' => true,
            'permissions' => json_encode($permissions), // pivot rows are not cast
        ]);

        $this->logActivity('team_joined', "Joined team: {$team->name}", [
            'team_id' => $team->id,
            'role_id' => $role->id,
        ]);

        return true;
    }

    public function leaveTeam(Team $team): bool
    {
        if (! $this->isMemberOfTeam($team)) {
            return false;
        }

        $this->userTeams()->detach($team->id);

        $this->logActivity('team_left', "Left team: {$team->name}", [
            'team_id' => $team->id,
        ]);

        return true;
    }

    /**
     * Whether this user is the designated lead of the team (teams.team_lead_id).
     */
    public function isTeamLead(Team $team): bool
    {
        return $team->team_lead_id !== null && (int) $team->team_lead_id === (int) $this->id;
    }

    /**
     * Whether this user leads at least one team that $other is a member of.
     */
    public function leadsAnyTeamWith(User $other): bool
    {
        $teamIds = $other->userTeams()->pluck('teams.id');

        return Team::where('team_lead_id', $this->id)->whereIn('id', $teamIds)->exists();
    }

    public function isMemberOfTeam(Team $team): bool
    {
        return $this->userTeams()->where('team_id', $team->id)->exists();
    }

    /**
     * Jetstream's switchTeam, refusing teams outside the user's organization.
     */
    public function switchTeam($team)
    {
        if ($team !== null && ! $team->sharesOrganizationWith($this)) {
            return false;
        }

        return $this->traitSwitchTeam($team);
    }

    public function isActiveInTeam(Team $team): bool
    {
        return $this->activeTeams()->where('team_id', $team->id)->exists();
    }

    public function getTeamRole(Team $team): ?Role
    {
        $pivot = $this->userTeams()->where('team_id', $team->id)->first()?->pivot;

        return $pivot ? Role::find($pivot->role_id) : null;
    }

    public function changeTeamRole(Team $team, Role $newRole): bool
    {
        if (! $this->isMemberOfTeam($team)) {
            return false;
        }

        $oldRole = $this->getTeamRole($team);

        $this->userTeams()->updateExistingPivot($team->id, [
            'role_id' => $newRole->id,
            'updated_at' => now(),
        ]);

        $this->logActivity('role_changed', "Role changed in team: {$team->name}", [
            'team_id' => $team->id,
            'old_role_id' => $oldRole?->id,
            'new_role_id' => $newRole->id,
        ]);

        return true;
    }

    public function deactivateFromTeam(Team $team): bool
    {
        if (! $this->isMemberOfTeam($team)) {
            return false;
        }

        $this->userTeams()->updateExistingPivot($team->id, [
            'is_active' => false,
            'updated_at' => now(),
        ]);

        return true;
    }

    public function reactivateInTeam(Team $team): bool
    {
        if (! $this->isMemberOfTeam($team)) {
            return false;
        }

        $this->userTeams()->updateExistingPivot($team->id, [
            'is_active' => true,
            'updated_at' => now(),
        ]);

        return true;
    }

    /**
     * Enhanced Role & Permission Methods (updating existing methods)
     */
    public function getPrimaryRole(): ?string
    {
        // Try exact match first (team-specific role)
        $role = $this->roles()
            ->trustedSlug()
            ->wherePivot('organization_id', $this->organization_id)
            ->wherePivot('team_id', $this->current_team_id)
            ->first();

        // Fallback: organization-wide role (team_id = null)
        if (! $role) {
            $role = $this->roles()
                ->trustedSlug()
                ->wherePivot('organization_id', $this->organization_id)
                ->wherePivot('team_id', null)
                ->first();
        }

        // Last resort: any role for organization
        if (! $role) {
            $role = $this->roles()
                ->trustedSlug()
                ->wherePivot('organization_id', $this->organization_id)
                ->first();
        }

        return $role?->slug;
    }

    public function getDashboardType(): string
    {
        $role = $this->getPrimaryRole();

        return match ($role) {
            'organization_owner', 'admin', 'manager' => 'owner',
            'buyer', 'sourcing_specialist' => 'buyer',
            'lister', 'listing_specialist' => 'lister',
            'fulfillment_manager', 'shipper' => 'fulfillment',
            'support_agent' => 'support',
            default => 'basic'
        };
    }

    public function getEffectivePermissions(): array
    {
        $permissions = [];

        // Get permissions from roles
        $roles = $this->roles()
            ->wherePivot('organization_id', $this->organization_id)
            ->get();

        foreach ($roles as $role) {
            if ($role->permissions) {
                $granted = $role->permissions;

                // Organization-scoped (custom) roles are tenant-editable: restricted permissions never take effect
                if ($role->organization_id !== null) {
                    $granted = array_values(array_diff($granted, self::RESTRICTED_PERMISSIONS));
                }

                $permissions = array_merge($permissions, $granted);
            }
        }

        // Add user-specific permissions
        if ($this->permissions) {
            $permissions = array_merge($permissions, $this->permissions);
        }

        // Add team-specific permissions
        $teamPermissions = $this->activeTeams()
            ->get()
            ->pluck('pivot.permissions')
            ->flatten()
            ->filter()
            ->toArray();

        $permissions = array_merge($permissions, $teamPermissions);

        return array_unique($permissions);
    }

    public function hasPermission(string $permission, ?int $organizationId = null): bool
    {
        // Organization owners and admins have all permissions
        $primaryRole = $this->getPrimaryRole();
        if (in_array($primaryRole, ['organization_owner', 'admin'])) {
            return true;
        }

        $effectivePermissions = $this->getEffectivePermissions();

        return in_array($permission, $effectivePermissions);
    }

    /**
     * Whether the user can see the supplier section at all (page + sidebar link).
     * Manager-tier and up. Lister/Buyer/Fulfillment/Shipper/Employee/Support are
     * intentionally excluded — supplier data is operational management info, not
     * a fulfillment-floor concern.
     */
    public function canViewSuppliers(): bool
    {
        return in_array($this->getPrimaryRole(), [
            'super_admin', 'organization_owner', 'admin', 'manager',
        ], true);
    }

    /**
     * Whether the user can edit Admin Configuration on a supplier (Status, Tier,
     * Commission Structure, Settlement Frequency). Owner-tier only — payout and
     * tier policy are not delegated below ownership.
     */
    public function canManageSupplierAdminConfig(): bool
    {
        return in_array($this->getPrimaryRole(), [
            'super_admin', 'organization_owner',
        ], true);
    }

    public function getQuickActions(): array
    {
        $dashboardType = $this->getDashboardType();

        return match ($dashboardType) {
            'owner' => [
                ['label' => 'View Reports', 'route' => 'inventory.reports.analytics', 'icon' => 'chart-bar'],
                ['label' => 'Manage Teams', 'route' => 'teams.index', 'icon' => 'users'],
                ['label' => 'Organization Settings', 'route' => 'settings.organization', 'icon' => 'cog'],
            ],
            'buyer' => [
                ['label' => 'ROI Analysis', 'route' => 'inventory.reports.analytics', 'icon' => 'calculator'],
                ['label' => 'Add Products', 'route' => 'inventory.products.create', 'icon' => 'plus'],
                ['label' => 'Suppliers', 'route' => 'admin.suppliers.index', 'icon' => 'truck'],
            ],
            'lister' => [
                ['label' => 'Intake Queue', 'route' => 'intake-queue.index', 'icon' => 'inbox'],
                ['label' => 'Create Listing', 'route' => 'inventory.products.create', 'icon' => 'plus'],
                ['label' => 'Templates', 'route' => 'settings.templates', 'icon' => 'copy'],
            ],
            'fulfillment' => [
                ['label' => 'Orders', 'route' => 'orders.index', 'icon' => 'shopping-cart'],
                ['label' => 'Shipping', 'route' => 'shipping.index', 'icon' => 'truck'],
                ['label' => 'Returns', 'route' => 'returns.index', 'icon' => 'undo'],
            ],
            'support' => [
                ['label' => 'Messages', 'route' => 'messages.index', 'icon' => 'envelope'],
                ['label' => 'Orders', 'route' => 'orders.index', 'icon' => 'shopping-cart'],
                ['label' => 'Returns', 'route' => 'returns.index', 'icon' => 'undo'],
            ],
            default => [
                ['label' => 'Dashboard', 'route' => 'dashboard', 'icon' => 'tachometer-alt'],
                ['label' => 'Profile', 'route' => 'profile.show', 'icon' => 'user'],
            ]
        };
    }

    /**
     * Activity Logging
     */
    public function logActivity(string $action, string $description, array $metadata = []): void
    {
        $this->activityLogs()->create([
            'organization_id' => $this->organization_id,
            'team_id' => $this->current_team_id,
            'action' => $action,
            'description' => $description,
            'metadata' => $metadata,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Team Leadership Methods
     */
    public function canManageTeam(Team $team): bool
    {
        // Team lead or organization owner
        return $team->team_lead_id === $this->id ||
               $this->hasPermission('teams.manage') ||
               $this->getPrimaryRole() === 'organization_owner';
    }

    public function canInviteToTeam(Team $team): bool
    {
        return $this->canManageTeam($team) ||
               $this->hasPermission('teams.invite') ||
               $this->isMemberOfTeam($team);
    }

    public function getTeamStats(): array
    {
        return [
            'teams_count' => $this->activeTeams()->count(),
            'teams_led' => $this->managedTeams()->count(),
            'teams_created' => $this->createdTeams()->count(),
            'invitations_sent' => $this->sentTeamInvitations()->count(),
        ];
    }

    /**
     * Scopes
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeInOrganization($query, $organizationId)
    {
        return $query->where('organization_id', $organizationId);
    }

    public function scopeInTeam($query, $teamId)
    {
        return $query->whereHas('userTeams', function ($q) use ($teamId) {
            $q->where('team_id', $teamId)->where('is_active', true);
        });
    }

    public function scopeWithRole($query, $roleSlug)
    {
        return $query->whereHas('roles', function ($q) use ($roleSlug) {
            $q->where('slug', $roleSlug);
        });
    }

    /**
     * Route notifications for SMS channel.
     */
    public function routeNotificationForSms($notification)
    {
        return $this->phone; // Uses your existing 'phone' column
    }

    /**
     * Route notifications for Slack channel (optional).
     */
    public function routeNotificationForSlack($notification)
    {
        // If you add slack_webhook_url column later, uncomment below
        // return $this->slack_webhook_url ?? config('services.slack.webhook_url');

        return config('services.slack.webhook_url');
    }

    public function hasRole($role, ?int $organizationId = null, ?int $teamId = null): bool
    {
        // Handle arrays - if user passes ['admin', 'manager'], check if user has ANY of those
        if (is_array($role)) {
            foreach ($role as $singleRole) {
                if ($this->hasRole($singleRole, $organizationId, $teamId)) {
                    return true;
                }
            }

            return false;
        }

        // Handle single string role
        $organizationId = $organizationId ?? $this->organization_id;
        $teamId = $teamId ?? $this->current_team_id;

        // Check for team-specific role first
        if ($teamId) {
            $hasRole = $this->roles()
                ->trustedSlug()
                ->where('slug', $role)
                ->wherePivot('organization_id', $organizationId)
                ->wherePivot('team_id', $teamId)
                ->exists();

            if ($hasRole) {
                return true;
            }
        }

        // Check for organization-wide role
        $hasRole = $this->roles()
            ->trustedSlug()
            ->where('slug', $role)
            ->wherePivot('organization_id', $organizationId)
            ->wherePivot('team_id', null)
            ->exists();

        if ($hasRole) {
            return true;
        }

        // Check primary role as fallback
        return $this->getPrimaryRole() === $role;
    }

    /**
     * Check if the user's password has expired or needs to be changed.
     */
    public function isPasswordExpired(): bool
    {
        return $this->password_change_required ?? false;
    }

    /**
     * Check if the user is a super admin (system-level admin).
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }
}
