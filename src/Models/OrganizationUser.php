<?php

namespace AvonezAuthClient\Models;

use AvonezAuthClient\Models\Traits\BelongsToBranch;
use AvonezAuthClient\Models\Traits\BelongsToOrganization;
use AvonezAuthClient\Models\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Concerns\HasTimestamps;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $id
 * @property int $organization_id
 * @property int|null $branch_id
 * @property int $user_id
 * @property string|null $designation
 * @property bool $is_organization_admin
 */
class OrganizationUser extends Pivot
{
    use BelongsToBranch;
    use BelongsToOrganization;
    use BelongsToUser;
    use HasTimestamps;

    public $incrementing = true;

    /**
     * The `organization_id`, `branch_id` and `user_id` columns are added by the
     * relationship traits above.
     *
     * @var list<string>
     */
    protected $fillable = [
        'designation',
        'is_organization_admin',
    ];

    protected function casts(): array
    {
        return [
            'is_organization_admin' => 'boolean',
        ];
    }
}
