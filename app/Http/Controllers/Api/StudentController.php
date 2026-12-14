<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    private function getCurrentSession(): string
    {
        if (Schema::hasTable('school_settings')) {
            return DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026';
        }

        return '2026';
    }

    public function index(Request $request)
    {
        $query = Student::with(['user', 'department']);

        if (! $request->boolean('include_graduated')) {
            $query->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            });
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }
        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }

        return response()->json($query->latest()->get());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $semester = (int) $request->input('semester', 6);
        $currentSession = $this->getCurrentSession();

        $validated = $request->validate([
            'user_id' => $user->role === 'admin'
                ? 'required|exists:users,id|unique:students,user_id'
                : 'nullable',
            'full_name' => 'nullable|string|max:100',
            'department_id' => 'required|exists:departments,id',
            'roll_number' => 'required|string|max:20',
            'semester' => 'nullable|integer|min:1|max:12',
        ]);

        // Use authenticated student's ID if self-completing, otherwise use Admin-provided user_id
        $targetUserId = $user->role === 'admin' ? $validated['user_id'] : $user->id;

        if (Student::where('user_id', $targetUserId)->exists()) {
            return response()->json([
                'message' => 'Student profile is already completed.',
            ], 422);
        }

        $enteredRoll = trim($validated['roll_number']);

        // Match PostgreSQL unique constraint (department_id, semester, roll_number)
        $rollTaken = Student::where('department_id', $validated['department_id'])
            ->where('semester', $semester)
            ->where('roll_number', $enteredRoll)
            ->exists();

        $assignedRoll = $enteredRoll;

        if ($rollTaken) {
            if ($user->role === 'admin') {
                return response()->json([
                    'message' => "Class Roll No '{$enteredRoll}' is already assigned in the selected Class / Subject Group.",
                ], 422);
            }

            // Auto-assign next available numeric roll number for self-registering student
            $maxRoll = Student::where('department_id', $validated['department_id'])
                ->where('semester', $semester)
                ->pluck('roll_number')
                ->map(fn ($r) => (int) preg_replace('/\D/', '', (string) $r))
                ->max() ?? 0;

            $assignedRoll = (string) ($maxRoll + 1);
        }

        $student = DB::transaction(function () use ($user, $validated, $targetUserId, $assignedRoll, $semester, $currentSession) {
            // Update student's full name in users table if provided during first login
            if ($user->role === 'student' && ! empty($validated['full_name'])) {
                $user->update(['name' => $validated['full_name']]);
            }

            $student = Student::create([
                'user_id' => $targetUserId,
                'department_id' => $validated['department_id'],
                'roll_number' => $assignedRoll,
                'semester' => $semester,
                'status' => 'active',
                'current_session' => $currentSession,
            ]);

            // Auto-enroll all subjects of the selected Class / Subject Group
            $courseIds = DB::table('courses')
                ->where('department_id', $validated['department_id'])
                ->pluck('id');

            foreach ($courseIds as $courseId) {
                DB::table('enrollments')->insert([
                    'student_id' => $student->id,
                    'course_id'  => $courseId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $student;
        });

        return response()->json($student->load(['user', 'department', 'courses']), 201);
    }

    public function show(Student $student)
    {
        $student->load(['user', 'department', 'courses', 'archivedCourses']);
        $data = $student->toArray();
        $data['active_session'] = $this->getCurrentSession();

        // Load permanent archived report cards created by Session Rollover
        if (Schema::hasTable('academic_archives')) {
            $data['academic_archives'] = DB::table('academic_archives')
                ->where('student_id', $student->id)
                ->orderByDesc('session_year')
                ->orderByDesc('id')
                ->get()
                ->map(function ($row) {
                    $row->subjects_snapshot = is_string($row->subjects_snapshot)
                        ? (json_decode($row->subjects_snapshot, true) ?? [])
                        : ($row->subjects_snapshot ?? []);
                    return $row;
                })
                ->values();
        } else {
            $data['academic_archives'] = [];
        }

        return response()->json($data);
    }

    public function selectStream(Request $request, Student $student)
    {
        $user = $request->user();
        if ($user->role !== 'admin' && $user->id !== $student->user_id) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $validated = $request->validate([
            'department_id' => 'required|exists:departments,id',
        ]);

        $newDeptId = (int) $validated['department_id'];

        // Check if current roll_number already exists in the chosen group & grade
        $rollTaken = Student::where('department_id', $newDeptId)
            ->where('semester', $student->semester)
            ->where('roll_number', $student->roll_number)
            ->where('id', '!=', $student->id)
            ->exists();

        $assignedRoll = $student->roll_number;

        if ($rollTaken) {
            $maxRoll = Student::where('department_id', $newDeptId)
                ->where('semester', $student->semester)
                ->pluck('roll_number')
                ->map(fn ($r) => (int) preg_replace('/\D/', '', (string) $r))
                ->max() ?? 0;

            $assignedRoll = (string) ($maxRoll + 1);
        }

        DB::transaction(function () use ($student, $newDeptId, $assignedRoll) {
            $student->update([
                'department_id' => $newDeptId,
                'roll_number'   => $assignedRoll,
            ]);

            // Remove old subjects and auto-enroll all subjects of the selected group
            DB::table('enrollments')->where('student_id', $student->id)->delete();

            $courseIds = DB::table('courses')
                ->where('department_id', $newDeptId)
                ->pluck('id');

            foreach ($courseIds as $courseId) {
                DB::table('enrollments')->insert([
                    'student_id' => $student->id,
                    'course_id'  => $courseId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json([
            'message' => "Academic group selected successfully! Your Class Roll No is {$assignedRoll}.",
            'student' => $student->fresh(['user', 'department', 'courses']),
        ]);
    }

    public function update(Request $request, Student $student)
    {
        $targetDepartmentId = $request->input('department_id', $student->department_id);
        $targetSemester = $request->input('semester', $student->semester);

        $validated = $request->validate([
            'department_id' => 'sometimes|exists:departments,id',
            'roll_number' => [
                'sometimes',
                'string',
                'max:20',
                Rule::unique('students')
                    ->ignore($student->id)
                    ->where(function ($query) use ($targetDepartmentId, $targetSemester) {
                        return $query->where('department_id', $targetDepartmentId)
                                     ->where('semester', $targetSemester);
                    }),
            ],
            'semester' => 'sometimes|integer|min:1|max:12',
        ], [
            'roll_number.unique' => 'This Class Roll No is already assigned in the selected Class / Subject Group.',
        ]);

        $student->update($validated);
        return response()->json($student);
    }

    public function destroy(Student $student)
    {
        $user = $student->user;

        // Remove all current and archived enrollments and delete the student profile
        DB::table('enrollments')->where('student_id', $student->id)->delete();
        if (Schema::hasTable('academic_archives')) {
            DB::table('academic_archives')->where('student_id', $student->id)->delete();
        }
        $student->delete();

        // Permanently delete the linked user account and revoke active tokens
        if ($user && $user->role === 'student') {
            $user->tokens()->delete();
            $user->delete();
        }

        return response()->json([
            'message' => 'Student record, enrolled subjects, and portal login removed permanently!',
        ]);
    }
}