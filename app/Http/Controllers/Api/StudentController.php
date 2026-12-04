<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    public function index(Request $request)
    {
        $query = Student::with(['user', 'department']);

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }
        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }

        return response()->json($query->paginate(10));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id|unique:students,user_id',
            'department_id' => 'required|exists:departments,id',
            'roll_number' => 'required|string|max:20|unique:students,roll_number',
            'semester' => 'nullable|integer|min:1|max:12',
        ]);

        $student = Student::create($validated);
        return response()->json($student->load(['user', 'department']), 201);
    }

    public function show(Student $student)
    {
        return response()->json($student->load(['user', 'department', 'courses']));
    }

    public function update(Request $request, Student $student)
    {
        $validated = $request->validate([
            'department_id' => 'sometimes|exists:departments,id',
            'roll_number' => 'sometimes|string|max:20|unique:students,roll_number,' . $student->id,
            'semester' => 'sometimes|integer|min:1|max:12',
        ]);

        $student->update($validated);
        return response()->json($student);
    }

    public function destroy(Student $student)
    {
        $student->delete();
        return response()->json(['message' => 'Student profile deleted']);
    }
}