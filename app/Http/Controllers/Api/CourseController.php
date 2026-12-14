<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Course::with(['department', 'teacher:id,name,registration_number']);

        // Restrict teachers so they only see subjects assigned to them
        if ($user && $user->role === 'teacher') {
            $query->where('teacher_id', $user->id);
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        return response()->json($query->paginate(100));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'department_id' => 'required|exists:departments,id',
            'teacher_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'teacher')),
            ],
            'title' => 'required|string|max:150',
            'code' => 'required|string|max:15|unique:courses,code',
            'credit_hours' => 'nullable|integer|min:1|max:6',
        ]);

        $course = Course::create($validated);
        return response()->json($course->load(['department', 'teacher:id,name,registration_number']), 201);
    }

    public function show(Request $request, Course $course)
    {
        $user = $request->user();

        // Prevent teachers from accessing students of subjects not assigned to them
        if ($user && $user->role === 'teacher' && (int) $course->teacher_id !== (int) $user->id) {
            return response()->json([
                'message' => 'You are not authorized to access this subject.',
            ], 403);
        }

        return response()->json($course->load(['department', 'teacher:id,name,registration_number', 'students.user']));
    }

    public function update(Request $request, Course $course)
    {
        $validated = $request->validate([
            'department_id' => 'sometimes|exists:departments,id',
            'teacher_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'teacher')),
            ],
            'title' => 'sometimes|string|max:150',
            'code' => 'sometimes|string|max:15|unique:courses,code,' . $course->id,
            'credit_hours' => 'sometimes|integer|min:1|max:6',
        ]);

        $course->update($validated);
        return response()->json($course->load(['department', 'teacher:id,name,registration_number']));
    }

    public function destroy(Course $course)
    {
        $course->delete();
        return response()->json(['message' => 'Course deleted']);
    }
}