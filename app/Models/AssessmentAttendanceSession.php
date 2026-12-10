<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssessmentAttendanceSession extends Model
{
    protected $fillable = ['session_date', 'is_cancelled', 'marks'];

    protected function casts(): array
    {
        return ['is_cancelled' => 'boolean', 'marks' => 'array'];
    }
}
