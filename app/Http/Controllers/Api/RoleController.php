<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesOrganization;
use App\Http\Controllers\Controller;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    use ResolvesOrganization;

    /**
     * The api.permission route middleware is soft (log-only) unless MOBILE_AUTHZ_ENFORCE is set, so every
     * state-changing action re-checks the permission here.
     */
    private function deny(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 403);
    }

    private function invalid(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }

    /**
     * Custom role names are slugified and User::hasRole()/getPrimaryRole() trust slugs, so a custom role named
     * "Admin" must be refused. Same rule as the web RoleManagementController.
     */
    private function nameReserved(string $name): bool
    {
        $reserved = Role::whereNull('organization_id')->pluck('slug')->all();

        return (bool) array_intersect([Str::slug($name), Str::slug($name, '_')], $reserved);
    }

    /**
     * Permissions the editor may not hand on. Additions only: permissions the role already carries may stay.
     * Editing a role the editor holds themself may not add anything at all (it would raise their own rights).
     */
    private function permissionError(User $editor, array $permissions, array $existing = [], ?Role $role = null): ?string
    {
        $added = array_values(array_diff($permissions, $existing));

        if ($added === []) {
            return null;
        }

        if ($editor->ungrantablePermissions($added) !== []) {
            return 'You cannot give a role permissions you do not hold yourself.';
        }

        if ($role && ! $editor->hasRole('super_admin') && $editor->roles()->where('roles.id', $role->id)->exists()) {
            return 'You cannot add permissions to a role you hold yourself.';
        }

        return null;
    }

    private function auditRole(string $action, string $description, Role $role, User $actor, array $metadata = []): void
    {
        audit_event(
            $action,
            $description,
            $role,
            array_merge(['role_id' => $role->id, 'source' => 'mobile'], $metadata),
            'warning',
            'security',
            $actor,
        );
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizationId = $this->resolveOrganizationId($user);

        $roles = Role::where(function ($q) use ($organizationId) {
            $q->where('organization_id', $organizationId)
                ->orWhere('is_system', true);
        })
            ->orderBy('level')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $roles->map(fn ($r) => $this->formatRole($r)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
            'color' => 'nullable|string|max:7',
        ]);

        $user = $request->user();
        $organizationId = $this->resolveOrganizationId($user);

        if (! $user->hasPermission('roles.create')) {
            return $this->deny('You do not have permission to create roles.');
        }
        if ($this->nameReserved($request->name)) {
            return $this->invalid('This name is reserved for a system role. Please choose another.');
        }
        if ($error = $this->permissionError($user, $request->permissions ?? [])) {
            return $this->invalid($error);
        }

        try {
            // level is never taken from input: the column default applies, always far below the owner role
            $role = Role::create([
                'name' => $request->name,
                'description' => $request->description,
                'permissions' => $request->permissions ?? [],
                'organization_id' => $organizationId,
                'is_system' => false,
                'is_active' => true,
                'color' => $request->color,
            ]);
            $role->refresh();

            $this->auditRole('role.created', "Created role: {$role->name}", $role, $user, [
                'permissions' => $role->permissions,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Role created',
                'data' => $this->formatRole($role),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function show(Request $request, Role $role): JsonResponse
    {
        $user = $request->user();
        $organizationId = $this->resolveOrganizationId($user);

        if (! $role->is_system && $role->organization_id !== $organizationId) {
            return response()->json(['success' => false, 'message' => 'Role not found'], 404);
        }

        $role->loadCount('users');

        return response()->json([
            'success' => true,
            'data' => array_merge($this->formatRole($role), [
                'users_count' => $role->users_count,
            ]),
        ]);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('roles.edit')) {
            return $this->deny('You do not have permission to edit roles.');
        }

        if ($role->is_system) {
            return response()->json(['success' => false, 'message' => 'Cannot edit system roles'], 422);
        }

        $request->validate([
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
            'color' => 'nullable|string|max:7',
            'is_active' => 'nullable|boolean',
        ]);

        $organizationId = $this->resolveOrganizationId($user);

        if ($role->organization_id === null || (int) $role->organization_id !== (int) $organizationId) {
            return response()->json(['success' => false, 'message' => 'Role not found'], 404);
        }

        if (! $user->can('edit-role', $role)) {
            return $this->deny('You cannot edit this role.');
        }
        if ($request->filled('name') && $this->nameReserved($request->name)) {
            return $this->invalid('This name is reserved for a system role. Please choose another.');
        }
        if ($request->has('permissions') && ($error = $this->permissionError($user, $request->permissions ?? [], $role->permissions ?? [], $role))) {
            return $this->invalid($error);
        }

        try {
            $before = $role->permissions ?? [];
            // level is never taken from input
            $role->update($request->only(['name', 'description', 'permissions', 'color', 'is_active']));

            $this->auditRole('role.updated', "Updated role: {$role->name}", $role, $user, [
                'added_permissions' => array_values(array_diff($role->permissions ?? [], $before)),
                'removed_permissions' => array_values(array_diff($before, $role->permissions ?? [])),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Role updated',
                'data' => $this->formatRole($role),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, Role $role): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('roles.delete')) {
            return $this->deny('You do not have permission to delete roles.');
        }

        if ($role->is_system) {
            return response()->json(['success' => false, 'message' => 'Cannot delete system roles'], 422);
        }

        $organizationId = $this->resolveOrganizationId($user);

        if ($role->organization_id === null || (int) $role->organization_id !== (int) $organizationId) {
            return response()->json(['success' => false, 'message' => 'Role not found'], 404);
        }

        if (! $user->can('delete-role', $role)) {
            return $this->deny('You cannot delete this role.');
        }
        if ($role->is_default) {
            return $this->invalid('Cannot delete default role.');
        }
        if ($role->users()->exists()) {
            return $this->invalid('Cannot delete a role that is assigned to users.');
        }

        try {
            $role->delete();
            $this->auditRole('role.deleted', "Deleted role: {$role->name}", $role, $user);

            return response()->json([
                'success' => true,
                'message' => 'Role deleted',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function availablePermissions(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'inventory' => ['inventory.view', 'inventory.create', 'inventory.edit', 'inventory.delete'],
                'orders' => ['orders.view', 'orders.create', 'orders.edit', 'orders.delete'],
                'fulfillment' => ['fulfillment.view', 'fulfillment.pick', 'fulfillment.pack', 'fulfillment.ship'],
                'analytics' => ['analytics.view', 'analytics.export'],
                'users' => ['users.view', 'users.create', 'users.edit', 'users.delete'],
                'teams' => ['teams.view', 'teams.create', 'teams.edit', 'teams.delete'],
                'settings' => ['settings.view', 'settings.edit'],
                'marketplace' => ['marketplace.view', 'marketplace.sync', 'marketplace.configure'],
            ],
        ]);
    }

    public function updatePermissions(Request $request, Role $role): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('roles.manage_permissions')) {
            return $this->deny('You do not have permission to manage role permissions.');
        }

        if ($role->is_system) {
            return response()->json(['success' => false, 'message' => 'Cannot modify system role permissions'], 422);
        }

        $request->validate([
            'permissions' => 'required|array',
            'permissions.*' => 'string',
        ]);

        $organizationId = $this->resolveOrganizationId($user);

        if ($role->organization_id === null || (int) $role->organization_id !== (int) $organizationId) {
            return response()->json(['success' => false, 'message' => 'Role not found'], 404);
        }

        if (! $user->can('manage-permissions', $role)) {
            return $this->deny('You cannot manage the permissions of this role.');
        }
        if ($error = $this->permissionError($user, $request->permissions, $role->permissions ?? [], $role)) {
            return $this->invalid($error);
        }

        try {
            $before = $role->permissions ?? [];
            $role->update(['permissions' => array_values(array_unique($request->permissions))]);

            $this->auditRole('role.permissions_updated', "Updated permissions for role: {$role->name}", $role, $user, [
                'added_permissions' => array_values(array_diff($role->permissions ?? [], $before)),
                'removed_permissions' => array_values(array_diff($before, $role->permissions ?? [])),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Permissions updated',
                'data' => $this->formatRole($role),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function formatRole(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'permissions' => $role->permissions ?? [],
            'is_system' => $role->is_system,
            'is_active' => $role->is_active,
            'is_default' => $role->is_default,
            'color' => $role->color,
            'level' => $role->level,
            'created_at' => $role->created_at?->toIso8601String(),
        ];
    }
}
