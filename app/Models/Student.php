<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    protected $fillable = [
        'user_id',
        'department_id',
        'roll_number',
        'semester',
        'status',
        'current_session',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function courses()
    {
        return $this->belongsToMany(Course::class, 'enrollments')
            ->withPivot(['id', 'grade', 'academic_session', 'is_archived'])
            ->wherePivot('is_archived', false)
            ->withTimestamps();
    }

    public function archivedCourses()
    {
        return $this->belongsToMany(Course::class, 'enrollments')
            ->withPivot(['id', 'grade', 'academic_session', 'is_archived'])
            ->wherePivot('is_archived', true)
            ->withTimestamps();
    }
}