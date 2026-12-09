<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Single enforcement point for staff branch isolation. Every tenant model that
 * carries `branch_id` uses this trait: when the signed-in user is staff, all
 * reads are filtered to their branch and every new row defaults to it. Owners
 * are untouched (the scope is a no-op for them), so reports and cross-branch
 * management keep working exactly as before.
 */
trait BranchScoped
{
    protected static function bootBranchScoped(): void
    {
        static::addGlobalScope('staff_branch', function (Builder $builder) {
            $user = auth()->user();

            if ($user && $user->isStaff() && $user->branch_id) {
                $builder->where($builder->getModel()->getTable().'.branch_id', $user->branch_id);
            }
        });

        static::creating(function ($model) {
            $user = auth()->user();

            // Staff rows always land on their own branch, whatever the payload
            // says. This closes the "pass another branch_id" hole centrally.
            if ($user && $user->isStaff() && $user->branch_id) {
                $model->branch_id = $user->branch_id;
            }
        });
    }
}
