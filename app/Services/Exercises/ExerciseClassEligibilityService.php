<?php

namespace App\Services\Exercises;

use App\Models\Central\Formation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

class ExerciseClassEligibilityService
{
    public function currentClassesFor(User $user): Collection
    {
        $runningClasses = Formation::query()
            ->get()
            ->filter(fn (Formation $class): bool => $this->promoNumber($class) !== null
                && $this->isRunning($class));

        $currentPromo = $runningClasses->max(fn (Formation $class) => $this->promoNumber($class));

        return $runningClasses
            ->filter(fn (Formation $class): bool => $this->promoNumber($class) === $currentPromo)
            ->filter(fn (Formation $class): bool => $this->canTargetAnyCurrentClass($user)
                || ($user->hasRole('coach') && (int) $class->user_id === (int) $user->id))
            ->sortBy([
                ['type', 'asc'],
                fn (Formation $a, Formation $b): int => (int) $a->class <=> (int) $b->class,
            ])
            ->values()
            ->toBase();
    }

    public function currentClassIdsFor(User $user): Collection
    {
        return $this->currentClassesFor($user)
            ->pluck('id')
            ->map(fn ($classId) => (int) $classId)
            ->values();
    }

    private function canTargetAnyCurrentClass(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin']);
    }

    /**
     * A class without an end date is still running.
     */
    private function isRunning(Formation $class): bool
    {
        $start = $this->date($class->start_time);
        $end = $this->date($class->end_time);

        return $start !== null
            && $start->lte(today())
            && ($end === null || $end->gte(today()));
    }

    /**
     * Central dates are plain text, where a missing date can be the word "NULL".
     */
    private function date(?string $value): ?Carbon
    {
        $value = trim((string) $value);

        if ($value === '' || strtolower($value) === 'null') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The central promo is text, so "10" would sort before "9".
     */
    private function promoNumber(Formation $class): ?int
    {
        return preg_match('/\d+/', (string) $class->promo, $matches) === 1
            ? (int) $matches[0]
            : null;
    }
}
