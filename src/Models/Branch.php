<?php

namespace AvonezAuthClient\Models;

use AvonezAuthClient\Enums\OrganizationStatus;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Override;

/**
 * @property int $id
 * @property int|null $avonez_id
 * @property int $organization_id
 * @property string $name
 * @property string $slug
 * @property string|null $address
 * @property OrganizationStatus|null $status
 * @property string|null $email
 * @property string|null $phone
 * @property array<string, mixed>|null $metadata
 */
class Branch extends Model
{
    protected $fillable = [
        'avonez_id',
        'organization_id',
        'name',
        'slug',
        'address',
        'status',
        'email',
        'phone',
        'metadata',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => OrganizationStatus::class,
            'metadata' => 'array',
        ];
    }

    #[Override]
    protected static function booted(): void
    {
        static::creating(function (self $branch): void {
            if (! $branch->slug) {
                $branch->slug = static::createSlug($branch->name);
            }

            if (! $branch->metadata) {
                $branch->metadata = [];
            }
        });
    }

    public static function createSlug(string $name): string
    {
        return Str::slug($name).'-'.Str::random(10);
    }

    // Relationships

    /**
     * @return BelongsToMany<User, $this, OrganizationUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(ConfiguredModels::user(), 'organization_user', 'branch_id', 'user_id')
            ->using(ConfiguredModels::organizationUser())
            ->withPivot([
                'organization_id',
                'designation',
            ])
            ->withTimestamps();
    }

    /**
     * @return HasMany<OrganizationUser, $this>
     */
    public function branchUsers(): HasMany
    {
        return $this->hasMany(ConfiguredModels::organizationUser(), 'branch_id');
    }
}
