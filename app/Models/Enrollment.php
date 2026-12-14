<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Enrollment extends Model
{
    protected $fillable = ['student_id', 'course_id', 'academic_session', 'grade', 'is_archived'];

    protected $casts = [
        'is_archived' => 'boolean',
    ];
    public function student()   
    {
        return $this->belongsTo(Student::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }
}