<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesOrganization;
use App\Http\Controllers\Controller;
use App\Models\User\Role;
use App\Models\User\User;
use App\Models\User\UserActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    use ResolvesOrganization;

    private function organizationId(Request $request): int
    {
        return $this->resolveOrganizationId($request->user())
            ?? abort(response()->json([
                'success' => false,
                'message' => 'No organization associated with this account.',
            ], 422));
    }

    /**
     * The api.permission route middleware is soft (log-only) unless MOBILE_AUTHZ_ENFORCE is set, so every
     * state-changing action re-checks the permission here.
     */
    private function deny(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 403);
    }

    private function lastOwnerResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This is the last active organization owner; make another user an owner first.',
        ], 422);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'role' => 'nullable|string',
            'status' => 'nullable|string|in:active,inactive',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $user = $request->user();
        $organizationId = $this->resolveOrganizationId($user);

        $query = User::with(['roles', 'userTeams'])
            ->where('organization_id', $organizationId)
            ->orderBy('name');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('role')) {
            $query->whereHas('roles', fn ($q) => $q->where('slug', $request->role));
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->status === 'active');
        }

        $perPage = min($request->input('per_page', 20), 100);
        $users = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $users->map(fn ($u) => $this->formatUser($u)),
            'meta' => [
                'total' => $users->total(),
                'per_page' => $users->perPage(),
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'role_id' => 'nullable|exists:roles,id',
        ]);

        $user = $request->user();
        $organizationId = $this->organizationId($request);

        if (! $user->hasPermission('users.create')) {
            return $this->deny('You do not have permission to create users.');
        }

        // No handing out a role above your own, super_admin, or another organization's role
        if ($request->filled('role_id') && ! $user->canGrantRole(Role::findOrFail($request->role_id))) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot assign a role above your own or outside your organization.',
            ], 403);
        }

        try {
            $newUser = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'organization_id' => $organizationId,
            ]);

            if ($request->filled('role_id')) {
                $newUser->roles()->attach($request->role_id, [
                    'organization_id' => $organizationId,
                ]);

                audit_event(
                    'user.role.assigned',
                    "Assigned role {$request->role_id} to new user {$newUser->name}",
                    $newUser,
                    ['role_id' => (int) $request->role_id, 'source' => 'mobile'],
                    'warning',
                    'security',
                    $user,
                );
            }

            $newUser->load(['roles', 'userTeams']);

            return response()->json([
                'success' => true,
                'message' => 'User created',
                'data' => $this->formatUser($newUser),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();
        $organizationId = $this->organizationId($request);

        if ($user->organization_id !== $organizationId) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        $user->load(['roles', 'userTeams.team']);

        return response()->json([
            'success' => true,
            'data' => $this->formatUser($user),
        ]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $request->validate([
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|unique:users,email,'.$user->id,
            'is_active' => 'nullable|boolean',
            'role_id' => 'nullable|exists:roles,id',
        ]);

        $currentUser = $request->user();
        $organizationId = $this->organizationId($request);

        // super_admin works across organizations; everybody else stays inside their own
        if ($user->organization_id !== $organizationId && ! $currentUser->hasRole('super_admin')) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        $isSelf = $currentUser->id === $user->id;

        // Without users.edit a user may still change their own name and email, nothing else
        if (! $currentUser->hasPermission('users.edit')) {
            if (! $isSelf) {
                return $this->deny('You do not have permission to edit users.');
            }
            if ($request->hasAny(['is_active', 'role_id'])) {
                return $this->deny('You do not have permission to change your own status or role.');
            }
        }

        if (! $isSelf && ! $currentUser->canManageUser($user)) {
            return $this->deny('You cannot manage a user who outranks you.');
        }

        if ($isSelf && $request->has('is_active') && ! $request->boolean('is_active')) {
            return response()->json(['success' => false, 'message' => 'You cannot deactivate yourself.'], 422);
        }

        $roleChange = null;
        $newRole = null;
        if ($request->filled('role_id')) {
            $newRole = Role::findOrFail($request->role_id);
            $roleChange = ['from' => $user->getPrimaryRole(), 'to' => $newRole->slug, 'role_id' => $newRole->id];
            $unchanged = $user->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all() === [(int) $newRole->id];

            if (! $unchanged && ($error = $currentUser->roleChangeError($user, $newRole))) {
                return $this->deny($error);
            }
            if ($unchanged) {
                $roleChange = null;
            }
        }

        $deactivating = $request->has('is_active') && ! $request->boolean('is_active') && $user->is_active;

        try {
            $blocked = DB::transaction(function () use ($request, $user, $newRole, $roleChange, $deactivating) {
                // Re-checked under a lock so two owners cannot demote or deactivate each other concurrently
                $demoting = $roleChange && ! ($newRole->slug === 'organization_owner' && $newRole->organization_id === null);
                if (($deactivating || $demoting) && $user->isLastActiveOrganizationOwner(true)) {
                    return true;
                }

                $user->update($request->only(['name', 'email', 'is_active']));

                if ($roleChange) {
                    $user->replaceOrganizationRoles($newRole);
                }

                return false;
            });

            if ($blocked) {
                return $this->lastOwnerResponse();
            }

            if ($roleChange) {
                audit_event(
                    'user.role.assigned',
                    "Changed role of {$user->name} from ".($roleChange['from'] ?? 'none')." to {$roleChange['to']}",
                    $user,
                    ['previous_role' => $roleChange['from'], 'role' => $roleChange['to'], 'role_id' => $roleChange['role_id'], 'source' => 'mobile'],
                    'warning',
                    'security',
                    $currentUser,
                );
            }

            $user->load(['roles', 'userTeams']);

            return response()->json([
                'success' => true,
                'message' => 'User updated',
                'data' => $this->formatUser($user),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();
        $organizationId = $this->organizationId($request);

        if ($user->organization_id !== $organizationId && ! $currentUser->hasRole('super_admin')) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        if ($user->id === $currentUser->id) {
            return response()->json(['success' => false, 'message' => 'Cannot delete yourself'], 422);
        }

        if (! $currentUser->hasPermission('users.delete')) {
            return $this->deny('You do not have permission to delete users.');
        }

        if (! $currentUser->canManageUser($user)) {
            return $this->deny('You cannot delete a user who outranks you.');
        }

        try {
            $blocked = DB::transaction(function () use ($user) {
                if ($user->isLastActiveOrganizationOwner(true)) {
                    return true;
                }
                $user->delete();

                return false;
            });

            if ($blocked) {
                return $this->lastOwnerResponse();
            }

            audit_event(
                'user.deleted',
                "Deleted user {$user->name}",
                $user,
                ['target_user_id' => $user->id, 'source' => 'mobile'],
                'warning',
                'user',
                $currentUser,
            );

            return response()->json([
                'success' => true,
                'message' => 'User deleted',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function activity(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();
        $organizationId = $this->organizationId($request);

        if ($user->organization_id !== $organizationId) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        $logs = UserActivityLog::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $logs->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'properties' => $log->properties,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at->toIso8601String(),
            ]),
            'meta' => [
                'total' => $logs->total(),
                'per_page' => $logs->perPage(),
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    public function updateAvatar(Request $request, User $user): JsonResponse
    {
        $request->validate([
            'avatar' => 'required|image|max:2048',
        ]);

        $currentUser = $request->user();
        $organizationId = $this->organizationId($request);

        if ($user->organization_id !== $organizationId) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        if ($currentUser->id !== $user->id && (! $currentUser->hasPermission('users.edit') || ! $currentUser->canManageUser($user))) {
            return $this->deny('You cannot change the avatar of this user.');
        }

        try {
            $path = $request->file('avatar')->store('avatars', 'public');
            $user->update(['profile_photo_path' => $path]);

            return response()->json([
                'success' => true,
                'message' => 'Avatar updated',
                'data' => ['avatar_url' => asset('storage/'.$path)],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $request->validate([
            'preferences' => 'required|array',
        ]);

        try {
            $user = $request->user();
            $current = $user->preferences ?? [];
            $user->update([
                'preferences' => array_merge($current, $request->preferences),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Preferences updated',
                'data' => $user->preferences,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => $user->is_active ?? true,
            'profile_photo_url' => $user->profile_photo_url,
            'roles' => $user->relationLoaded('roles')
                ? $user->roles->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'slug' => $r->slug,
                ])->values()
                : [],
            'teams' => $user->relationLoaded('userTeams')
                ? $user->userTeams->map(fn ($t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                ])->values()
                : [],
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
