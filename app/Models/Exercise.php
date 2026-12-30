<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['topic_id', 'title', 'description', 'difficulty', 'xp_reward', 'order_index', 'correction_engine', 'correction_rules', 'github_repo_url', 'github_runner_ref',  'github_workflow',  'github_test_suite',  'github_branch_prefix', 'exercise_type', 'status', 'passing_score', 'published_at'  ])]

class Exercise extends Model
{
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(ExerciseSubmission::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExerciseAttempt::class);
    }

    public function promotions(): BelongsToMany
    {
        return $this->belongsToMany(Promotion::class, 'exercise_promotion')
            ->withTimestamps();
    }

    /**
     * Classes live in the central database, so only their ids are stored here.
     */
    public function classTargets(): HasMany
    {
        return $this->hasMany(ExerciseClass::class);
    }

    /**
     * @param  array<int, int|string>  $classIds
     */
    public function syncClasses(array $classIds): void
    {
        $classIds = array_unique(array_map('intval', $classIds));

        $this->classTargets()->whereNotIn('classes_id', $classIds)->delete();

        foreach ($classIds as $classId) {
            $this->classTargets()->firstOrCreate(['classes_id' => $classId]);
        }
    }

    protected function casts(): array
    {
        return [
            'passing_score' => 'integer',
            'published_at' => 'datetime',
            'correction_rules' => 'array',
        ];
    }
}
