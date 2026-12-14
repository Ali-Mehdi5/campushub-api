<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // Admin issues Student Registration Number & Password
    public function createStudentAccount(Request $request)
    {
        $validated = $request->validate([
            'name' => 'nullable|string|max:100',
            'registration_number' => 'required|string|max:50|unique:users,registration_number',
            'password' => 'required|string|min:6',
        ]);

        $user = User::create([
            'name' => $validated['name'] ?? $validated['registration_number'],
            'registration_number' => $validated['registration_number'],
            'password' => $validated['password'],
            'role' => 'student',
            'is_authorized' => true,
        ]);

        return response()->json([
            'message' => 'Student portal account created successfully!',
            'user' => $user,
        ], 201);
    }

    // Admin issues Teacher Authorization Number & Password
    public function createTeacherAccount(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'authorization_number' => 'required|string|max:50|unique:users,registration_number',
            'password' => 'required|string|min:6',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'registration_number' => $validated['authorization_number'],
            'password' => $validated['password'],
            'role' => 'teacher',
            'is_authorized' => true,
        ]);

        return response()->json([
            'message' => 'Teacher Authorization Number & Password issued successfully!',
            'user' => $user,
        ], 201);
    }

    // Unified Login for Student, Teacher, and Admin
    public function login(Request $request)
    {
        $request->validate([
            'login_id' => 'required|string',
            'password' => 'required|string',
            'portal_role' => 'nullable|in:student,teacher,admin',
        ]);

        $loginId = trim($request->login_id);

        $user = User::where('email', $loginId)
            ->orWhere('registration_number', $loginId)
            ->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'login_id' => ['Invalid ID / Email or Password.'],
            ]);
        }

        if ($request->filled('portal_role') && $user->role !== $request->portal_role) {
            throw ValidationException::withMessages([
                'login_id' => ["This account is not authorized for the {$request->portal_role} portal."],
            ]);
        }

        if (! $user->is_authorized) {
            return response()->json([
                'message' => 'Your portal authorization has been revoked by the school administration.',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => $user->load('student.department'),
            'token' => $token,
        ]);
    }

    // Change Password (Student, Teacher, Admin)
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6|confirmed',
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'Current password is incorrect.',
            ], 422);
        }

        $user->update([
            'password' => $request->new_password,
        ]);

        return response()->json([
            'message' => 'Password changed successfully!',
        ]);
    }

    public function me(Request $request)
    {
        return response()->json($request->user()->load('student.department', 'student.courses'));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }
}