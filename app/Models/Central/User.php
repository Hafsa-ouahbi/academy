<?php

namespace App\Models\Central;

use App\Models\Central\Concerns\ReadOnlyModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use ReadOnlyModel;

    protected $connection = 'central';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
        'wakatime_api_key',
        'wakatime_access_token',
        'wakatime_refresh_token',
        'cin',
        'activation_token',
        'activation_token_expires_at',
        'certificate_share_token',
        'expo_push_token',
        'apns_voip_token',
    ];

    protected $appends = [
        'avatar',
    ];

    public function formation(): BelongsTo
    {
        return $this->belongsTo(Formation::class, 'formation_id');
    }

    public function coachedFormations(): HasMany
    {
        return $this->hasMany(Formation::class, 'user_id');
    }

    public function socialLinks(): HasMany
    {
        return $this->hasMany(UserSocialLink::class, 'user_id');
    }

    /**
     * Same rule as mylionsgeek: empty or 0 is active, anything else is suspended.
     */
    public function isSuspended(): bool
    {
        return (bool) $this->getAttribute('account_state');
    }

    /**
     * @return list<string>
     */
    public function roleNames(): array
    {
        $value = $this->getAttribute('role');

        if (is_array($value)) {
            $list = $value;
        } elseif (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $list = is_array($decoded) ? $decoded : array_map('trim', explode(',', $value));
        } else {
            $list = [];
        }

        $normalized = [];

        foreach ($list as $role) {
            $role = strtolower(trim((string) $role, " \t\n\r\0\x0B'\""));

            if ($role !== '') {
                $normalized[] = $role;
            }
        }

        return array_values(array_unique($normalized));
    }

    public function hasRole(string $role): bool
    {
        return $this->hasAnyRole([$role]);
    }

    /**
     * @param  list<string>  $roles
     */
    public function hasAnyRole(array $roles): bool
    {
        $wanted = array_map(
            fn ($role) => strtolower(trim((string) $role)),
            $roles,
        );

        return array_intersect($this->roleNames(), $wanted) !== [];
    }

    public function scopeWithRole(Builder $query, string $role): Builder
    {
        $role = strtolower($role);

        return $query->where(function (Builder $query) use ($role) {
            $query->where('role', $role)
                ->orWhere('role', 'like', '%"'.$role.'"%');
        });
    }

    public function getAvatarAttribute(): ?string
    {
        $image = $this->attributes['image'] ?? null;

        if (! is_string($image)) {
            return null;
        }

        $image = trim($image);

        if ($image === '' || strtolower($image) === 'null') {
            return null;
        }

        return $image;
    }

    protected function casts(): array
    {
        return [
            'role' => 'array',
        ];
    }
}
