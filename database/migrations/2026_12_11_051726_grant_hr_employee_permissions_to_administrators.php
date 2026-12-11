<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** @var list<string> */
    private array $permissions = [
        'hr.employees.view', 'hr.employees.manage', 'hr.attendance.view', 'hr.attendance.manage', 'hr.attendance.approve',
        'hr.payroll.view', 'hr.payroll.manage', 'hr.payroll.approve', 'hr.payroll.pay', 'hr.payroll.remit',
        'hr.advances.view', 'hr.advances.manage', 'hr.advances.approve',
        'hr.leave.view', 'hr.leave.manage', 'hr.leave.approve',
        'hr.employees.sensitive.view', 'hr.employees.sensitive.manage',
        'hr.bonuses.view', 'hr.bonuses.manage', 'hr.bonuses.approve',
        'hr.reports.view',
    ];

    public function up(): void
    {
        $permissions = collect($this->permissions)->map(fn (string $name): Permission => Permission::query()->firstOrCreate([
            'name' => $name, 'guard_name' => 'web',
        ]));
        $registrar = app(PermissionRegistrar::class);
        $previousBranchId = $registrar->getPermissionsTeamId();
        try {
            foreach (Role::query()->where('name', 'Administrator')->where('guard_name', 'web')->get() as $role) {
                $registrar->setPermissionsTeamId($role->branch_id);
                $role->givePermissionTo($permissions);
            }
        } finally {
            $registrar->setPermissionsTeamId($previousBranchId);
        }
        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissions = Permission::query()->where('guard_name', 'web')->whereIn('name', $this->permissions)->get();
        $registrar = app(PermissionRegistrar::class);
        $previousBranchId = $registrar->getPermissionsTeamId();
        try {
            foreach (Role::query()->where('name', 'Administrator')->where('guard_name', 'web')->get() as $role) {
                $registrar->setPermissionsTeamId($role->branch_id);
                $role->revokePermissionTo($permissions);
            }
        } finally {
            $registrar->setPermissionsTeamId($previousBranchId);
        }
        $permissions->each->delete();
        $registrar->forgetCachedPermissions();
    }
};
