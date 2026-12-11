<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ([
            'organizations.view',
            'organizations.manage',
            'branches.view',
            'branches.manage',
            'users.view',
            'users.manage',
            'roles.view',
            'roles.manage',
            'settings.view',
            'settings.manage',
            'activity-log.view',
            'rooms.view',
            'rooms.manage',
            'rates.view',
            'rates.manage',
            'reservations.view',
            'reservations.manage',
            'guests.view',
            'guests.manage',
            'companies.view',
            'companies.manage',
            'billing.view',
            'billing.manage',
            'night-audits.view',
            'night-audits.manage',
            'reports.operations',
            'reports.finance',
            'accounting.view',
            'accounting.manage',
            'accounting.approve',
            'accounting.close',
        ] as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }
    }
}
