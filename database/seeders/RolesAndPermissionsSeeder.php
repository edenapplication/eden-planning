<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'users.manage' => 'Gérer les comptes utilisateurs',
            'schedules.manage' => 'Gérer les horaires, congés et absences',
            'holidays.manage' => 'Gérer les jours fériés',
            'settings.manage' => 'Gérer les paramètres de l\'application',
            'audit.view' => 'Consulter le journal d\'audit',
            'events.create' => 'Créer des événements',
        ];

        foreach ($permissions as $name => $label) {
            Permission::updateOrCreate(['name' => $name], ['label' => $label]);
        }

        $roles = [
            'ceo' => ['Direction générale', ['events.create', 'audit.view']],
            'admin' => ['Administrateur', ['users.manage', 'schedules.manage', 'holidays.manage', 'settings.manage', 'audit.view']],
            'event_delegate' => ['Délégué événements', ['events.create']],
            'employee' => ['Collaborateur', []],
        ];

        foreach ($roles as $name => [$label, $permissionNames]) {
            $role = Role::updateOrCreate(['name' => $name], ['label' => $label]);
            $role->permissions()->sync(
                Permission::whereIn('name', $permissionNames)->pluck('id')
            );
        }
    }
}