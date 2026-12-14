<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\StudentController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Public Login Endpoint (Supports Email, Registration Number, or Authorization Number)
Route::post('/login', [AuthController::class, 'login']);

// Public Official Notice Board & Exam Date Sheets (For Home Page)
Route::get('/notices', function () {
    if (! Schema::hasTable('notices')) {
        return response()->json([]);
    }

    return DB::table('notices')->orderByDesc('id')->get();
});

// Protected Endpoints (Sanctum Token Required)
Route::middleware('auth:sanctum')->group(function () {
    // Authenticated User Actions
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    // Shared Session Info (Accessible to Admin, Teacher, and Student — prevents 403 delay)
    Route::get('/session-info', function () {
        $current = DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026';
        $next = (string) ((int) $current + 1);

        $currentTerm = DB::table('school_settings')->where('key', 'current_term')->value('value');
        if (! $currentTerm) {
            DB::table('school_settings')->updateOrInsert(
                ['key' => 'current_term'],
                ['value' => 'MID-TERM', 'created_at' => now(), 'updated_at' => now()]
            );
            $currentTerm = 'MID-TERM';
        }

        return response()->json([
            'current_session' => $current,
            'next_session' => $next,
            'current_term' => strtoupper($currentTerm),
            'next_term' => strtoupper($currentTerm) === 'MID-TERM' ? 'FINAL' : 'MID-TERM',
        ]);
    });

    // Single Fast Endpoint for Student Portal (Safe direct query for academic_archives)
    Route::get('/student/portal-bundle', function (Request $request) {
        $user = $request->user();
        $student = $user->student()->with([
            'user:id,name,email,registration_number',
            'department:id,name,code',
            'courses.department:id,name,code',
        ])->first();

        $studentData = null;
        if ($student) {
            $studentData = $student->toArray();
            if (Schema::hasTable('academic_archives')) {
                $studentData['academic_archives'] = DB::table('academic_archives')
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
                $studentData['academic_archives'] = [];
            }
        }

        $current = Schema::hasTable('school_settings')
            ? (DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026')
            : '2026';
        $currentTerm = Schema::hasTable('school_settings')
            ? strtoupper(DB::table('school_settings')->where('key', 'current_term')->value('value') ?? 'MID-TERM')
            : 'MID-TERM';

        return response()->json([
            'user' => $user,
            'student' => $studentData,
            'departments' => DB::table('departments')->select('id', 'name', 'code')->orderBy('name')->get(),
            'courses' => \App\Models\Course::with('department:id,name,code')->get(),
            'session_info' => [
                'current_session' => $current,
                'next_session' => (string) ((int) $current + 1),
                'current_term' => $currentTerm,
                'next_term' => $currentTerm === 'MID-TERM' ? 'FINAL' : 'MID-TERM',
            ],
        ]);
    });

    // Read Endpoints (All Authenticated Roles)
    Route::get('/departments', [DepartmentController::class, 'index']);
    Route::get('/departments/{department}', [DepartmentController::class, 'show']);
    Route::get('/courses', [CourseController::class, 'index']);
    Route::get('/courses/{course}', [CourseController::class, 'show']);
    Route::get('/students', [StudentController::class, 'index']);
    Route::get('/students/{student}', [StudentController::class, 'show']);

    // Student Profile Creation & Stream Selection (8th->9th / 10th->11th)
    Route::post('/students', [StudentController::class, 'store'])
        ->middleware('role:admin,student');
    Route::post('/students/{student}/select-stream', [StudentController::class, 'selectStream'])
        ->middleware('role:admin,student');

    // Subject Enrollment (Admin & Student)
    Route::post('/enrollments', [EnrollmentController::class, 'store'])
        ->middleware('role:admin,student');

    // Grade Assignment (Admin & Teacher Only)
    Route::patch('/enrollments/{enrollment}/grade', [EnrollmentController::class, 'assignGrade'])
        ->middleware('role:admin,teacher');

    // Admin-Only CRUD & Account Management
    Route::middleware('role:admin')->group(function () {
        // Issue Student & Teacher Portal Credentials
        Route::post('/admin/create-student-account', [AuthController::class, 'createStudentAccount']);
        Route::post('/admin/create-teacher-account', [AuthController::class, 'createTeacherAccount']);

        // Reset / Re-Generate Password for any Student or Teacher
        Route::post('/admin/users/{user}/reset-password', function (Request $request, User $user) {
            if (! in_array($user->role, ['student', 'teacher'], true)) {
                return response()->json([
                    'message' => 'Password reset is only allowed for students and teachers.',
                ], 422);
            }

            $validated = $request->validate([
                'new_password' => 'required|string|min:6|max:50',
            ]);

            $user->update([
                'password' => $validated['new_password'],
            ]);

            // Revoke old active tokens so the user logs in fresh with the new password
            $user->tokens()->delete();

            $loginId = $user->registration_number ?: $user->email;

            return response()->json([
                'message' => "New password generated for {$user->name} ({$loginId}): {$validated['new_password']}",
            ]);
        });

        // Get Current Active Academic Session & Term (MID-TERM or FINAL)
        Route::get('/admin/session-info', function () {
            $current = DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026';
            $next = (string) ((int) $current + 1);

            $currentTerm = DB::table('school_settings')->where('key', 'current_term')->value('value');
            if (! $currentTerm) {
                DB::table('school_settings')->updateOrInsert(
                    ['key' => 'current_term'],
                    ['value' => 'MID-TERM', 'created_at' => now(), 'updated_at' => now()]
                );
                $currentTerm = 'MID-TERM';
            }

            return response()->json([
                'current_session' => $current,
                'next_session' => $next,
                'current_term' => strtoupper($currentTerm),
                'next_term' => strtoupper($currentTerm) === 'MID-TERM' ? 'FINAL' : 'MID-TERM',
            ]);
        });

        // Verify Admin Password before critical actions (Mid-Term Close or Final Session Rollover)
        Route::post('/admin/verify-password', function (Request $request) {
            $request->validate([
                'password' => 'required|string',
            ]);

            if (! \Illuminate\Support\Facades\Hash::check($request->password, $request->user()->password)) {
                return response()->json([
                    'message' => 'Incorrect Admin password! Action cancelled.',
                ], 422);
            }

            return response()->json([
                'verified' => true,
                'message' => 'Admin password verified.',
            ]);
        });

        // Bulk Import Students from CSV / Excel (Save Excel as CSV UTF-8)
        Route::post('/admin/students/bulk-import', function (Request $request) {
            $request->validate([
                'file' => 'required|file|mimes:csv,txt|max:5120',
            ]);

            $currentSession = DB::table('school_settings')->where('key', 'current_session')->value('value') ?? '2026';
            $path = $request->file('file')->getRealPath();
            $rows = array_map('str_getcsv', file($path));

            if (count($rows) < 2) {
                return response()->json(['message' => 'CSV file is empty or missing student rows.'], 422);
            }

            // Normalize headers
            $headers = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $rows[0]);
            $created = 0;
            $skipped = [];

            DB::beginTransaction();
            try {
                foreach (array_slice($rows, 1) as $index => $row) {
                    if (count(array_filter($row)) === 0) {
                        continue;
                    }
                    $data = array_combine($headers, array_pad($row, count($headers), ''));

                    $regNo = trim($data['registration_no'] ?? '');
                    $rollNo = trim($data['roll_no'] ?? '');
                    $fullName = trim($data['full_name'] ?? '');
                    $className = trim($data['class_name'] ?? '');
                    $gradeNum = (int) preg_replace('/\D/', '', $data['grade'] ?? $className) ?: 5;
                    $password = trim($data['password'] ?? '') ?: 'HSK-2026';

                    if (! $regNo || ! $rollNo || ! $fullName || ! $className) {
                        $skipped[] = "Row " . ($index + 2) . ": Missing required fields.";
                        continue;
                    }

                    $department = DB::table('departments')
                        ->whereRaw('LOWER(name) = ?', [strtolower($className)])
                        ->orWhereRaw('LOWER(code) = ?', [strtolower($className)])
                        ->first();

                    if (! $department) {
                        $skipped[] = "Row " . ($index + 2) . " ({$fullName}): Class '{$className}' not found.";
                        continue;
                    }

                    if (User::where('registration_number', $regNo)->exists()) {
                        $skipped[] = "Row " . ($index + 2) . " ({$regNo}): Registration No already exists.";
                        continue;
                    }

                    $user = User::create([
                        'name' => $fullName,
                        'email' => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $regNo)) . '@student.tolti.edu.pk',
                        'registration_number' => $regNo,
                        'password' => $password,
                        'role' => 'student',
                        'is_authorized' => true,
                    ]);

                    DB::table('students')->insert([
                        'user_id' => $user->id,
                        'department_id' => $department->id,
                        'roll_number' => $rollNo,
                        'semester' => $gradeNum,
                        'status' => 'active',
                        'current_session' => $currentSession,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $created++;
                }
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                return response()->json(['message' => 'Import failed: ' . $e->getMessage()], 500);
            }

            return response()->json([
                'message' => "{$created} students imported successfully for Session {$currentSession}!",
                'created_count' => $created,
                'skipped' => $skipped,
            ]);
        });

        // List, Edit & Toggle Authorization for Teacher Accounts
        Route::get('/admin/teachers', function () {
            return User::where('role', 'teacher')
                ->select('id', 'name', 'registration_number', 'email', 'is_authorized', 'created_at')
                ->latest()
                ->get();
        });

        Route::put('/admin/teachers/{user}', function (Request $request, User $user) {
            if ($user->role !== 'teacher') {
                return response()->json(['message' => 'Selected user is not a teacher.'], 422);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'authorization_number' => 'required|string|max:50|unique:users,registration_number,' . $user->id,
                'password' => 'nullable|string|min:6',
            ]);

            $updateData = [
                'name' => $validated['name'],
                'registration_number' => $validated['authorization_number'],
            ];

            if (! empty($validated['password'])) {
                $updateData['password'] = $validated['password'];
            }

            $user->update($updateData);

            if (! empty($validated['password'])) {
                $user->tokens()->delete();
            }

            return response()->json([
                'message' => 'Teacher details updated successfully!',
                'user' => $user,
            ]);
        });

        Route::patch('/admin/teachers/{user}/toggle-authorization', function (User $user) {
            if ($user->role !== 'teacher') {
                return response()->json(['message' => 'Selected user is not a teacher.'], 422);
            }

            $user->is_authorized = ! $user->is_authorized;
            $user->save();

            // Revoke all active login tokens immediately when unauthorized
            if (! $user->is_authorized) {
                $user->tokens()->delete();
            }

            return response()->json([
                'message' => $user->is_authorized
                    ? 'Teacher portal access authorized!'
                    : 'Teacher portal access revoked (Unauthorized)!',
                'user' => $user,
            ]);
        });

        // List, Update & Delete Pending Student Accounts Awaiting First Login
        Route::get('/pending-students', function () {
            return User::where('role', 'student')
                ->whereDoesntHave('student')
                ->select('id', 'name', 'registration_number', 'email', 'created_at')
                ->latest()
                ->get();
        });

        Route::put('/admin/pending-students/{user}', function (Request $request, User $user) {
            if ($user->role !== 'student' || $user->student) {
                return response()->json(['message' => 'Cannot edit an active student profile here.'], 422);
            }

            $validated = $request->validate([
                'name' => 'nullable|string|max:100',
                'registration_number' => 'required|string|max:50|unique:users,registration_number,' . $user->id,
                'password' => 'nullable|string|min:6',
            ]);

            $updateData = [
                'name' => $validated['name'] ?: $validated['registration_number'],
                'registration_number' => $validated['registration_number'],
            ];

            if (! empty($validated['password'])) {
                $updateData['password'] = $validated['password'];
            }

            $user->update($updateData);

            return response()->json([
                'message' => 'Issued student credentials updated successfully!',
                'user' => $user,
            ]);
        });

        Route::delete('/admin/pending-students/{user}', function (User $user) {
            if ($user->role !== 'student' || $user->student) {
                return response()->json(['message' => 'Cannot delete an active student profile here.'], 422);
            }

            $user->tokens()->delete();
            $user->delete();

            return response()->json([
                'message' => 'Issued student account deleted permanently!',
            ]);
        });

        // Home Page Official Notice Board & Date Sheet Management
        Route::post('/admin/notices', function (Request $request) {
            if (! Schema::hasTable('notices')) {
                return response()->json([
                    'message' => 'Notices table is missing. Please run: php artisan migrate',
                ], 500);
            }

            $validated = $request->validate([
                'tag' => 'required|string|max:40',
                'date_label' => 'required|string|max:60',
                'title' => 'required|string|max:200',
                'detail' => 'required|string|max:2000',
                'link_url' => 'nullable|string|max:500',
            ]);

            $id = DB::table('notices')->insertGetId([
                'tag' => strtoupper(trim($validated['tag'])),
                'date_label' => trim($validated['date_label']),
                'title' => trim($validated['title']),
                'detail' => trim($validated['detail']),
                'link_url' => ! empty($validated['link_url']) ? trim($validated['link_url']) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'message' => 'Notice / Date Sheet published on Home Page!',
                'notice' => DB::table('notices')->find($id),
            ]);
        });

        Route::delete('/admin/notices/{id}', function ($id) {
            if (Schema::hasTable('notices')) {
                DB::table('notices')->where('id', $id)->delete();
            }

            return response()->json([
                'message' => 'Notice deleted successfully!',
            ]);
        });

        // Subject Groups (Departments) CRUD
        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::put('/departments/{department}', [DepartmentController::class, 'update']);
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy']);

        // Subjects (Courses) CRUD
        Route::post('/courses', [CourseController::class, 'store']);
        Route::put('/courses/{course}', [CourseController::class, 'update']);
        Route::delete('/courses/{course}', [CourseController::class, 'destroy']);

        // Student Records CRUD
        Route::put('/students/{student}', [StudentController::class, 'update']);
        Route::delete('/students/{student}', [StudentController::class, 'destroy']);

        // Enrollment Update & Removal
        Route::put('/enrollments/{enrollment}', [EnrollmentController::class, 'update']);
        Route::delete('/enrollments/{enrollment}', [EnrollmentController::class, 'destroy']);
    });
});