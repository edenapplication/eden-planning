<?php

namespace App\Http\Controllers\Api;

use App\Models\Setting;
use App\Models\User;
use App\Services\HierarchyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DirectoryController extends ApiController
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('service');

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->full_name,
            'login' => $user->login,
            'job_title' => $user->job_title,
            'service' => $user->service?->name,
            'hierarchy_level' => $user->hierarchy_level,
            'color' => $user->color,
            'permissions' => $user->permissionNames(),
            'must_change_password' => $user->must_change_password,
            'timezone' => config('app.display_timezone'),
            'voice' => [
                'max_seconds' => (int) Setting::get('voice_max_seconds', 60),
                'languages' => Setting::get('voice_languages', ['fr', 'en']),
            ],
        ]]);
    }

    /** usage : assign (attribuables), share (tous les comptes actifs sauf soi), view (consultables). */
    public function users(Request $request, HierarchyService $hierarchy): JsonResponse
    {
        $data = $request->validate([
            'usage' => ['nullable', 'in:assign,share,view'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $request->user();

        $query = match ($data['usage'] ?? 'assign') {
            'share' => User::active()->where('id', '!=', $user->id),
            'view' => $hierarchy->visibleUsers($user)->active(),
            default => $hierarchy->assignableUsers($user),
        };

        if (! empty($data['q'])) {
            $like = '%' . addcslashes($data['q'], '%_\\') . '%';
            $query->where(fn ($w) => $w->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('login', 'like', $like));
        }

        $users = $query->with('service')->orderBy('last_name')->orderBy('first_name')->limit(100)->get();

        return response()->json(['data' => $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->full_name,
            'job_title' => $u->job_title,
            'service' => $u->service?->name,
            'hierarchy_level' => $u->hierarchy_level,
            'color' => $u->color,
        ])->all()]);
    }
}