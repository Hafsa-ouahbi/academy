<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\LessonNote;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StudentLessonNoteController extends Controller
{
    public function store(Request $request, Lesson $lesson): RedirectResponse
    {
        $student = $this->student($request);

        $validated = $request->validate($this->rules());

        LessonNote::create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'title' => $validated['title'] ?? null,
            'body' => $validated['body'],
        ]);

        return back();
    }

    public function update(Request $request, LessonNote $lessonNote): RedirectResponse
    {
        $student = $this->student($request);
        abort_unless((int) $lessonNote->user_id === (int) $student->id, 403);

        $lessonNote->update($request->validate($this->rules()));

        return back();
    }

    public function destroy(Request $request, LessonNote $lessonNote): RedirectResponse
    {
        $student = $this->student($request);
        abort_unless((int) $lessonNote->user_id === (int) $student->id, 403);

        $lessonNote->delete();

        return back();
    }

    private function student(Request $request): User
    {
        $student = $request->user();

        abort_unless($student instanceof User, 403);
        abort_unless($student->Roles()->where('role', 'student')->exists(), 403);

        return $student;
    }

    private function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:10000'],
        ];
    }
}
