<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $query = Course::with('department');

        if ($request->has('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        return response()->json($query->paginate(10));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'department_id' => 'required|exists:departments,id',
            'title' => 'required|string|max:150',
            'code' => 'required|string|max:15|unique:courses,code',
            'credit_hours' => 'nullable|integer|min:1|max:6',
        ]);

        $course = Course::create($validated);
        return response()->json($course->load('department'), 201);
    }

    public function show(Course $course)
    {
        return response()->json($course->load(['department', 'students.user']));
    }

    public function update(Request $request, Course $course)
    {
        $validated = $request->validate([
            'department_id' => 'sometimes|exists:departments,id',
            'title' => 'sometimes|string|max:150',
            'code' => 'sometimes|string|max:15|unique:courses,code,' . $course->id,
            'credit_hours' => 'sometimes|integer|min:1|max:6',
        ]);

        $course->update($validated);
        return response()->json($course);
    }

    public function destroy(Course $course)
    {
        $course->delete();
        return response()->json(['message' => 'Course deleted']);
    }
}