<?php

namespace AvonezAuthClient\Models;

use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $avonez_id
 * @property string|null $name
 * @property string $mobile_number
 * @property string|null $email
 * @property bool $mobile_number_verified
 * @property bool $email_verified
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $token_expires_at
 * @property array<string, mixed>|null $meta
 */
class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'avonez_id',
        'name',
        'mobile_number',
        'email',
        'mobile_number_verified',
        'email_verified',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'meta',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mobile_number_verified' => 'boolean',
            'email_verified' => 'boolean',
            'token_expires_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if (is_null($user->meta)) {
                $user->meta = [];
            }
        });
    }

    /**
     * Whether the stored access token is at or near the end of its life.
     *
     * Avonez access tokens last a year, so this is rarely true -- but a token
     * that outlives its grace window has to be refreshed before it is used, or
     * the next API call fails for a reason that looks nothing like expiry.
     */
    public function avonezTokenExpiringWithin(int $seconds = 60): bool
    {
        if ($this->token_expires_at === null) {
            return false;
        }

        return $this->token_expires_at->subSeconds($seconds)->isPast();
    }

    /**
     * Discard the Avonez tokens held for this account.
     *
     * Called when Avonez says the account may no longer use this client. The
     * tokens are not merely unusable, they must not be presented again: the
     * refresh token is refused too, so keeping either only invites a retry.
     */
    public function clearAvonezTokens(): void
    {
        $this->forceFill([
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
        ])->save();
    }

    // Relationships

    /**
     * @return BelongsToMany<Organization, $this, OrganizationUser>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(ConfiguredModels::organization(), 'organization_user', 'user_id', 'organization_id')
            ->using(ConfiguredModels::organizationUser())
            ->withPivot([
                'branch_id',
                'designation',
                'is_organization_admin',
            ]);
    }

    /**
     * @return BelongsToMany<Branch, $this, OrganizationUser>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(ConfiguredModels::branch(), 'organization_user', 'user_id', 'branch_id')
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
    public function organizationUsers(): HasMany
    {
        return $this->hasMany(ConfiguredModels::organizationUser());
    }

    /**
     * @return HasMany<OrganizationUser, $this>
     */
    public function branchUsers(): HasMany
    {
        return $this->hasMany(ConfiguredModels::organizationUser(), 'branch_id');
    }
}
