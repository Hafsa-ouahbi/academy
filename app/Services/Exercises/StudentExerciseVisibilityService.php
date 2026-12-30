<?php

namespace App\Services\Exercises;

use App\Models\Exercise;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class StudentExerciseVisibilityService
{
    public function visibleExercisesFor(User $student): Collection
    {
        return $this->visibleTo($student)
            ->orderBy('topic_id')
            ->orderBy('order_index')
            ->get();
    }

    public function visibleExerciseFor(
        User $student,
        Exercise $exercise,
    ): ?Exercise {
        return $this->visibleTo($student)
            ->whereKey($exercise->id)
            ->first();
    }

    private function visibleTo(User $student): Builder
    {
        // Class ids start at 1, so 0 matches nothing.
        $classId = $student->hasRole('student') ? (int) $student->formation_id : 0;

        return Exercise::query()
            ->where('status', 'published')
            ->whereHas('classTargets', fn (Builder $query) => $query->where('classes_id', $classId))
            ->with(['topic.concept.course']);
    }
}
