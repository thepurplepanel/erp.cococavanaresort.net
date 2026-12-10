<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $permissions = [
        'billing.view',
        'billing.manage',
        'night-audits.view',
        'night-audits.manage',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permissions = collect($this->permissions)
            ->map(fn (string $name): Permission => Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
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

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', $this->permissions)
            ->get();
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
