<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use Illuminate\Http\Request;

class EnrollmentController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'course_id' => 'required|exists:courses,id',
        ]);

        $enrollment = Enrollment::firstOrCreate($validated);
        return response()->json([
            'message' => 'Student enrolled successfully',
            'enrollment' => $enrollment->load(['student.user', 'course']),
        ], 201);
    }

    public function assignGrade(Request $request, Enrollment $enrollment)
    {
        $validated = $request->validate([
            'grade' => 'required|string|max:5',
        ]);

        $enrollment->update($validated);
        return response()->json([
            'message' => 'Grade updated successfully',
            'enrollment' => $enrollment,
        ]);
    }
}