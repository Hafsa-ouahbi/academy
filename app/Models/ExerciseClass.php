<?php

namespace App\Models;

use App\Models\Central\Formation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['exercise_id', 'classes_id'])]
class ExerciseClass extends Model
{
    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function formation(): BelongsTo
    {
        return $this->belongsTo(Formation::class, 'classes_id');
    }
}
