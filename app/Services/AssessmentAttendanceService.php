<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentAttendanceSession;
use App\Models\AssessmentGroup;
use App\Models\Enrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AssessmentAttendanceService
{
    public function __construct(private AssessmentService $assessments, private PointLedgerService $ledger) {}

    public function dates(array $schedule): array
    {
        $day = Carbon::createFromFormat('!Y-m-d', $schedule['starts_on']);
        $lastDay = Carbon::createFromFormat('!Y-m-d', $schedule['ends_on']);
        $dates = [];

        for (; $day->lte($lastDay); $day->addDay()) {
            if ($schedule['frequency'] === 'daily' || in_array($day->isoWeekday(), $schedule['weekdays'], true)) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    public function enrollments(AssessmentGroup $group): Collection
    {
        return $this->enrollmentsForGroups($group->assessment, [$group->group_id]);
    }

    public function enrollmentsForGroups(Assessment $assessment, array $groupIds): Collection
    {
        return Enrollment::query()->with('student')
            ->whereIn('group_id', $groupIds)
            ->whereDate('enrolled_at', '<=', $assessment->attendance_schedule['ends_on'])
            ->where(fn ($query) => $query->whereIn('status', ['active', 'completed'])->orWhereNotNull('left_at'))
            ->get()->sortBy('student.full_name')->values();
    }

    public function eligibleOn(Enrollment $enrollment, string $date): bool
    {
        $leftAt = $enrollment->course_finished_at ? $enrollment->course_finished_previous_left_at : $enrollment->left_at;

        return $enrollment->enrolled_at !== null && $enrollment->enrolled_at->toDateString() <= $date
            && ($leftAt === null || $leftAt->toDateString() >= $date);
    }

    public function summaries(Collection $enrollments, array $dates, Collection $sessions): array
    {
        $today = today()->toDateString();
        $marksByDate = [];
        foreach ($dates as $date) {
            $session = $sessions->get($date);
            if (in_array($this->sessionStatus($date, $session, $today), ['open', 'saved_sheet'], true)) {
                $marksByDate[$date] = $session?->marks ?? [];
            }
        }

        return $enrollments->mapWithKeys(function (Enrollment $enrollment) use ($marksByDate): array {
            $present = $held = 0;
            foreach ($marksByDate as $date => $marks) {
                if (! $this->eligibleOn($enrollment, $date)) {
                    continue;
                }

                $held++;
                $present += (int) (($marks[$enrollment->id] ?? null) === 'present');
            }

            return [$enrollment->id => [
                'present' => $present,
                'absent' => $held - $present,
                'score' => $held ? round(100 * $present / $held, 2) : null,
            ]];
        })->all();
    }

    public function sessionStatus(string $date, ?AssessmentAttendanceSession $session, string $today): string
    {
        return match (true) {
            (bool) $session?->is_cancelled => 'cancelled',
            // Earlier versions allowed saving attendance ahead of the scheduled date.
            ! empty($session?->marks) => 'saved_sheet',
            $date > $today => 'upcoming',
            default => 'open',
        };
    }

    public function saveSheet(AssessmentGroup $group, string $date, array $marks, bool $cancelled, ?int $teacherId): void
    {
        $group->attendanceSessions()->updateOrCreate(['session_date' => $date], [
            'marks' => $marks,
            'is_cancelled' => $cancelled,
        ]);

        if ($group->attendance_finalized_at) {
            $this->finalize($group, $teacherId);
        }
    }

    public function finalize(AssessmentGroup $group, ?int $teacherId): void
    {
        $assessment = $group->assessment;
        $dates = $this->dates($assessment->attendance_schedule);
        $sessions = $group->attendanceSessions()->get()->keyBy('session_date');
        $today = today()->toDateString();
        if (collect($dates)->contains(fn (string $date) => $this->sessionStatus($date, $sessions->get($date), $today) === 'upcoming')) {
            throw ValidationException::withMessages(['attendanceDate' => __('activity_attendance.incomplete')]);
        }

        $enrollments = $this->enrollments($group);
        $summaries = $this->summaries($enrollments, $dates, $sessions);
        foreach ($enrollments as $enrollment) {
            $this->syncResult($assessment, $enrollment, $summaries[$enrollment->id]['score'], $teacherId);
        }

        $group->attendance_finalized_at ??= now();
        $group->save();
    }

    private function syncResult(Assessment $assessment, Enrollment $enrollment, ?float $score, ?int $teacherId): void
    {
        $result = $assessment->results()->firstOrNew(['enrollment_id' => $enrollment->id]);
        if ($score === null) {
            if ($result->exists) {
                $this->ledger->voidSourceTransactions('assessment_result', $result->id, __('activity_attendance.recalculated'));
                $result->delete();
                $this->ledger->syncEnrollmentCaches($enrollment);
            }

            return;
        }

        $result->fill([
            'student_id' => $enrollment->student_id,
            'teacher_id' => $teacherId,
            'score' => $score,
            'status' => $this->assessments->statusForScore($assessment, $score),
            'attempt_no' => 1,
        ]);
        if ($result->isDirty(['score', 'status'])) {
            $result->save();
            $this->assessments->syncResultPoints($result);
        }
    }
}
