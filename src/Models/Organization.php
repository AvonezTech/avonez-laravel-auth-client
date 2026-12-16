<?php

namespace AvonezAuthClient\Models;

use AvonezAuthClient\Enums\OrganizationStatus;
use AvonezAuthClient\Enums\OrganizationType;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

class Organization extends Model
{
    protected $fillable = [
        'avonez_id',
        'name',
        'slug',
        'type',
        'status',
        'email',
        'phone',
        'website',
        'metadata',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'type' => OrganizationType::class,
            'status' => OrganizationStatus::class,
            'metadata' => 'array',
        ];
    }

    // Relationships

    /**
     * @return HasMany<Branch, $this>
     */
    public function branches(): HasMany
    {
        return $this->hasMany(ConfiguredModels::branch());
    }

    /**
     * @return BelongsToMany<User, $this, OrganizationUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(ConfiguredModels::user(), 'organization_user', 'organization_id', 'user_id')
            ->using(ConfiguredModels::organizationUser())
            ->withPivot([
                'branch_id',
                'designation',
                'is_organization_admin',
            ]);
    }

    /**
     * @return HasMany<OrganizationUser, $this>
     */
    public function organizationUsers(): HasMany
    {
        return $this->hasMany(ConfiguredModels::organizationUser());
    }
}
