<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_types', function (Blueprint $table): void {
            $table->string('grading_method')->default('manual');
        });
        Schema::table('assessments', function (Blueprint $table): void {
            $table->json('attendance_schedule')->nullable();
        });
        Schema::table('assessment_groups', function (Blueprint $table): void {
            $table->timestamp('attendance_finalized_at')->nullable();
        });
        Schema::create('assessment_attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_group_id')->constrained()->cascadeOnDelete();
            $table->date('session_date');
            $table->boolean('is_cancelled')->default(false);
            $table->json('marks');
            $table->timestamps();
            $table->unique(['assessment_group_id', 'session_date'], 'assessment_attendance_group_date_unique');
        });

        if (DB::table('assessment_types')->where('code', 'activity-attendance')->exists()) {
            return;
        }

        $typeId = DB::table('assessment_types')->insertGetId([
            'name' => 'Activity Attendance',
            'code' => 'activity-attendance',
            'grading_method' => 'attendance',
            'is_scored' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('point_types')->insertOrIgnore([
            'name' => 'Activity Attendance',
            'code' => 'activity-attendance-score',
            'category' => 'Assessment',
            'default_points' => 0,
            'allow_manual_entry' => false,
            'allow_negative' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pointTypeId = DB::table('point_types')->where('code', 'activity-attendance-score')->value('id');

        foreach ([
            ['Full attendance', 100, 100, 10, false],
            ['75% to 99.99%', 75, 99.99, 8, false],
            ['50% to 74.99%', 50, 74.99, 4, false],
            ['Below 50%', 0, 49.99, 0, true],
        ] as [$name, $from, $to, $points, $isFail]) {
            DB::table('assessment_score_bands')->insert([
                'assessment_type_id' => $typeId,
                'name' => $name,
                'from_mark' => $from,
                'to_mark' => $to,
                'point_type_id' => $pointTypeId,
                'points' => $points,
                'is_fail' => $isFail,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_attendance_sessions');
        Schema::table('assessment_groups', fn (Blueprint $table) => $table->dropColumn('attendance_finalized_at'));
        Schema::table('assessments', fn (Blueprint $table) => $table->dropColumn('attendance_schedule'));
        Schema::table('assessment_types', fn (Blueprint $table) => $table->dropColumn('grading_method'));
    }
};
