<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Dynamic Current Session Setting (2026 -> 2027 -> 2028...)
        if (! Schema::hasTable('school_settings')) {
            Schema::create('school_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->string('value');
                $table->timestamps();
            });

            DB::table('school_settings')->insert([
                'key' => 'current_session',
                'value' => '2026',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // 2. Add status & last_promoted_session to students
        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'status')) {
                $table->string('status', 20)->default('active')->after('semester'); // active | graduated
            }
            if (! Schema::hasColumn('students', 'current_session')) {
                $table->string('current_session', 10)->default('2026')->after('status');
            }
        });

        // 3. Add academic_session & is_archived to enrollments so old results stay safe for Student Portal
        Schema::table('enrollments', function (Blueprint $table) {
            if (! Schema::hasColumn('enrollments', 'academic_session')) {
                $table->string('academic_session', 10)->default('2026')->after('course_id');
            }
            if (! Schema::hasColumn('enrollments', 'is_archived')) {
                $table->boolean('is_archived')->default(false)->after('grade');
            }
        });

        // Update unique constraint on enrollments so a retained student can re-enroll in next session
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropUnique(['student_id', 'course_id']);
            $table->unique(['student_id', 'course_id', 'academic_session'], 'enrollments_student_course_session_unique');
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropUnique('enrollments_student_course_session_unique');
            $table->unique(['student_id', 'course_id']);
            $table->dropColumn(['academic_session', 'is_archived']);
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['status', 'current_session']);
        });

        Schema::dropIfExists('school_settings');
    }
};