<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EnrollmentController extends Controller
{
    private function getCurrentSession(): string
    {
        if (Schema::hasTable('school_settings')) {
            return DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026';
        }

        return '2026';
    }

    /**
     * Determine maximum marks for an enrollment:
     * 50 for Islamiyat / Pakistan Studies in Class 9th & 10th, otherwise 75.
     */
    private function getMaxMarks(Enrollment $enrollment): int
    {
        $enrollment->loadMissing(['student', 'course.department']);

        $gradeNum = (int) ($enrollment->student->semester ?? 0);
        $title = strtolower($enrollment->course->title ?? '');
        $deptName = strtolower($enrollment->course->department->name ?? '');

        $isGrade9Or10 =
            in_array($gradeNum, [9, 10], true) ||
            str_contains($deptName, '9') ||
            str_contains($deptName, '10') ||
            str_contains($deptName, 'ix') ||
            str_contains($deptName, 'x');

        $isIslamiyatOrPakStudy =
            str_contains($title, 'islamiyat') ||
            str_contains($title, 'islamiat') ||
            str_contains($title, 'pakistan stud') ||
            str_contains($title, 'pak stud');

        return ($isGrade9Or10 && $isIslamiyatOrPakStudy) ? 50 : 75;
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'course_id' => 'required|exists:courses,id',
        ]);

        // Ensure students can only enroll in subjects belonging to their own class/group
        if ($request->user()->role === 'student') {
            $student = Student::findOrFail($validated['student_id']);
            $course = Course::findOrFail($validated['course_id']);

            if ((int) $student->department_id !== (int) $course->department_id) {
                return response()->json([
                    'message' => 'You can only register for subjects in your assigned class/group.',
                ], 422);
            }
        }

        $currentSession = $this->getCurrentSession();

        $enrollment = Enrollment::firstOrCreate(
            [
                'student_id' => $validated['student_id'],
                'course_id' => $validated['course_id'],
                'academic_session' => $currentSession,
            ],
            [
                'is_archived' => false,
            ]
        );

        return response()->json([
            'message' => "Student enrolled successfully for Session {$currentSession}",
            'enrollment' => $enrollment->load(['student.user', 'course']),
        ], 201);
    }

    // Admin can only replace/update enrolled subject (course_id) — marks (grade) are restricted to Teachers only
    public function update(Request $request, Enrollment $enrollment)
    {
        if ($enrollment->is_archived) {
            return response()->json([
                'message' => 'Archived session records are locked and cannot be modified.',
            ], 422);
        }

        if ($request->has('grade') && $request->user()->role !== 'teacher') {
            return response()->json([
                'message' => 'Only assigned teachers can upload or modify student marks.',
            ], 403);
        }

        $maxMarks = $this->getMaxMarks($enrollment);

        $validated = $request->validate([
            'course_id' => 'sometimes|exists:courses,id',
            'grade' => "nullable|numeric|min:0|max:{$maxMarks}",
        ], [
            'grade.max' => "Obtained marks cannot exceed {$maxMarks} for this subject.",
        ]);

        if (array_key_exists('grade', $validated)) {
            $validated['grade'] = $validated['grade'] !== null ? (string) $validated['grade'] : null;
        }

        $enrollment->update($validated);

        return response()->json([
            'message' => 'Enrollment updated successfully',
            'enrollment' => $enrollment->load('course'),
        ]);
    }

    // Strictly Teacher-only: assigns/updates student marks for their assigned subject
    public function assignGrade(Request $request, Enrollment $enrollment)
    {
        if ($enrollment->is_archived) {
            return response()->json([
                'message' => 'Archived session marks are locked and cannot be edited.',
            ], 422);
        }

        $user = $request->user();

        if ($user->role !== 'teacher') {
            return response()->json([
                'message' => 'Only assigned teachers are permitted to upload or edit student marks.',
            ], 403);
        }

        $enrollment->loadMissing('course');

        if (! $enrollment->course || (int) $enrollment->course->teacher_id !== (int) $user->id) {
            return response()->json([
                'message' => 'You are only authorized to upload marks for subjects assigned to you.',
            ], 403);
        }

        $maxMarks = $this->getMaxMarks($enrollment);

        $validated = $request->validate([
            'grade' => "nullable|numeric|min:0|max:{$maxMarks}",
        ], [
            'grade.max' => "Obtained marks cannot exceed {$maxMarks} for this subject.",
        ]);

        $enrollment->update([
            'grade' => isset($validated['grade']) ? (string) $validated['grade'] : null,
        ]);

        return response()->json([
            'message' => 'Marks uploaded successfully!',
            'enrollment' => $enrollment,
        ]);
    }

    // Admin removes an enrolled subject from a student record
    public function destroy(Enrollment $enrollment)
    {
        if ($enrollment->is_archived) {
            return response()->json([
                'message' => 'Archived session enrollments cannot be deleted.',
            ], 422);
        }

        $enrollment->delete();

        return response()->json([
            'message' => 'Subject removed from student record',
        ]);
    }
}