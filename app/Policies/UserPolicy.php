<?php

namespace App\Policies;

use App\Models\User;
use App\Services\HierarchyService;

class UserPolicy
{
    public function __construct(private HierarchyService $hierarchy)
    {
    }

    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasPermission('users.manage');
    }

    public function view(User $user, User $target): bool
    {
        return $user->isActive()
            && ($user->hasPermission('users.manage') || $this->hierarchy->canViewUser($user, $target));
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasPermission('users.manage');
    }

    public function update(User $user, User $target): bool
    {
        return $this->create($user);
    }

    public function resetPassword(User $user, User $target): bool
    {
        return $this->create($user);
    }

    public function disable(User $user, User $target): bool
    {
        return $this->create($user) && $user->id !== $target->id;
    }

    public function manageSchedule(User $user, User $target): bool
    {
        return $user->isActive() && $user->hasPermission('schedules.manage');
    }
}