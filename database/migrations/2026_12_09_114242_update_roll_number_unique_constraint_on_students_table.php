<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            // Remove global unique constraint on roll_number
            $table->dropUnique(['roll_number']);

            // Make roll_number unique only within the same Class/Subject Group and Grade
            $table->unique(['department_id', 'semester', 'roll_number'], 'students_group_grade_roll_unique');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique('students_group_grade_roll_unique');
            $table->unique(['roll_number']);
        });
    }
};