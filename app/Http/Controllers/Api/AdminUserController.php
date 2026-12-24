<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\PushSubscription;
use App\Models\Role;
use App\Models\Service;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUserController extends ApiController
{
    /** Droits d'administration : on ne peut en attribuer ou retirer que si on les possède soi-même. */
    private const ADMIN_PERMISSIONS = ['users.manage', 'schedules.manage', 'holidays.manage', 'settings.manage', 'audit.view'];

    /** Niveau protégé : seuls les comptes de ce niveau peuvent modifier ces comptes. */
    private const PROTECTED_LEVEL = 0;

    public function __construct(private AuditService $audit)
    {
    }

    public function references(): JsonResponse
    {
        return response()->json(['data' => [
            'services' => Service::orderBy('name')->get(['id', 'name', 'code']),
            'schedules' => WorkSchedule::orderBy('name')->get(['id', 'name']),
            'roles' => Role::orderBy('id')->get(['id', 'name', 'label']),
            'users' => User::active()->orderBy('last_name')->orderBy('first_name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'hierarchy_level' => $u->hierarchy_level])
                ->values(),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,all'],
        ]);

        $query = User::with(['service', 'manager', 'workSchedule', 'roles'])->orderBy('last_name')->orderBy('first_name');

        match ($data['status'] ?? 'active') {
            'active' => $query->where('status', UserStatus::Active->value),
            'inactive' => $query->where('status', '!=', UserStatus::Active->value),
            default => null,
        };

        if (! empty($data['q'])) {
            $like = '%' . addcslashes($data['q'], '%_\\') . '%';
            $query->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('login', 'like', $like));
        }

        return response()->json(['data' => $query->limit(300)->get()->map(fn (User $u) => $this->row($u))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->normalizeLogin($request);
        $data = $request->validate($this->rules(null));

        $level = (int) $data['hierarchy_level'];
        $roleIds = $this->roleIdsOrDefault($data['role_ids'] ?? null, []);

        $this->assertLevelAllowed($actor, $level);
        $this->assertRolesAllowed($actor, [], $roleIds);

        $password = $this->temporaryPassword();

        $user = DB::transaction(function () use ($data, $level, $roleIds, $password) {
            $user = User::create([
                'first_name' => trim($data['first_name']),
                'last_name' => trim($data['last_name']),
                'login' => $data['login'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'service_id' => $data['service_id'] ?? null,
                'job_title' => $data['job_title'] ?? null,
                'hierarchy_level' => $level,
                'manager_id' => $data['manager_id'] ?? null,
                'work_schedule_id' => $data['work_schedule_id'] ?? null,
                'color' => $data['color'] ?? '#64748B',
                'status' => UserStatus::Active->value,
                'password' => $password,
                'must_change_password' => true,
            ]);

            $user->roles()->sync($roleIds);

            return $user;
        });

        $this->audit->log('admin.user_created', $user, ['login' => $user->login, 'level' => $level]);

        return response()->json(['data' => ['user' => $this->row($user->fresh()), 'temporary_password' => $password]], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::with('roles')->findOrFail($id);
        $this->normalizeLogin($request);
        $data = $request->validate($this->rules($target->id));

        $newLevel = (int) $data['hierarchy_level'];
        $currentRoles = $this->ids($target->roles->pluck('id')->all());
        $newRoles = $this->roleIdsOrDefault($data['role_ids'] ?? null, $currentRoles);

        $levelChanged = $newLevel !== $target->hierarchy_level;
        $rolesChanged = $newRoles !== $currentRoles;

        if ($levelChanged || $rolesChanged) {
            $this->assertCanManage($actor, $target);

            if ($target->id === $actor->id) {
                throw BusinessRuleException::make('forbidden', 'Vous ne pouvez pas modifier votre propre niveau ni vos propres rôles.', [], 403);
            }
        }

        if ($levelChanged) {
            $this->assertLevelAllowed($actor, $newLevel);
        }
        if ($rolesChanged) {
            $this->assertRolesAllowed($actor, $currentRoles, $newRoles);
        }

        $this->assertManager($target->id, $data['manager_id'] ?? null);

        $attributes = Arr::only($data, [
            'first_name', 'last_name', 'login', 'email', 'phone', 'service_id', 'job_title',
            'hierarchy_level', 'manager_id', 'work_schedule_id', 'color',
        ]);

        if (empty($attributes['color'])) {
            unset($attributes['color']);
        }

        DB::transaction(function () use ($target, $attributes, $rolesChanged, $newRoles) {
            $target->update($attributes);

            if ($rolesChanged) {
                $target->roles()->sync($newRoles);
            }

            $this->assertAdminRemains();
        });

        $this->audit->log('admin.user_updated', $target, [
            'fields' => array_keys($attributes),
            'level_changed' => $levelChanged,
            'roles_changed' => $rolesChanged,
        ]);

        return response()->json(['data' => $this->row($target->fresh())]);
    }

    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::findOrFail($id);

        if ($target->id === $actor->id) {
            throw BusinessRuleException::make('forbidden', 'Pour changer votre mot de passe, utilisez « Changer le mot de passe ».', [], 403);
        }

        $this->assertCanManage($actor, $target);

        $password = $this->temporaryPassword();

        $target->forceFill([
            'password' => $password,
            'must_change_password' => true,
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ])->save();

        $this->closeSessions($target);
        $this->audit->log('admin.password_reset', $target);

        return response()->json(['data' => ['temporary_password' => $password]]);
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'suspended', 'disabled'])]]);
        $target = User::findOrFail($id);

        if ($target->id === $actor->id) {
            throw BusinessRuleException::make('forbidden', 'Vous ne pouvez pas modifier votre propre statut.', [], 403);
        }

        $this->assertCanManage($actor, $target);

        $active = $data['status'] === 'active';

        DB::transaction(function () use ($target, $data, $active) {
            $target->forceFill([
                'status' => $data['status'],
                'deactivated_at' => $active ? null : now(),
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();

            $this->assertAdminRemains();
        });

        if (! $active) {
            $this->closeSessions($target);
            PushSubscription::where('user_id', $target->id)->delete();
        }

        $this->audit->log('admin.user_status', $target, ['status' => $data['status']]);

        $open = ['completed', 'cancelled', 'rejected', 'expired'];

        return response()->json(['data' => [
            'user' => $this->row($target->fresh()),
            'open_tasks' => $active ? null : [
                'assigned' => Task::where('assignee_id', $target->id)->whereNotIn('status', $open)->count(),
                'requested' => Task::where('requester_id', $target->id)->where('assignee_id', '!=', $target->id)->whereNotIn('status', $open)->count(),
                'to_evaluate' => Task::where('requester_id', $target->id)->where('assignee_id', '!=', $target->id)
                    ->where('status', 'completed')->whereDoesntHave('evaluation')->count(),
            ],
        ]]);
    }

    public function storeService(Request $request): JsonResponse
    {
        $this->normalizeCode($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('services', 'name')],
            'code' => ['nullable', 'string', 'max:20', Rule::unique('services', 'code')],
        ]);

        $service = Service::create(['name' => trim($data['name']), 'code' => $data['code'] ?? null]);
        $this->audit->log('admin.service_created', $service, ['name' => $service->name]);

        return response()->json(['data' => $service->only(['id', 'name', 'code'])], 201);
    }

    public function updateService(Request $request, int $id): JsonResponse
    {
        $service = Service::findOrFail($id);
        $this->normalizeCode($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('services', 'name')->ignore($service->id)],
            'code' => ['nullable', 'string', 'max:20', Rule::unique('services', 'code')->ignore($service->id)],
        ]);

        $service->update(['name' => trim($data['name']), 'code' => $data['code'] ?? null]);
        $this->audit->log('admin.service_updated', $service, ['name' => $service->name]);

        return response()->json(['data' => $service->only(['id', 'name', 'code'])]);
    }

    // ---------------------------------------------------------------- Règles

    private function rules(?int $ignoreId): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'login' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'login')->ignore($ignoreId)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($ignoreId)],
            'phone' => ['nullable', 'string', 'max:30'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'job_title' => ['nullable', 'string', 'max:150'],
            'hierarchy_level' => ['required', 'integer', 'between:0,20'],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'work_schedule_id' => ['nullable', 'integer', 'exists:work_schedules,id'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ];
    }

    private function assertCanManage(User $actor, User $target): void
    {
        if ($target->hierarchy_level === self::PROTECTED_LEVEL && $actor->hierarchy_level !== self::PROTECTED_LEVEL) {
            throw BusinessRuleException::make('forbidden', 'Ce compte de direction ne peut être modifié que par un compte de même niveau.', [], 403);
        }
    }

    private function assertLevelAllowed(User $actor, int $level): void
    {
        if ($level === self::PROTECTED_LEVEL && $actor->hierarchy_level !== self::PROTECTED_LEVEL) {
            throw BusinessRuleException::make('forbidden', 'Seul un compte de direction peut attribuer le niveau 0.', [], 403);
        }
    }

    /** @param array<int, int> $current  @param array<int, int> $new */
    private function assertRolesAllowed(User $actor, array $current, array $new): void
    {
        $changed = array_values(array_unique(array_merge(array_diff($new, $current), array_diff($current, $new))));

        if ($changed === []) {
            return;
        }

        $mine = $actor->permissionNames();

        foreach (Role::with('permissions')->whereIn('id', $changed)->get() as $role) {
            $needed = $role->permissions->pluck('name')->intersect(self::ADMIN_PERMISSIONS);

            if ($needed->diff($mine)->isNotEmpty()) {
                throw BusinessRuleException::make(
                    'forbidden',
                    "Vous ne pouvez pas attribuer ou retirer le rôle « {$role->label} » : il contient des droits que vous n'avez pas.",
                    [],
                    403,
                );
            }
        }
    }

    private function assertManager(?int $userId, mixed $managerId): void
    {
        if (! $managerId) {
            return;
        }

        $cursor = User::find((int) $managerId);
        $seen = [];

        while ($cursor) {
            if ($userId !== null && $cursor->id === $userId) {
                throw ValidationException::withMessages(['manager_id' => 'Ce responsable créerait une boucle hiérarchique.']);
            }

            if (in_array($cursor->id, $seen, true)) {
                break;
            }

            $seen[] = $cursor->id;
            $cursor = $cursor->manager_id ? User::find($cursor->manager_id) : null;
        }
    }

    /** À appeler dans une transaction : l'exception annule la modification. */
    private function assertAdminRemains(): void
    {
        $exists = User::active()
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', 'users.manage'))
            ->exists();

        if (! $exists) {
            throw BusinessRuleException::make('last_admin', 'Il doit rester au moins un compte actif avec le droit de gérer les utilisateurs.', [], 409);
        }
    }

    // ---------------------------------------------------------------- Utilitaires

    private function normalizeLogin(Request $request): void
    {
        $request->merge(['login' => mb_strtolower(trim((string) $request->input('login', '')))]);
    }

    private function normalizeCode(Request $request): void
    {
        $code = trim((string) $request->input('code', ''));
        $request->merge(['code' => $code === '' ? null : mb_strtoupper($code)]);
    }

    /** @param array<int, mixed> $ids @return array<int, int> */
    private function ids(array $ids): array
    {
        return collect($ids)->map(fn ($i) => (int) $i)->unique()->sort()->values()->all();
    }

    /** @param array<int, int> $fallback */
    private function roleIdsOrDefault(?array $ids, array $fallback): array
    {
        if ($ids === null) {
            return $fallback;
        }

        $ids = $this->ids($ids);

        if ($ids === []) {
            $employee = Role::where('name', 'employee')->value('id');

            return $employee ? [(int) $employee] : [];
        }

        return $ids;
    }

    private function closeSessions(User $user): void
    {
        try {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        } catch (\Throwable) {
            // pilote de session différent : sans gravité
        }
    }

    /** 12 caractères sans signes ambigus (O/0, l/1), tirés avec un générateur sûr. */
    private function temporaryPassword(): string
    {
        $pick = fn (string $set, int $count) => array_map(fn () => $set[random_int(0, strlen($set) - 1)], range(1, $count));

        $chars = array_merge(
            $pick('ABCDEFGHJKLMNPQRSTUVWXYZ', 3),
            $pick('abcdefghijkmnpqrstuvwxyz', 6),
            $pick('23456789', 3),
        );

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function row(User $u): array
    {
        $u->loadMissing(['service', 'manager', 'workSchedule', 'roles']);

        return [
            'id' => $u->id,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'name' => $u->full_name,
            'login' => $u->login,
            'email' => $u->email,
            'phone' => $u->phone,
            'job_title' => $u->job_title,
            'hierarchy_level' => $u->hierarchy_level,
            'color' => $u->color,
            'status' => ['value' => $u->status->value, 'label' => $u->status->label()],
            'locked' => $u->isLocked(),
            'must_change_password' => (bool) $u->must_change_password,
            'last_login_at' => $this->presenter()->iso($u->last_login_at),
            'service' => $u->service ? ['id' => $u->service->id, 'name' => $u->service->name] : null,
            'manager' => $u->manager ? ['id' => $u->manager->id, 'name' => $u->manager->full_name] : null,
            'work_schedule' => $u->workSchedule ? ['id' => $u->workSchedule->id, 'name' => $u->workSchedule->name] : null,
            'role_ids' => $u->roles->pluck('id')->all(),
            'role_labels' => $u->roles->pluck('label')->all(),
        ];
    }
}