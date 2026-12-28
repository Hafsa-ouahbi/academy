<?php

namespace App\Services;

use App\Models\Concept;
use App\Models\Exercise;
use App\Models\ExerciseSubmission;
use App\Models\Lesson;
use App\Models\LessonCompletion;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Topic;
use Illuminate\Support\Collection;

class ConceptProgressionService
{
    /**
     * Enrich a course's ordered concepts with dynamic Dual-Gate statuses and XP metrics.
     *
     * @param  Collection<int, Concept>  $concepts
     * @return array{
     *     completed_lesson_ids: Collection<int, int>,
     *     completed_exercise_ids: Collection<int, int>,
     *     passed_quiz_ids: Collection<int, int>,
     *     total_earned_xp: int,
     * }
     */
    public function enrichConcepts(Collection $concepts, ?int $userId, bool $unsetRelations = true): array
    {
        $lessonsByConcept = collect();
        $exercisesByConcept = collect();
        $quizzesByConcept = collect();

        foreach ($concepts as $concept) {
            $topics = $concept->topics ?? collect();

            $lessonsByConcept->put(
                $concept->id,
                $topics->flatMap(fn (Topic $topic) => $topic->lessons ?? collect())->unique('id')->values(),
            );

            $exercisesByConcept->put(
                $concept->id,
                $topics->flatMap(fn (Topic $topic) => $topic->exercises ?? collect())->unique('id')->values(),
            );

            $topicQuizzes = $topics->flatMap(fn (Topic $topic) => $topic->quizzes ?? collect());
            $directQuizzes = $concept->quizzes ?? collect();
            $quizzesByConcept->put(
                $concept->id,
                $topicQuizzes->concat($directQuizzes)->unique('id')->values(),
            );
        }

        $allLessonIds = $lessonsByConcept->flatten(1)->pluck('id')->unique()->values();
        $allExerciseIds = $exercisesByConcept->flatten(1)->pluck('id')->unique()->values();
        $allQuizIds = $quizzesByConcept->flatten(1)->pluck('id')->unique()->values();

        $lessonCompletionsById = collect();
        if ($userId && $allLessonIds->isNotEmpty()) {
            $lessonCompletionsById = LessonCompletion::query()
                ->where('student_id', $userId)
                ->whereIn('lesson_id', $allLessonIds)
                ->get(['lesson_id', 'xp_earned'])
                ->keyBy('lesson_id');
        }

        $exerciseSubmissionsById = collect();
        if ($userId && $allExerciseIds->isNotEmpty()) {
            $exerciseSubmissionsById = ExerciseSubmission::query()
                ->where('student_id', $userId)
                ->whereIn('exercise_id', $allExerciseIds)
                ->get(['exercise_id', 'status', 'xp_earned'])
                ->groupBy('exercise_id');
        }

        $passedQuizAttemptsById = collect();
        if ($userId && $allQuizIds->isNotEmpty()) {
            $passedQuizAttemptsById = QuizAttempt::query()
                ->where('student_id', $userId)
                ->whereIn('quiz_id', $allQuizIds)
                ->where('passed', true)
                ->get(['quiz_id', 'xp_earned'])
                ->groupBy('quiz_id');
        }

        $previousConceptXp = 0;
        $previousConceptTitle = null;
        $totalCourseXp = 0;

        foreach ($concepts->values() as $index => $concept) {
            /** @var Collection<int, Lesson> $lessons */
            $lessons = $lessonsByConcept->get($concept->id, collect());
            /** @var Collection<int, Exercise> $exercises */
            $exercises = $exercisesByConcept->get($concept->id, collect());
            /** @var Collection<int, Quiz> $quizzes */
            $quizzes = $quizzesByConcept->get($concept->id, collect());

            $lessonsCount = $lessons->count();
            $completedLessonsCount = $lessons
                ->filter(fn (Lesson $lesson) => $lessonCompletionsById->has($lesson->id))
                ->count();

            $exercisesCount = $exercises->count();
            $completedExercisesCount = $exercises
                ->filter(fn (Exercise $exercise) => $exerciseSubmissionsById->has($exercise->id))
                ->count();

            $quizzesCount = $quizzes->count();
            $passedQuizzesCount = $quizzes
                ->filter(fn (Quiz $quiz) => $passedQuizAttemptsById->has($quiz->id))
                ->count();

            $lessonXp = $lessons->sum(function (Lesson $lesson) use ($lessonCompletionsById): int {
                $completion = $lessonCompletionsById->get($lesson->id);

                return $completion ? (int) $completion->xp_earned : 0;
            });

            $exerciseXp = $exercises->sum(function (Exercise $exercise) use ($exerciseSubmissionsById): int {
                $submissions = $exerciseSubmissionsById->get($exercise->id);
                if (! $submissions || $submissions->isEmpty()) {
                    return 0;
                }

                return (int) $submissions->max(function ($submission) use ($exercise): int {
                    if ((int) $submission->xp_earned > 0) {
                        return (int) $submission->xp_earned;
                    }

                    return $submission->status === 'approved' ? (int) $exercise->xp_reward : 0;
                });
            });

            $quizXp = $quizzes->sum(function (Quiz $quiz) use ($passedQuizAttemptsById): int {
                $attempts = $passedQuizAttemptsById->get($quiz->id);
                if (! $attempts || $attempts->isEmpty()) {
                    return 0;
                }

                return (int) $attempts->max(function ($attempt) use ($quiz): int {
                    return (int) ($attempt->xp_earned > 0 ? $attempt->xp_earned : $quiz->xp_reward);
                });
            });

            $conceptEarnedXp = $lessonXp + $exerciseXp + $quizXp;
            $totalCourseXp += $conceptEarnedXp;

            $availableXp = (int) $exercises->sum('xp_reward') + (int) $quizzes->sum('xp_reward');
            $requiredXp = max(0, (int) ($concept->required_xp ?? 0));
            $isReleased = (bool) ($concept->is_released ?? false);
            $xpRemaining = ($index > 0 && $requiredXp > 0)
                ? max(0, $requiredXp - $previousConceptXp)
                : 0;

            $totalLearningItems = $lessonsCount + $exercisesCount + $quizzesCount;
            $completedLearningItems = $completedLessonsCount + $completedExercisesCount + $passedQuizzesCount;
            $isCompleted = $totalLearningItems > 0 && $completedLearningItems >= $totalLearningItems;

            if (! $isReleased) {
                $status = 'schedule_locked';
            } elseif ($index > 0 && $requiredXp > 0 && $previousConceptXp < $requiredXp) {
                $status = 'xp_locked';
            } elseif ($isCompleted) {
                $status = 'completed';
            } else {
                $status = 'current';
            }

            $concept->setAttribute('status', $status);
            $concept->setAttribute('is_released', $isReleased);
            $concept->setAttribute('required_xp', $requiredXp);
            $concept->setAttribute('previous_concept_xp', $index > 0 ? $previousConceptXp : 0);
            $concept->setAttribute('xp_remaining', $xpRemaining);
            $concept->setAttribute('previous_concept_title', $index > 0 ? $previousConceptTitle : null);
            $concept->setAttribute('earned_xp', $conceptEarnedXp);
            $concept->setAttribute('available_xp', $availableXp);
            $concept->setAttribute('lessons_count', $lessonsCount);
            $concept->setAttribute('completed_lessons_count', $completedLessonsCount);
            $concept->setAttribute('exercises_count', $exercisesCount);
            $concept->setAttribute('completed_exercises_count', $completedExercisesCount);
            $concept->setAttribute('quizzes_count', $quizzesCount);
            $concept->setAttribute('passed_quizzes_count', $passedQuizzesCount);

            if ($unsetRelations) {
                $concept->unsetRelation('topics');
                $concept->unsetRelation('quizzes');
            }

            if ($isReleased) {
                $previousConceptXp = $conceptEarnedXp;
                $previousConceptTitle = $concept->title;
            }
        }

        return [
            'completed_lesson_ids' => $lessonCompletionsById->keys()->map(fn ($id) => (int) $id)->flip(),
            'completed_exercise_ids' => $exerciseSubmissionsById->keys()->map(fn ($id) => (int) $id)->flip(),
            'passed_quiz_ids' => $passedQuizAttemptsById->keys()->map(fn ($id) => (int) $id)->flip(),
            'total_earned_xp' => $totalCourseXp,
        ];
    }

    public function calculateStudentTotalXp(?int $userId): int
    {
        if (! $userId) {
            return 0;
        }

        $lessonXp = (int) LessonCompletion::query()
            ->where('student_id', $userId)
            ->sum('xp_earned');

        $exerciseXp = (int) ExerciseSubmission::query()
            ->where('student_id', $userId)
            ->selectRaw('exercise_id, MAX(xp_earned) as max_xp')
            ->groupBy('exercise_id')
            ->get()
            ->sum('max_xp');

        $quizXp = (int) QuizAttempt::query()
            ->where('student_id', $userId)
            ->where('passed', true)
            ->selectRaw('quiz_id, MAX(xp_earned) as max_xp')
            ->groupBy('quiz_id')
            ->get()
            ->sum('max_xp');

        return $lessonXp + $exerciseXp + $quizXp;
    }
}
