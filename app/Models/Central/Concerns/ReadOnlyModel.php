<?php

namespace App\Models\Central\Concerns;

use App\Models\Central\ReadOnlyBuilder;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

trait ReadOnlyModel
{
    public static function bootReadOnlyModel(): void
    {
        $reject = function (): void {
            throw new LogicException('The central connection is read-only.');
        };

        static::creating($reject);
        static::updating($reject);
        static::saving($reject);
        static::deleting($reject);
    }

    public function newEloquentBuilder($query): Builder
    {
        return new ReadOnlyBuilder($query);
    }

    public function getRememberToken()
    {
        return null;
    }

    public function setRememberToken($value)
    {
        // The session guard must not write remember tokens onto the central database.
    }

    public function getRememberTokenName()
    {
        return 'remember_token';
    }
}
