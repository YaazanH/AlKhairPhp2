<?php

namespace App\Services;

use App\Models\ActivityExpense;
use App\Models\ActivityPayment;
use App\Models\ActivityRegistration;
use App\Models\AssessmentResult;
use App\Models\AttendanceStatus;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\GroupAttendanceDay;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MemorizationSession;
use App\Models\Payment;
use App\Models\PointTransaction;
use App\Models\QuranFinalTest;
use App\Models\QuranPartialTest;
use App\Models\Student;
use App\Models\StudentAttendanceDay;
use App\Models\StudentAttendanceRecord;
use App\Models\Teacher;
use App\Models\TeacherAttendanceRecord;
use App\Services\Landlord\CurrentModuleAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class ReportingService
{
    public function assessmentRows(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);

        return $this->scopedAssessmentResultsQuery($filters)
            ->with(['assessment.group.academicYear', 'assessment.group.course', 'assessment.type', 'enrollment.student', 'teacher'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (AssessmentResult $result) => [
                $result->assessment?->due_at?->format('d-m-Y'),
                $result->assessment?->group?->academicYear?->name,
                $result->assessment?->group?->name,
                $result->assessment?->group?->course?->name,
                $result->assessment?->title,
                $result->assessment?->type?->name,
                $result->enrollment?->student?->full_name ?? '',
                $result->score !== null ? (float) $result->score : null,
                $result->status,
                $result->attempt_no,
                trim(($result->teacher?->first_name ?? '').' '.($result->teacher?->last_name ?? '')),
                $result->notes,
            ])
            ->all();
    }

    public function attendanceRows(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);

        return $this->scopedStudentAttendanceRecordsQuery($filters)
            ->with(['attendanceDay.group.academicYear', 'attendanceDay.group.course', 'enrollment.student', 'student', 'studentAttendanceDay', 'status'])
            ->orderByDesc(
                GroupAttendanceDay::query()
                    ->select('attendance_date')
                    ->whereColumn('group_attendance_days.id', 'student_attendance_records.group_attendance_day_id')
                    ->limit(1),
            )
            ->orderByDesc('student_attendance_records.id')
            ->get()
            ->map(fn (StudentAttendanceRecord $record) => [
                ($record->attendanceDay?->attendance_date ?? $record->studentAttendanceDay?->attendance_date)?->format('d-m-Y'),
                $record->attendanceDay?->group?->academicYear?->name,
                $record->attendanceDay?->group?->name,
                $record->attendanceDay?->group?->course?->name,
                $record->enrollment?->student?->full_name ?? $record->student?->full_name ?? '',
                $record->status?->name,
                $record->status?->code,
                $record->notes,
            ])
            ->all();
    }

    public function overview(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);

        return Cache::remember(
            $this->overviewCacheKey($filters),
            now()->addSeconds((int) config('performance.report_cache_ttl_seconds', 30)),
            fn () => [
                'filters' => $filters,
                'headline' => $this->headline($filters),
                'attendance' => $this->attendance($filters),
                'assessments' => $this->assessments($filters),
                'memorization_leaderboard' => $this->memorizationLeaderboard($filters),
                'points_leaderboard' => $this->pointsLeaderboard($filters),
                'finance' => $this->finance($filters),
                'outstanding_invoices' => $this->outstandingInvoices($filters),
            ],
        );
    }

    public function memorizationRows(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);

        return $this->scopedMemorizationSessionsQuery($filters)
            ->with(['enrollment.group.academicYear', 'enrollment.group.course', 'student', 'teacher'])
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (MemorizationSession $session) => [
                $session->recorded_on?->format('d-m-Y'),
                $session->enrollment?->group?->academicYear?->name,
                $session->enrollment?->group?->name,
                $session->enrollment?->group?->course?->name,
                $session->student?->full_name ?? '',
                trim(($session->teacher?->first_name ?? '').' '.($session->teacher?->last_name ?? '')),
                $session->entry_type,
                $session->from_page,
                $session->to_page,
                $session->pages_count,
                $session->notes,
            ])
            ->all();
    }

    public function teacherAttendanceRows(array $filters): array
    {
        $teacherId = $filters['teacher_id'] ?? null;
        $filters = $this->normalizeFilters($filters);
        $courseId = $filters['course_id'];

        return app(AccessScopeService::class)->scopeTeacherAttendanceRecords(TeacherAttendanceRecord::query(), auth()->user())
            ->when($teacherId !== null, fn ($query) => $query->where('teacher_id', $teacherId))
            ->whereHas('attendanceDay', function (Builder $day) use ($filters) {
                $this->applyDateRange($day, 'attendance_date', $filters);
            })
            ->when($courseId, fn ($query) => $query->where(fn ($records) => $records
                ->where('archived_course_id', $courseId)
                ->orWhere(fn ($current) => $current->whereNull('archived_course_id')
                    ->whereHas('attendanceDay', fn ($day) => $day->where('course_id', $courseId)))))
            ->whereNotNull('attendance_status_id')
            ->with(['teacher', 'attendanceDay.course', 'archivedCourse', 'status'])
            ->orderBy('teacher_id')
            ->get()
            ->groupBy(fn ($record) => $record->teacher_id.':'.($record->archived_course_id ?? $record->attendanceDay->course_id))
            ->map(function ($records) {
                $first = $records->first();
                [$present, $absent] = $records->sortBy('attendanceDay.attendance_date')
                    ->partition(fn ($record) => $record->status->is_present);
                $dates = fn ($days) => $days->map(fn ($record) => $record->attendanceDay->attendance_date->format('d-m-Y')
                    .' ('.$record->status->name.')')->implode(', ');

                return [
                    trim($first->teacher->first_name.' '.$first->teacher->last_name),
                    ($first->archivedCourse ?? $first->attendanceDay->course)?->name,
                    $present->count(), $dates($present), $absent->count(), $dates($absent),
                    ceil(100 * $present->count() / $records->count()).'%',
                ];
            })->values()->all();
    }

    public function teacherMemorizationRows(array $filters): array
    {
        $teachers = app(AccessScopeService::class)->scopeTeachers(Teacher::query(), auth()->user())
            ->when(isset($filters['teacher_id']), fn ($query) => $query->whereKey($filters['teacher_id']));

        return $this->scopedMemorizationSessionsQuery($this->normalizeFilters($filters))
            ->whereIn('teacher_id', $teachers->select('id'))
            ->where('entry_type', 'new')
            ->with(['teacher', 'student', 'enrollment.group.course', 'pages'])
            ->orderBy('teacher_id')->orderBy('student_id')->orderBy('recorded_on')
            ->get()
            ->groupBy('teacher_id')
            ->flatMap(function ($sessions) {
                $total = $sessions->sum('pages_count');

                return $sessions->map(function ($session) use ($total) {
                    $group = $session->enrollment?->group;
                    $pages = $session->pages->pluck('page_no')->sort()->implode(', ');

                    return [
                        trim($session->teacher->first_name.' '.$session->teacher->last_name),
                        $total, $group?->course?->name, $group?->name, $session->student?->full_name,
                        $session->recorded_on->format('d-m-Y'),
                        $pages ?: $session->from_page.'–'.$session->to_page,
                        $session->pages_count,
                    ];
                });
            })->all();
    }

    public function pointRows(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);

        return $this->scopedPointTransactionsQuery($filters)
            ->with(['enrollment.group.academicYear', 'enrollment.group.course', 'pointType', 'policy', 'student'])
            ->orderByDesc('entered_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PointTransaction $transaction) => [
                $transaction->entered_at?->format('d-m-Y H:i'),
                $transaction->enrollment?->group?->academicYear?->name,
                $transaction->enrollment?->group?->name,
                $transaction->enrollment?->group?->course?->name,
                $transaction->student?->full_name ?? '',
                $transaction->pointType?->name,
                $transaction->policy?->name,
                $transaction->source_type,
                $transaction->points,
                $transaction->notes,
            ])
            ->all();
    }

    public function studentActivitySummary(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);
        $enrollments = $this->scopedEnrollmentsQuery($filters)
            ->with(['group.academicYear', 'group.course', 'student.quranCurrentJuz'])
            ->orderBy(
                Group::query()
                    ->select('name')
                    ->whereColumn('groups.id', 'enrollments.group_id')
                    ->limit(1),
            )
            ->orderBy(
                Student::query()
                    ->select('first_name')
                    ->whereColumn('students.id', 'enrollments.student_id')
                    ->limit(1),
            )
            ->orderBy(
                Student::query()
                    ->select('last_name')
                    ->whereColumn('students.id', 'enrollments.student_id')
                    ->limit(1),
            )
            ->get();

        $enrollmentIds = $enrollments->pluck('id');

        $memorizedPages = $this->scopedMemorizationSessionsQuery($filters)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->selectRaw('enrollment_id, SUM(pages_count) as total_pages')
            ->groupBy('enrollment_id')
            ->pluck('total_pages', 'enrollment_id');

        $points = $this->scopedPointTransactionsQuery($filters)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->selectRaw('enrollment_id, SUM(points) as total_points')
            ->groupBy('enrollment_id')
            ->pluck('total_points', 'enrollment_id');

        $attendanceCounts = $this->scopedStudentAttendanceRecordsQuery($filters)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->join('attendance_statuses', 'attendance_statuses.id', '=', 'student_attendance_records.attendance_status_id')
            ->selectRaw('student_attendance_records.enrollment_id')
            ->selectRaw('SUM(CASE WHEN attendance_statuses.is_present = 1 THEN 1 ELSE 0 END) as attended_days')
            ->selectRaw('SUM(CASE WHEN attendance_statuses.is_present = 1 THEN 0 ELSE 1 END) as absent_days')
            ->groupBy('student_attendance_records.enrollment_id')
            ->get()
            ->keyBy('enrollment_id');

        $passedFinalTests = app(AccessScopeService::class)
            ->scopeQuranFinalTests(QuranFinalTest::query(), auth()->user())
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('status', 'passed')
            ->tap(fn (Builder $query) => $this->applyDateRange($query, 'passed_on', $filters))
            ->selectRaw('enrollment_id, COUNT(*) as total_tests')
            ->groupBy('enrollment_id')
            ->pluck('total_tests', 'enrollment_id');

        $latestPartialTests = app(AccessScopeService::class)
            ->scopeQuranPartialTests(QuranPartialTest::query(), auth()->user())
            ->with('parts')
            ->whereIn('enrollment_id', $enrollmentIds)
            ->latest('id')
            ->get()
            ->unique('enrollment_id')
            ->keyBy('enrollment_id');

        return $enrollments
            ->map(function (Enrollment $enrollment) use ($attendanceCounts, $latestPartialTests, $memorizedPages, $passedFinalTests, $points) {
                $attendance = $attendanceCounts->get($enrollment->id);
                $latestPartialTest = $latestPartialTests->get($enrollment->id);

                return [
                    'academic_year' => $enrollment->group?->academicYear?->name,
                    'absent_days' => (int) ($attendance?->absent_days ?? 0),
                    'attended_days' => (int) ($attendance?->attended_days ?? 0),
                    'course' => $enrollment->group?->course?->name,
                    'enrollment_id' => $enrollment->id,
                    'group' => $enrollment->group?->name,
                    'current_juz' => $enrollment->student?->quranCurrentJuz?->juz_number,
                    'latest_partial_quarters' => $latestPartialTest?->parts->where('status', 'passed')->count() ?? 0,
                    'memorized_pages' => (int) ($memorizedPages[$enrollment->id] ?? 0),
                    'points' => (int) ($points[$enrollment->id] ?? 0),
                    'passed_final_tests' => (int) ($passedFinalTests[$enrollment->id] ?? 0),
                    'student_id' => $enrollment->student_id,
                    'student_name' => $enrollment->student?->full_name ?? '',
                ];
            })
            ->values()
            ->all();
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} [headers, rows]; columns of disabled tenant modules are dropped. */
    public function studentActivitySummaryExport(array $filters = []): array
    {
        $modules = app(CurrentModuleAccess::class);
        $columns = collect([
            ['Student', null, fn (array $row) => $row['student_name']],
            ['Current Juz', 'memorization', fn (array $row) => $row['current_juz']],
            ['Memorised Pages', 'memorization', fn (array $row) => $row['memorized_pages']],
            ['Latest Partial Saber', 'quran_tests', fn (array $row) => $row['latest_partial_quarters'].'/4'],
            ['Passed Final Tests', 'quran_tests', fn (array $row) => $row['passed_final_tests']],
            ['Attended Days', 'student_attendance', fn (array $row) => $row['attended_days']],
            ['Absent Days', 'student_attendance', fn (array $row) => $row['absent_days']],
            ['Points', 'points_rewards', fn (array $row) => $row['points']],
            ['Group', null, fn (array $row) => $row['group']],
            ['Course', null, fn (array $row) => $row['course']],
            ['Academic Year', null, fn (array $row) => $row['academic_year']],
        ])->filter(fn (array $column) => $column[1] === null || $modules->enabled($column[1]))->values();

        return [
            $columns->pluck(0)->all(),
            collect($this->studentActivitySummary($filters))
                ->map(fn (array $row) => $columns->map(fn (array $column) => $column[2]($row))->all())
                ->all(),
        ];
    }

    public function studentActivityAverageAttendance(array $filters = []): float
    {
        return (float) $this->attendance($this->normalizeFilters($filters))['average_present_per_day'];
    }

    public function studentQuranTestSummary(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);
        $enrollments = $this->scopedEnrollmentsQuery($filters)
            ->with(['group.academicYear', 'group.course', 'student'])
            ->orderBy(
                Group::query()->select('name')->whereColumn('groups.id', 'enrollments.group_id')->limit(1),
            )
            ->orderBy(
                Student::query()->select('first_name')->whereColumn('students.id', 'enrollments.student_id')->limit(1),
            )
            ->orderBy(
                Student::query()->select('last_name')->whereColumn('students.id', 'enrollments.student_id')->limit(1),
            )
            ->get();

        $enrollmentIds = $enrollments->pluck('id');
        $accessScope = app(AccessScopeService::class);

        $partialCounts = $accessScope
            ->scopeQuranPartialTests(QuranPartialTest::query(), auth()->user())
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('status', 'passed')
            ->has('parts', '=', 4)
            ->whereDoesntHave('parts', fn (Builder $query) => $query->where('status', '!=', 'passed'))
            ->tap(fn (Builder $query) => $this->applyDateRange($query, 'passed_on', $filters))
            ->selectRaw('enrollment_id, COUNT(*) as total_tests')
            ->groupBy('enrollment_id')
            ->pluck('total_tests', 'enrollment_id');

        $finalCounts = $accessScope
            ->scopeQuranFinalTests(QuranFinalTest::query(), auth()->user())
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('status', 'passed')
            ->tap(fn (Builder $query) => $this->applyDateRange($query, 'passed_on', $filters))
            ->selectRaw('enrollment_id, COUNT(*) as total_tests')
            ->groupBy('enrollment_id')
            ->pluck('total_tests', 'enrollment_id');

        return $enrollments
            ->map(function (Enrollment $enrollment) use ($finalCounts, $partialCounts): array {
                $partialTests = (int) ($partialCounts[$enrollment->id] ?? 0);
                $finalTests = (int) ($finalCounts[$enrollment->id] ?? 0);

                return [
                    'academic_year' => $enrollment->group?->academicYear?->name,
                    'course' => $enrollment->group?->course?->name,
                    'enrollment_id' => $enrollment->id,
                    'final_tests' => $finalTests,
                    'group' => $enrollment->group?->name,
                    'partial_tests' => $partialTests,
                    'student_id' => $enrollment->student_id,
                    'student_name' => $enrollment->student?->full_name ?? '',
                ];
            })
            ->values()
            ->all();
    }

    public function studentQuranTestSummaryRows(array $filters = []): array
    {
        return collect($this->studentQuranTestSummary($filters))
            ->map(fn (array $row) => [
                $row['student_name'],
                $row['partial_tests'],
                $row['final_tests'],
                $row['group'],
                $row['course'],
                $row['academic_year'],
            ])
            ->all();
    }

    protected function assessments(array $filters): array
    {
        $resultsQuery = $this->scopedAssessmentResultsQuery($filters);

        return [
            'results_recorded' => (clone $resultsQuery)->count(),
            'passed' => (clone $resultsQuery)->where('status', 'passed')->count(),
            'failed' => (clone $resultsQuery)->where('status', 'failed')->count(),
            'average_score' => $this->decimal((clone $resultsQuery)->where('status', '!=', 'absent')->avg('score')),
        ];
    }

    protected function attendance(array $filters): array
    {
        if (! app(CurrentModuleAccess::class)->enabled('student_attendance')) {
            return [
                'average_present_per_day' => 0.0,
                'days_recorded' => 0,
                'present_count' => 0,
                'selected_day_present_count' => null,
                'single_date_selected' => false,
                'breakdown' => [],
            ];
        }

        $recordsQuery = $this->scopedStudentAttendanceRecordsQuery($filters);
        if (app(CurrentModuleAccess::class)->enabled('classes')) {
            $daysRecorded = $this->scopedAttendanceDaysQuery($filters)->distinct()->count('attendance_date');
        } else {
            $daysQuery = app(AccessScopeService::class)->scopeStudentAttendanceDays(StudentAttendanceDay::query(), auth()->user())
                ->where('scope', 'center');
            $this->applyDateRange($daysQuery, 'attendance_date', $filters);
            $daysRecorded = $daysQuery->distinct()->count('attendance_date');
        }
        $singleDateSelected = $filters['date_from'] && $filters['date_from'] === $filters['date_to'];
        $presentCount = (clone $recordsQuery)
            ->whereHas('status', fn (Builder $query) => $query->where('is_present', true))
            ->count();
        $statusCounts = (clone $recordsQuery)
            ->selectRaw('attendance_status_id, COUNT(*) as total')
            ->groupBy('attendance_status_id')
            ->pluck('total', 'attendance_status_id');

        $statuses = AttendanceStatus::query()
            ->whereIn('scope', ['student', 'both'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return [
            'average_present_per_day' => $daysRecorded > 0 ? (float) ceil($presentCount / $daysRecorded) : 0.0,
            'days_recorded' => $daysRecorded,
            'present_count' => $presentCount,
            'selected_day_present_count' => $filters['date_from'] && $filters['date_from'] === $filters['date_to']
                ? $presentCount
                : null,
            'single_date_selected' => (bool) $singleDateSelected,
            'breakdown' => $statuses
                ->map(fn (AttendanceStatus $status) => [
                    'code' => $status->code,
                    'count' => $singleDateSelected
                        ? (int) ($statusCounts[$status->id] ?? 0)
                        : ($daysRecorded > 0 ? (float) ceil(((int) ($statusCounts[$status->id] ?? 0)) / $daysRecorded) : 0.0),
                    'name' => $status->name,
                ])
                ->values()
                ->all(),
        ];
    }

    protected function finance(array $filters): array
    {
        $invoiceBilled = $this->decimal($this->scopedInvoiceItemsQuery($filters)->sum('amount'));
        $invoiceCollected = $this->decimal($this->scopedInvoicePaymentsQuery($filters)->sum('amount'));
        $activityExpected = $this->decimal($this->scopedActivityRegistrationsQuery($filters)->sum('fee_amount'));
        $activityCollected = $this->decimal($this->scopedActivityPaymentsQuery($filters)->sum('amount'));
        $activityExpenses = $this->decimal($this->scopedActivityExpensesQuery($filters)->sum('amount'));

        return [
            'activity_collected' => $activityCollected,
            'activity_expenses' => $activityExpenses,
            'activity_expected' => $activityExpected,
            'activity_net' => $this->decimal($activityCollected - $activityExpenses),
            'invoice_billed' => $invoiceBilled,
            'invoice_collected' => $invoiceCollected,
        ];
    }

    protected function headline(array $filters): array
    {
        $access = app(CurrentModuleAccess::class);

        return [
            'active_enrollments' => $access->enabled('classes') ? $this->scopedEnrollmentsQuery($filters)->where('status', 'active')->count() : 0,
            'cash_collected' => $this->decimal(
                $this->scopedInvoicePaymentsQuery($filters)->sum('amount')
                + $this->scopedActivityPaymentsQuery($filters)->sum('amount')
            ),
            'invoiced_amount' => $this->decimal($this->scopedInvoiceItemsQuery($filters)->sum('amount')),
            'memorized_pages' => $access->enabled('memorization') ? (int) $this->scopedMemorizationSessionsQuery($filters)->sum('pages_count') : 0,
            'net_points' => $access->enabled('points_rewards') ? (int) $this->scopedPointTransactionsQuery($filters)->sum('points') : 0,
            'students_in_scope' => $access->enabled('students') ? $this->scopedStudentsQuery($filters)->count() : 0,
        ];
    }

    protected function memorizationLeaderboard(array $filters): array
    {
        $rows = $this->scopedMemorizationSessionsQuery($filters)
            ->selectRaw('student_id, SUM(pages_count) as total_pages, COUNT(*) as sessions_count')
            ->groupBy('student_id')
            ->orderByDesc('total_pages')
            ->orderByDesc('sessions_count')
            ->limit(5)
            ->get();

        $students = Student::query()
            ->whereIn('id', $rows->pluck('student_id'))
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        return $rows->map(function ($row) use ($students) {
            $student = $students->get($row->student_id);

            return [
                'pages' => (int) $row->total_pages,
                'sessions' => (int) $row->sessions_count,
                'student_id' => (int) $row->student_id,
                'student_name' => $student?->full_name ?? '',
            ];
        })->values()->all();
    }

    protected function normalizeFilters(array $filters): array
    {
        return [
            'academic_year_id' => $this->normalizeNullableInteger($filters['academic_year_id'] ?? null),
            'course_id' => $this->normalizeNullableInteger($filters['course_id'] ?? null),
            'assessment_type_id' => $this->normalizeNullableInteger($filters['assessment_type_id'] ?? null),
            'date_from' => $this->normalizeNullableString($filters['date_from'] ?? null),
            'date_to' => $this->normalizeNullableString($filters['date_to'] ?? null),
            'group_id' => $this->normalizeNullableInteger($filters['group_id'] ?? null),
        ];
    }

    protected function outstandingInvoices(array $filters): array
    {
        $invoices = $this->scopedInvoicesQuery($filters)
            ->with('parentProfile')
            ->withSum(['payments as paid_total' => fn (Builder $query) => $query->whereNull('voided_at')], 'amount')
            ->get();

        return $invoices
            ->map(function (Invoice $invoice) {
                $paidTotal = $this->decimal($invoice->paid_total);
                $balance = $this->decimal(((float) $invoice->total) - $paidTotal);

                return [
                    'balance' => $balance,
                    'invoice_no' => $invoice->invoice_no,
                    'issue_date' => $invoice->issue_date?->format('d-m-Y'),
                    'parent_name' => $invoice->parentProfile?->father_name ?: 'Unknown parent',
                    'status' => $invoice->status,
                ];
            })
            ->filter(fn (array $invoice) => $invoice['balance'] > 0)
            ->sortByDesc('balance')
            ->take(5)
            ->values()
            ->all();
    }

    protected function pointsLeaderboard(array $filters): array
    {
        $rows = $this->scopedPointTransactionsQuery($filters)
            ->whereNotNull('student_id')
            ->selectRaw('student_id, SUM(points) as net_points, COUNT(*) as transaction_count')
            ->groupBy('student_id')
            ->orderByDesc('net_points')
            ->orderByDesc('transaction_count')
            ->limit(5)
            ->get();

        $students = Student::query()
            ->whereIn('id', $rows->pluck('student_id'))
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        return $rows->map(function ($row) use ($students) {
            $student = $students->get($row->student_id);

            return [
                'net_points' => (int) $row->net_points,
                'student_id' => (int) $row->student_id,
                'student_name' => $student?->full_name ?? '',
                'transactions' => (int) $row->transaction_count,
            ];
        })->values()->all();
    }

    protected function scopedActivityExpensesQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeActivityExpenses(ActivityExpense::query(), auth()->user());

        $this->applyDateRange($query, 'spent_on', $filters);
        $this->applyActivityGroupScope($query, $filters);

        return $query;
    }

    protected function scopedActivityPaymentsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)
            ->scopeActivityPayments(ActivityPayment::query(), auth()->user())
            ->whereNull('voided_at');

        $this->applyDateRange($query, 'paid_at', $filters);

        $query->whereHas('registration.activity', function (Builder $builder) use ($filters) {
            $this->applyActivityScope($builder, $filters);
        });

        return $query;
    }

    protected function scopedActivityRegistrationsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeActivityRegistrations(ActivityRegistration::query(), auth()->user());

        $this->applyActivityRegistrationScope($query, $filters, includeDateRange: true);

        return $query;
    }

    protected function scopedAssessmentResultsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeAssessmentResults(AssessmentResult::query(), auth()->user());

        $query->whereHas('assessment', function (Builder $builder) use ($filters) {
            $this->applyDateRange($builder, 'due_at', $filters);

            if ($filters['assessment_type_id']) {
                $builder->where('assessment_type_id', $filters['assessment_type_id']);
            }

            if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
                $builder->where(function (Builder $assessmentBuilder) use ($filters) {
                    $assessmentBuilder
                        ->whereHas('group', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters))
                        ->orWhereHas('groups', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters));
                });
            }
        });

        return $query;
    }

    protected function scopedAttendanceDaysQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeGroupAttendanceDays(GroupAttendanceDay::query(), auth()->user());

        $this->applyDateRange($query, 'attendance_date', $filters);

        if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
            $query->whereHas('group', fn (Builder $builder) => $this->applyGroupScope($builder, $filters));
        }

        return $query;
    }

    protected function scopedEnrollmentsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeEnrollments(Enrollment::query(), auth()->user());

        $this->applyEnrollmentScope($query, $filters);

        return $query;
    }

    protected function scopedInvoiceItemsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeInvoiceItems(InvoiceItem::query(), auth()->user());

        $query->whereHas('invoice', fn (Builder $builder) => $this->applyDateRange($builder, 'issue_date', $filters));
        $this->applyInvoiceItemScope($query, $filters);

        return $query;
    }

    protected function scopedInvoicePaymentsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)
            ->scopePayments(Payment::query(), auth()->user())
            ->whereNull('voided_at');

        $this->applyDateRange($query, 'paid_at', $filters);

        if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
            $query->whereHas('invoice.items', fn (Builder $builder) => $this->applyInvoiceItemScope($builder, $filters));
        }

        return $query;
    }

    protected function scopedInvoicesQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeInvoices(Invoice::query(), auth()->user());

        $this->applyDateRange($query, 'issue_date', $filters);

        if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
            $query->whereHas('items', fn (Builder $builder) => $this->applyInvoiceItemScope($builder, $filters));
        }

        return $query;
    }

    protected function scopedMemorizationSessionsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeMemorizationSessions(MemorizationSession::query(), auth()->user());

        $this->applyDateRange($query, 'recorded_on', $filters);
        $this->applyEnrollmentRelationshipScope($query, $filters);

        return $query;
    }

    protected function scopedPointTransactionsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)
            ->scopePointTransactions(PointTransaction::query(), auth()->user())
            ->effectiveActive();

        $this->applyDateRange($query, 'entered_at', $filters);
        $this->applyEnrollmentRelationshipScope($query, $filters);

        return $query;
    }

    protected function scopedStudentsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeStudents(Student::query(), auth()->user());

        if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
            $query->whereHas('enrollments.group', fn (Builder $builder) => $this->applyGroupScope($builder, $filters));
        }

        return $query;
    }

    protected function scopedStudentAttendanceRecordsQuery(array $filters): Builder
    {
        $query = app(AccessScopeService::class)->scopeStudentAttendanceRecords(StudentAttendanceRecord::query(), auth()->user());

        if (! app(CurrentModuleAccess::class)->enabled('classes')) {
            $query->whereNotNull('student_attendance_day_id');
        }

        $query->where(function (Builder $recordQuery) use ($filters): void {
            $recordQuery
                ->whereHas('attendanceDay', function (Builder $builder) use ($filters): void {
                    $this->applyDateRange($builder, 'attendance_date', $filters);
                })
                ->orWhereHas('studentAttendanceDay', function (Builder $builder) use ($filters): void {
                    $this->applyDateRange($builder, 'attendance_date', $filters);
                });
        });

        if ($filters['group_id'] || $filters['academic_year_id'] || $filters['course_id']) {
            $query->whereHas('attendanceDay.group', fn (Builder $builder) => $this->applyGroupScope($builder, $filters));
        }

        return $query;
    }

    protected function applyActivityGroupScope(Builder $query, array $filters): void
    {
        if (! $filters['group_id'] && ! $filters['academic_year_id'] && ! $filters['course_id']) {
            return;
        }

        $query->whereHas('activity', fn (Builder $builder) => $this->applyActivityScope($builder, $filters));
    }

    protected function applyActivityRegistrationScope(Builder $query, array $filters, bool $includeDateRange = false): void
    {
        $query->whereHas('activity', fn (Builder $builder) => $this->applyActivityScope($builder, $filters, $includeDateRange));
    }

    protected function applyActivityScope(Builder $query, array $filters, bool $includeDateRange = false): void
    {
        if ($includeDateRange) {
            $this->applyDateRange($query, 'activity_date', $filters);
        }

        if (! $filters['group_id'] && ! $filters['academic_year_id'] && ! $filters['course_id']) {
            return;
        }

        $query->where(function (Builder $activityBuilder) use ($filters) {
            $activityBuilder
                ->whereHas('group', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters))
                ->orWhereHas('targetGroups', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters));
        });
    }

    protected function applyDateRange(Builder $query, string $column, array $filters): void
    {
        if ($filters['date_from']) {
            $query->whereDate($column, '>=', $filters['date_from']);
        }

        if ($filters['date_to']) {
            $query->whereDate($column, '<=', $filters['date_to']);
        }
    }

    protected function applyEnrollmentRelationshipScope(Builder $query, array $filters): void
    {
        if (! $filters['group_id'] && ! $filters['academic_year_id'] && ! $filters['course_id']) {
            return;
        }

        $query->whereHas('enrollment.group', fn (Builder $builder) => $this->applyGroupScope($builder, $filters));
    }

    protected function applyEnrollmentScope(Builder $query, array $filters): void
    {
        if (! $filters['group_id'] && ! $filters['academic_year_id'] && ! $filters['course_id']) {
            return;
        }

        $query->whereHas('group', fn (Builder $builder) => $this->applyGroupScope($builder, $filters));
    }

    protected function applyGroupScope(Builder $query, array $filters): void
    {
        if ($filters['group_id']) {
            $query->whereKey($filters['group_id']);
        }

        if ($filters['academic_year_id']) {
            $query->where('academic_year_id', $filters['academic_year_id']);
        }

        if ($filters['course_id']) {
            $query->where('course_id', $filters['course_id']);
        }
    }

    protected function applyInvoiceItemScope(Builder $query, array $filters): void
    {
        if (! $filters['group_id'] && ! $filters['academic_year_id'] && ! $filters['course_id']) {
            return;
        }

        $query->where(function (Builder $builder) use ($filters) {
            $builder
                ->whereHas('enrollment.group', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters))
                ->orWhereHas('activity.group', fn (Builder $groupBuilder) => $this->applyGroupScope($groupBuilder, $filters));
        });
    }

    protected function decimal(mixed $value): float
    {
        return round((float) ($value ?? 0), 2);
    }

    protected function overviewCacheKey(array $filters): string
    {
        $user = auth()->user();

        return 'reports.overview.'.md5(json_encode([
            'filters' => $filters,
            'locale' => app()->getLocale(),
            'modules' => collect(['classes', 'student_attendance', 'memorization', 'points_rewards'])
                ->mapWithKeys(fn (string $module) => [$module => app(CurrentModuleAccess::class)->enabled($module)])
                ->all(),
            'roles' => $user?->getRoleNames()->values()->all() ?? [],
            'user_id' => $user?->id,
        ]));
    }

    protected function normalizeNullableInteger(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = collect($value)
                ->filter(fn (mixed $item) => $item !== null && $item !== '')
                ->first();
        }

        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    protected function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
