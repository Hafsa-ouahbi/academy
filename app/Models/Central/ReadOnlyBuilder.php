<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

class ReadOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function delete()
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function insert(array $values)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function insertOrIgnore(array $values)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function insertGetId(array $values, $sequence = null)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function insertUsing(array $columns, $query)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('The central connection is read-only.');
    }

    public function truncate()
    {
        throw new LogicException('The central connection is read-only.');
    }
}
