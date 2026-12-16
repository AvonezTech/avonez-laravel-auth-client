<?php

namespace AvonezAuthClient\Models\Traits;

use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Adds an `organization_id` relationship to a model in the host application.
 *
 * @phpstan-require-extends Model
 */
trait BelongsToOrganization
{
    public function initializeBelongsToOrganization(): void
    {
        $this->fillable[] = 'organization_id';
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(ConfiguredModels::organization(), 'organization_id');
    }
}
