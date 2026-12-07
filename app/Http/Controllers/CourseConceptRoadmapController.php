<?php

namespace App\Http\Controllers;

use App\Models\Concept;
use App\Models\Course;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class CourseConceptRoadmapController extends Controller
{
    public function show(Request $request, $id): Response
    {
        $this->ensureCanManageCourses($request);
        // $this->ensureOwnsCourse($request, $course);

        $course = Course::findOrFail($id);
        // dd($course); 
        $course->load([
            'concepts' => fn ($query) => $query->orderBy('order_index'),
        ]);

        return Inertia::render('courses/[id]', [
            'course' => $course,
        ]);
    }

    public function storeConcept(Request $request, $courseId): RedirectResponse
    {
        $this->ensureCanManageCourses($request);
        $course = Course::findOrFail($courseId);
        $this->ensureOwnsCourse($request, $course);

        $validated = $request->validate([
            'title'       => ['required', 'string', 'max:50'],
            'emoji'       => ['nullable', 'string', 'max:4'],
            'description' => ['nullable', 'string', 'max:500'],
            'type'        => ['nullable', 'string', 'max:30'],
        ]);

        $nextIndex = ($course->concepts()->max('order_index') ?? -1) + 1;

        $data = [
            'course_id'   => $course->id,
            'title'       => $validated['title'],
            'description' => $validated['description'] ?? null,
            'order_index' => $nextIndex,
        ];

        if (Schema::hasColumn('concepts', 'emoji')) {
            $data['emoji'] = $validated['emoji'] ?? null;
        }

        if (Schema::hasColumn('concepts', 'type')) {
            $data['type'] = $validated['type'] ?? null;
        }

        Concept::create($data);

        return redirect()->route('courses.concepts-roadmap.show', $course);
    }

    public function updateConcept(Request $request, Course $course, Concept $concept): RedirectResponse
    {
        $this->ensureCanManageCourses($request);
        $this->ensureOwnsCourse($request, $course);
        abort_unless((int) $concept->course_id === (int) $course->id, 404);

        $validated = $request->validate([
            'title'       => ['required', 'string', 'max:50'],
            'emoji'       => ['nullable', 'string', 'max:4'],
            'description' => ['nullable', 'string', 'max:500'],
            'type'        => ['nullable', 'string', 'max:30'],
        ]);

        $data = [
            'title'       => $validated['title'],
            'description' => $validated['description'] ?? null,
        ];

        if (Schema::hasColumn('concepts', 'emoji')) {
            $data['emoji'] = $validated['emoji'] ?? null;
        }

        if (Schema::hasColumn('concepts', 'type')) {
            $data['type'] = $validated['type'] ?? null;
        }

        $concept->update($data);

        return redirect()->route('courses.concepts-roadmap.show', $course);
    }

    public function destroyConcept(Request $request, Course $course, Concept $concept): RedirectResponse
    {
        $this->ensureCanManageCourses($request);
        $this->ensureOwnsCourse($request, $course);
        abort_unless((int) $concept->course_id === (int) $course->id, 404);

        $concept->delete();

        return redirect()->route('courses.concepts-roadmap.show', $course);
    }

    private function ensureCanManageCourses(Request $request): void
    {
        $manager = $this->courseManager($request);
        abort_unless($this->userHasAnyRole($manager, ['admin', 'coach']), 403);
    }

    private function ensureOwnsCourse(Request $request, Course $course): void
    {
        abort_unless((int) $course->created_by === (int) $this->courseManager($request)->id, 403);
    }

    private function courseManager(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    private function userHasAnyRole(?User $user, array $allowedRoles): bool
    {
        if (! $user) {
            return false;
        }

        return $user->hasAnyRole($allowedRoles);
    }
}
