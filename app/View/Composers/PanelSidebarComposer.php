<?php

namespace App\View\Composers;

use App\Models\User;
use Illuminate\View\View;

class PanelSidebarComposer
{
    public function compose(View $view): void
    {
        $user = auth()->user();
        $availableBranches = $user instanceof User
            ? $user->branches()
                ->where('branches.is_active', true)
                ->orderBy('branches.name')
                ->get(['branches.id', 'branches.name', 'branches.code'])
            : collect();

        $view->with([
            'availableBranches' => $availableBranches,
            'currentBranch' => $user instanceof User
                ? $availableBranches->firstWhere('id', $user->current_branch_id)
                : null,
        ]);
    }
}
