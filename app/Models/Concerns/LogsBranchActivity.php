<?php

namespace App\Models\Concerns;

use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

trait LogsBranchActivity
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(array_values(array_diff($this->getFillable(), ['branch_id'])))
            ->logOnlyDirty();
    }

    public function beforeActivityLogged(ActivityContract $activity, string $eventName): void
    {
        $activity->branch_id = $this->getAttribute('branch_id');
    }
}
