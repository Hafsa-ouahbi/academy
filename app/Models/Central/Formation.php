<?php

namespace App\Models\Central;

use App\Models\Central\Concerns\ReadOnlyModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Formation extends Model
{
    use ReadOnlyModel;

    protected $connection = 'central';

    protected $table = 'formations';

    protected $appends = [
        'type',
        'class',
    ];

    public function coach(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function students(): HasMany
    {
        return $this->hasMany(User::class, 'formation_id')->withRole('student');
    }

    public function getTypeAttribute(): ?string
    {
        $category = $this->attributes['category'] ?? null;

        if (! is_string($category)) {
            return null;
        }

        $category = trim($category);

        return $category === '' || strtolower($category) === 'null' ? null : $category;
    }

    public function getClassAttribute(): ?string
    {
        if (preg_match('/(\d+)$/', trim((string) ($this->attributes['name'] ?? '')), $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public static function cachedList()
    {
        try {
            $rows = Cache::remember('central.formations.rows', now()->addMinutes(5), function () {
                return static::query()
                    ->orderBy('promo')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (self $formation): array => $formation->getAttributes())
                    ->values()
                    ->all();
            });

            if (! is_array($rows)) {
                Cache::forget('central.formations.rows');

                return new \Illuminate\Database\Eloquent\Collection();
            }

            return static::hydrate($rows);
        } catch (\Throwable $exception) {
            report($exception);

            return new \Illuminate\Database\Eloquent\Collection();
        }
    }
}
