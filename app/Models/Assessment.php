<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Assessment extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'group_id',
        'group_scope',
        'assessment_type_id',
        'title',
        'description',
        'scheduled_at',
        'due_at',
        'attendance_schedule',
        'total_mark',
        'pass_mark',
        'is_active',
        'course_finished_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'due_at' => 'datetime',
            'attendance_schedule' => 'array',
            'total_mark' => 'decimal:2',
            'pass_mark' => 'decimal:2',
            'is_active' => 'boolean',
            'course_finished_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function groupDetails(): HasMany
    {
        return $this->hasMany(AssessmentGroup::class);
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class, 'assessment_groups')->withTimestamps();
    }

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(AssessmentType::class, 'assessment_type_id');
    }

    public function progressionLevels(): HasMany
    {
        return $this->hasMany(LearningProgressionLevel::class, 'final_assessment_id');
    }
}
