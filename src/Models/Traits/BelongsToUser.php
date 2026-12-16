<?php

namespace AvonezAuthClient\Models\Traits;

use AvonezAuthClient\Models\User;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Adds a `user_id` relationship to a model in the host application.
 *
 * @phpstan-require-extends Model
 */
trait BelongsToUser
{
    public function initializeBelongsToUser(): void
    {
        $this->fillable[] = 'user_id';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(ConfiguredModels::user(), 'user_id');
    }
}
