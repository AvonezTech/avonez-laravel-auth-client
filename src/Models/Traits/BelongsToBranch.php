<?php

namespace AvonezAuthClient\Models\Traits;

use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Adds a `branch_id` relationship to a model in the host application.
 *
 * @phpstan-require-extends Model
 */
trait BelongsToBranch
{
    public function initializeBelongsToBranch(): void
    {
        $this->fillable[] = 'branch_id';
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ConfiguredModels::branch(), 'branch_id');
    }
}
