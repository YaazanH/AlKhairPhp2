<?php

use App\Livewire\Concerns\AuthorizesPermissions;
use App\Livewire\Concerns\AuthorizesTeacherAssignments;
use App\Models\Assessment;
use App\Models\AssessmentAttendanceSession;
use App\Models\AssessmentGroup;
use App\Models\AssessmentResult;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\PointTransaction;
use App\Services\AssessmentAttendanceService;
use App\Services\AssessmentService;
use App\Services\PointLedgerService;
use App\Services\Landlord\CurrentModuleAccess;
use App\Support\ArabicSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    use AuthorizesPermissions;
    use AuthorizesTeacherAssignments;

    public Assessment $currentAssessment;

    public array $result_scores = [];

    public array $result_statuses = [];

    public string $search = '';

    public string $resultStatusFilter = 'all';

    #[Locked]
    public ?int $selectedGroupId = null;

    public ?string $attendanceExportScope = null;

    public string $attendanceDate = '';

    #[Locked]
    public string $attendanceRevision = '';

    public string $quick_enrollment_id = '';

    public string $quick_score = '';

    public bool $showQuickResultModal = false;

    public string $sortField = 'student';

    public string $sortDirection = 'asc';

    #[Locked]
    public ?int $archiveCourseId = null;

    #[Locked]
    public bool $archiveReadOnly = false;

    protected array $sortableFields = [
        'score',
        'status',
        'student',
    ];

    public function mount(Assessment $assessment, ?int $archiveCourseId = null): void
    {
        $this->authorizePermission('assessment-results.view');
        $this->archiveCourseId = $archiveCourseId ?: (request()->integer('archive_course_id') ?: null);
        $this->archiveReadOnly = $this->archiveCourseId !== null;

        $assessmentQuery = Assessment::query()->with(['group.course', 'groups.course', 'type']);
        if ($this->archiveCourseId) {
            $assessmentQuery->where(fn ($query) => $query
                ->whereHas('group', fn ($group) => $group->where('course_id', $this->archiveCourseId))
                ->orWhereHas('groups', fn ($group) => $group->where('course_id', $this->archiveCourseId)));
        } else {
            $assessmentQuery
                ->whereNull('course_finished_at')
                ->whereDoesntHave('group.course', fn ($courseQuery) => $courseQuery->whereNotNull('finished_at'))
                ->whereDoesntHave('groups.course', fn ($courseQuery) => $courseQuery->whereNotNull('finished_at'));
        }
        $this->currentAssessment = $assessmentQuery->findOrFail($assessment->id);

        $this->authorizeTeacherAssessmentAccess($this->currentAssessment);
        $groupIds = $this->currentAssessment->attendance_schedule
            ? $this->assessmentGroups()->pluck('id')->all()
            : $this->assessmentGroupIds();

        if (count($groupIds) === 1) {
            $this->selectedGroupId = $groupIds[0];
        }

        if ($this->currentAssessment->attendance_schedule) {
            $this->loadAttendanceSheet();
        } else {
            $this->loadResults();
        }
    }

    public function with(): array
    {
        $groupIds = $this->assessmentGroupIds();
        $assessmentGroups = $this->assessmentGroups();
        $availableGroupIds = $this->scopeGroupsQuery(
            Group::query()->where('is_active', true)->whereHas('course', fn ($query) => $query->where('is_active', true))
        )->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
        $assessmentGroupIds = $assessmentGroups->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
        $usesAllGroups = $this->currentAssessment->group_scope === 'all'
            || ($this->currentAssessment->group_scope === null && $availableGroupIds->isNotEmpty() && $assessmentGroupIds->all() === $availableGroupIds->all());

        if ($this->selectedGroupId !== null && ! $assessmentGroups->contains('id', $this->selectedGroupId)) {
            $this->selectedGroupId = null;
        }

        if ($this->selectedGroupId === null && $assessmentGroups->count() === 1) {
            $this->selectedGroupId = (int) $assessmentGroups->first()->id;
            $this->loadAttendanceSheet();
        }

        $selectedGroup = $this->selectedGroupId
            ? $assessmentGroups->firstWhere('id', $this->selectedGroupId)
            : null;
        $enrollments = collect();

        if ($selectedGroup && ! $this->currentAssessment->attendance_schedule) {
            $enrollmentsQuery = Enrollment::query()
                ->with(['student', 'assessmentResults' => fn ($query) => $query->where('assessment_id', $this->currentAssessment->id)])
                ->where('group_id', $selectedGroup->id)
                ->whereIn('status', $this->archiveReadOnly ? ['active', 'completed'] : ['active'])
                ->when(filled($this->search), function ($query) {
                    ArabicSearch::whereAllTokens(
                        $query,
                        $this->search,
                        fn ($builder, string $token) => $builder->whereHas('student', fn ($studentQuery) => $studentQuery->whereMatchesSearchToken($token)),
                    );
                })
                ->when($this->resultStatusFilter !== 'all', function ($query) {
                    if ($this->resultStatusFilter === 'pending') {
                        $query->where(function ($builder) {
                            $builder
                                ->whereDoesntHave('assessmentResults', fn ($resultQuery) => $resultQuery->where('assessment_id', $this->currentAssessment->id))
                                ->orWhereHas('assessmentResults', fn ($resultQuery) => $resultQuery
                                    ->where('assessment_id', $this->currentAssessment->id)
                                    ->where('status', 'pending'));
                        });

                        return;
                    }

                    $query->whereHas('assessmentResults', fn ($resultQuery) => $resultQuery
                        ->where('assessment_id', $this->currentAssessment->id)
                        ->where('status', $this->resultStatusFilter));
                })
                ->orderBy('enrolled_at');
            $enrollments = $this->sortedEnrollments($enrollmentsQuery->get());
        }

        $quickEntryEnrollments = $this->currentAssessment->attendance_schedule ? collect() : Enrollment::query()
            ->with(['student', 'group.course'])
            ->whereIn('group_id', $assessmentGroups->pluck('id'))
            ->whereIn('status', $this->archiveReadOnly ? ['active', 'completed'] : ['active'])
            ->get()
            ->sortBy(fn (Enrollment $enrollment) => mb_strtolower((string) ($enrollment->student?->full_name ?? '')))
            ->values();

        $activityAttendance = $this->attendanceView($assessmentGroups->pluck('id')->all(), $selectedGroup);
        $canRecordAttendance = ! $this->archiveReadOnly && $this->canPermission('assessment-results.record');
        $canRecordScores = $canRecordAttendance && $this->canPermission('assessment-results.record-scores');
        $canEditActivitySheet = $selectedGroup && $activityAttendance !== []
            && ($activityAttendance['finalized'] ? $canRecordScores : $canRecordAttendance);
        $editableAttendanceGroupIds = $canRecordAttendance && $activityAttendance !== []
            ? $activityAttendance['groupViews']->reject(fn (array $group) => in_array($group['sessionStates'][$this->attendanceDate], ['upcoming', 'cancelled'], true)
                || ($group['finalized'] && ! $canRecordScores))->keys()
            : collect();
        if ($activityAttendance !== []) {
            $enrollments = $activityAttendance['eligible']
                ->filter(fn (Enrollment $enrollment) => blank($this->search) || ArabicSearch::matchesAllTokens($enrollment->student?->full_name ?? '', $this->search))
                ->filter(fn (Enrollment $enrollment) => $this->resultStatusFilter === 'all' || $this->resultStatusFilter === $activityAttendance['statuses'][$enrollment->id])
                ->sortBy(fn (Enrollment $enrollment) => match ($this->sortField) {
                    'score' => $activityAttendance['summaries'][$enrollment->id]['score'] ?? -1,
                    'status' => $activityAttendance['statuses'][$enrollment->id],
                    default => mb_strtolower($enrollment->student?->full_name ?? ''),
                }, descending: $this->sortDirection === 'desc')->values();
        }

        return [
            'assessmentRecord' => $this->currentAssessment->fresh(['group.course', 'groups.course', 'type']),
            'archiveCourse' => $this->archiveCourseId ? Course::query()->find($this->archiveCourseId) : null,
            'assessmentGroups' => $assessmentGroups,
            'usesAllGroups' => $usesAllGroups,
            'groupSummary' => match (true) {
                $assessmentGroups->isEmpty() => $this->currentAssessment->group?->name ?: __('workflow.common.not_available'),
                $usesAllGroups => __('crud.common.filters.all_groups'),
                $assessmentGroups->count() === 1 => $assessmentGroups->first()->name,
                default => trans_choice('counts.groups', $assessmentGroups->count(), ['count' => number_format($assessmentGroups->count())]),
            },
            'assessmentPointsByEnrollment' => $this->assessmentPointsByEnrollment(),
            'enrollments' => $enrollments,
            'quickEntryEnrollments' => $quickEntryEnrollments,
            'quickSelectedEnrollment' => filled($this->quick_enrollment_id)
                ? $quickEntryEnrollments->firstWhere('id', (int) $this->quick_enrollment_id)
                : null,
            'selectedGroup' => $selectedGroup,
            'assessmentAverage' => AssessmentResult::query()
                ->where('assessment_id', $this->currentAssessment->id)
                ->whereNotNull('score')
                ->avg('score'),
            'totalSavedResults' => $assessmentGroups->sum('assessment_results_count'),
            'totalPassedStudents' => $assessmentGroups->sum('assessment_passed_count'),
            'canRecordAssessmentScores' => $canRecordScores,
            'canRecordAttendance' => $canRecordAttendance,
            'canEditActivitySheet' => $canEditActivitySheet,
            'canCancelActivitySession' => $canEditActivitySheet && $this->canPermission('assessment-results.cancel-attendance-session'),
            'editableAttendanceGroupIds' => $editableAttendanceGroupIds,
            'attendanceGroupNames' => $assessmentGroups->pluck('name', 'id'),
            'activityAttendance' => $activityAttendance,
            'activityPointsEnabled' => $activityAttendance !== [] && app(CurrentModuleAccess::class)->enabled('points_rewards'),
            'groupPresentCounts' => $activityAttendance['groupPresentCounts'] ?? collect(),
        ];
    }

    public function selectGroup(int $groupId): void
    {
        if (! in_array($groupId, $this->assessmentGroupIds(), true)) {
            abort(404);
        }

        $group = Group::query()->findOrFail($groupId);
        $this->authorizeTeacherGroupAccess($group);

        $clearGroup = $this->currentAssessment->attendance_schedule && $this->selectedGroupId === $groupId;
        $this->changeSelectedGroup($clearGroup ? null : $groupId);
    }

    protected function changeSelectedGroup(?int $groupId): void
    {
        $this->selectedGroupId = $groupId;
        if ($this->currentAssessment->attendance_schedule) {
            $this->showQuickResultModal = false;
        }
        $this->search = '';
        $this->resultStatusFilter = 'all';
        $this->resetValidation();
        $this->loadAttendanceSheet();
    }

    public function closeAttendanceExport(): void
    {
        $this->attendanceExportScope = null;
    }

    public function updatedAttendanceDate(): void
    {
        $this->resetValidation();
        $this->resultStatusFilter = 'all';
        $this->loadAttendanceSheet();
    }

    public function openQuickAttendance(): void
    {
        $this->authorizePermission('assessment-results.record');
        abort_if($this->archiveReadOnly || ! $this->currentAssessment->attendance_schedule, 403);
        $this->authorizeTeacherAssessmentAccess($this->currentAssessment);
        $this->quick_enrollment_id = '';
        $this->showQuickResultModal = true;
        $this->js('window.scheduleAssessmentQuickScoreStudentFocus?.()');
    }

    public function markQuickAttendance(int $enrollmentId): void
    {
        $this->changeActivityMark($enrollmentId, 'present');
        $this->quick_enrollment_id = '';
        $this->dispatch('assessment-quick-score-saved');
    }

    public function markActivityAbsent(int $enrollmentId): void
    {
        $this->changeActivityMark($enrollmentId, 'absent');
    }

    protected function changeActivityMark(int $enrollmentId, string $mark): void
    {
        $groupId = (int) Enrollment::query()->whereKey($enrollmentId)->value('group_id');
        abort_if(! $groupId || ($this->selectedGroupId && $groupId !== $this->selectedGroupId), 404);

        $this->withAttendanceGroup(function (AssessmentGroup $group, AssessmentAttendanceService $service, ?int $teacherId) use ($enrollmentId, $mark): void {
            abort_unless(in_array($this->attendanceDate, $service->dates($group->assessment->attendance_schedule), true), 404);
            $enrollment = $service->enrollments($group)->firstWhere('id', $enrollmentId);
            abort_unless($enrollment && $service->eligibleOn($enrollment, $this->attendanceDate), 404);
            $session = $group->attendanceSessions()->where('session_date', $this->attendanceDate)->first();
            if ($session?->is_cancelled) {
                throw ValidationException::withMessages(['attendanceDate' => __('activity_attendance.cancelled')]);
            }
            if ($service->sessionStatus($this->attendanceDate, $session, today()->toDateString()) === 'upcoming') {
                throw ValidationException::withMessages(['attendanceDate' => __('activity_attendance.attendance_not_open')]);
            }

            $marks = $session?->marks ?? [];
            $marks[$enrollmentId] = $mark;
            $service->saveSheet($group, $this->attendanceDate, $marks, false, $teacherId);
        }, enrollmentGroupId: $groupId);

        $this->loadAttendanceSheet();
        session()->flash('status', __('activity_attendance.saved'));
    }

    public function finalizeAttendance(): void
    {
        $this->withAttendanceGroup(function (AssessmentGroup $group, AssessmentAttendanceService $service, ?int $teacherId): void {
            $service->finalize($group, $teacherId);
        }, finalizing: true);

        session()->flash('status', __('activity_attendance.finalized'));
    }

    public function toggleAttendanceCancellation(): void
    {
        $this->authorizePermission('assessment-results.cancel-attendance-session');
        $this->withAttendanceGroup(function (AssessmentGroup $group, AssessmentAttendanceService $service, ?int $teacherId): void {
            abort_unless(in_array($this->attendanceDate, $service->dates($group->assessment->attendance_schedule), true), 404);
            $session = $group->attendanceSessions()->where('session_date', $this->attendanceDate)->first();
            if ($this->attendanceRevision !== $this->attendanceRevisionFor($session)) {
                $this->loadAttendanceSheet();

                throw ValidationException::withMessages(['attendanceDate' => __('activity_attendance.stale')]);
            }

            $service->saveSheet($group, $this->attendanceDate, $session?->marks ?? [], ! $session?->is_cancelled, $teacherId);
        });

        $this->loadAttendanceSheet();
        $this->resultStatusFilter = 'all';
        session()->flash('status', __('activity_attendance.saved'));
    }

    protected function withAttendanceGroup(\Closure $callback, bool $finalizing = false, ?int $enrollmentGroupId = null): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('assessment-results.record');

        DB::transaction(function () use ($callback, $finalizing, $enrollmentGroupId): void {
            $assessment = Assessment::query()->lockForUpdate()->findOrFail($this->currentAssessment->id);
            $this->authorizeTeacherAssessmentAccess($assessment);
            abort_unless($assessment->attendance_schedule && ! $assessment->course_finished_at, 403);

            $groupDetail = $assessment->groupDetails()->with('group.course')->where('group_id', $enrollmentGroupId ?? $this->selectedGroupId)->firstOrFail();
            $this->authorizeTeacherGroupAccess($groupDetail->group);
            abort_if($groupDetail->group->course?->finished_at, 403);
            if ($finalizing || $groupDetail->attendance_finalized_at) {
                $this->authorizePermission('assessment-results.record-scores');
            }
            $groupDetail->setRelation('assessment', $assessment);
            $teacherId = auth()->user()?->teacherProfile?->id ?: $groupDetail->group->teacher_id;

            $callback($groupDetail, app(AssessmentAttendanceService::class), $teacherId);
        });
    }

    protected function loadAttendanceSheet(): void
    {
        if (! $this->currentAssessment->attendance_schedule) {
            return;
        }

        $dates = app(AssessmentAttendanceService::class)->dates($this->currentAssessment->attendance_schedule);
        if (! in_array($this->attendanceDate, $dates, true)) {
            $this->attendanceDate = collect($dates)->last(fn ($date) => $date <= today()->toDateString()) ?? ($dates[0] ?? '');
        }

        if (! $this->selectedGroupId) {
            $this->attendanceRevision = '';

            return;
        }

        $group = $this->currentAssessment->groupDetails()->with('group')->where('group_id', $this->selectedGroupId)->firstOrFail();
        $this->authorizeTeacherGroupAccess($group->group);
        $session = $group->attendanceSessions()->where('session_date', $this->attendanceDate)->first();
        $this->attendanceRevision = $this->attendanceRevisionFor($session);
    }

    protected function attendanceRevisionFor(?AssessmentAttendanceSession $session): string
    {
        return hash('sha256', json_encode([$this->selectedGroupId, $this->attendanceDate, $session?->is_cancelled, $session?->marks]));
    }

    protected function attendanceView(array $scopeGroupIds, ?Group $selectedGroup): array
    {
        if (! $this->currentAssessment->attendance_schedule || $scopeGroupIds === []) {
            return [];
        }

        $service = app(AssessmentAttendanceService::class);
        $dates = $service->dates($this->currentAssessment->attendance_schedule);
        $groupRecords = $this->currentAssessment->groupDetails()
            ->whereIn('group_id', $scopeGroupIds)
            ->with('attendanceSessions')->get()->keyBy('group_id');
        $visibleRecords = $selectedGroup
            ? $groupRecords->filter(fn (AssessmentGroup $group) => (int) $group->group_id === (int) $selectedGroup->id)
            : $groupRecords;
        $rosters = $service->enrollmentsForGroups($this->currentAssessment, $visibleRecords->keys()->all())->groupBy('group_id');
        $date = $this->attendanceDate;
        $groupViews = $visibleRecords->map(fn (AssessmentGroup $group) => $this->attendanceGroupView(
            $group, $dates, $rosters->get($group->group_id, collect()), $service,
        ));
        $selectedView = $selectedGroup ? $groupViews->get($selectedGroup->id, []) : [];
        $groupPresentCounts = $groupRecords->map(function (AssessmentGroup $group) use ($date): int {
            $session = $group->attendanceSessions->firstWhere('session_date', $date);

            return $session?->is_cancelled ? 0 : collect($session?->marks)->filter(fn ($mark) => $mark === 'present')->count();
        });

        return $selectedView + [
            'sessionStates' => collect($dates)->mapWithKeys(function (string $date) use ($groupViews): array {
                $states = $groupViews->map(fn (array $group) => $group['sessionStates'][$date])->unique();
                $state = match (true) {
                    $states->isEmpty() => 'pending',
                    $states->count() === 1 => $states->first(),
                    $states->every(fn (string $state) => in_array($state, ['saved_sheet', 'cancelled'], true)) => 'complete',
                    ! $states->contains('upcoming') => 'open',
                    default => 'in_progress',
                };

                return [$date => $state];
            }),
            'eligible' => $groupViews->flatMap(fn (array $group) => $group['eligible']->values()),
            'statuses' => $groupViews->map(fn (array $group) => $group['statuses'])->collapseWithKeys(),
            'summaries' => $groupViews->map(fn (array $group) => $group['summaries'])->collapseWithKeys(),
            'groupViews' => $groupViews,
            'groupPresentCounts' => $groupPresentCounts,
        ];
    }

    protected function attendanceGroupView(AssessmentGroup $group, array $dates, \Illuminate\Support\Collection $enrollments, AssessmentAttendanceService $service): array
    {
        $sessions = $group->attendanceSessions->keyBy('session_date');
        $today = today()->toDateString();
        $sessionStates = collect($dates)->mapWithKeys(fn (string $date) => [
            $date => $service->sessionStatus($date, $sessions->get($date), $today),
        ]);

        $session = $sessions->get($this->attendanceDate);
        $marks = $session?->marks ?? [];
        $state = $sessionStates[$this->attendanceDate];
        $eligible = $enrollments->filter(fn (Enrollment $enrollment) => $service->eligibleOn($enrollment, $this->attendanceDate));

        return [
            'sessionStates' => $sessionStates,
            'unfinishedSessions' => $sessionStates->filter(fn (string $state) => $state === 'upcoming')->count(),
            'session' => $session,
            'eligible' => $eligible,
            'statuses' => $eligible->mapWithKeys(fn (Enrollment $enrollment) => [
                $enrollment->id => in_array($state, ['cancelled', 'upcoming'], true) ? $state : ($marks[$enrollment->id] ?? 'absent'),
            ]),
            'summaries' => $service->summaries($enrollments, $dates, $sessions),
            'finalized' => $group->attendance_finalized_at !== null,
        ];
    }

    public function sortBy(string $field): void
    {
        if (! in_array($field, $this->sortableFields, true)) {
            return;
        }

        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = $field === 'student' ? 'asc' : 'desc';
        }
    }

    public function saveResults(): void
    {
        abort_if($this->archiveReadOnly || $this->currentAssessment->attendance_schedule, 403);
        $this->authorizeScoreRecording();
        $this->authorizeTeacherAssessmentAccess($this->currentAssessment);

        if (! $this->selectedGroupId || ! in_array($this->selectedGroupId, $this->assessmentGroupIds(), true)) {
            $this->addError('selectedGroupId', __('workflow.assessments.results.errors.select_group'));

            return;
        }

        $selectedGroup = Group::query()->findOrFail($this->selectedGroupId);
        $this->authorizeTeacherGroupAccess($selectedGroup);

        $maxMark = $this->currentAssessment->total_mark !== null ? (float) $this->currentAssessment->total_mark : 100;

        $validated = $this->validate([
            'result_scores' => ['array'],
            'result_scores.*' => ['nullable', 'numeric', 'min:0', 'max:'.$maxMark],
        ]);

        $teacherId = auth()->user()?->teacherProfile?->id ?: $this->currentAssessment->group?->teacher_id;
        $teacherId = $teacherId ?: $selectedGroup->teacher_id;
        $service = app(AssessmentService::class);

        $enrollments = Enrollment::query()
            ->where('group_id', $selectedGroup->id)
            ->where('status', 'active')
            ->get();

        foreach ($enrollments as $enrollment) {
            $score = $validated['result_scores'][$enrollment->id] ?? null;
            $didNotAttend = $score === null || $score === '';
            $numericScore = $didNotAttend ? 0.0 : (float) $score;
            $status = $didNotAttend ? 'absent' : $this->statusForScore($numericScore);

            $result = AssessmentResult::query()->updateOrCreate(
                [
                    'assessment_id' => $this->currentAssessment->id,
                    'enrollment_id' => $enrollment->id,
                ],
                [
                    'student_id' => $enrollment->student_id,
                    'teacher_id' => $teacherId,
                    'score' => $numericScore,
                    'status' => $status,
                    'attempt_no' => 1,
                    'notes' => null,
                ],
            );

            $service->syncResultPoints($result->fresh(['assessment.type', 'enrollment.student']));
        }

        $this->loadResults();
        session()->flash('status', __('workflow.assessments.results.messages.saved'));
    }

    public function saveEnrollmentResult(int $enrollmentId): void
    {
        abort_if($this->archiveReadOnly || $this->currentAssessment->attendance_schedule, 403);
        $this->authorizeScoreRecording();
        $this->authorizeTeacherAssessmentAccess($this->currentAssessment);

        if (! $this->selectedGroupId || ! in_array($this->selectedGroupId, $this->assessmentGroupIds(), true)) {
            $this->addError('selectedGroupId', __('workflow.assessments.results.errors.select_group'));

            return;
        }

        $maxMark = $this->currentAssessment->total_mark !== null ? (float) $this->currentAssessment->total_mark : 100;
        $validated = $this->validate([
            'result_scores.'.$enrollmentId => ['required', 'numeric', 'min:0', 'max:'.$maxMark],
        ]);

        $enrollment = Enrollment::query()
            ->where('group_id', $this->selectedGroupId)
            ->where('status', 'active')
            ->findOrFail($enrollmentId);
        $selectedGroup = Group::query()->findOrFail($this->selectedGroupId);
        $this->authorizeTeacherGroupAccess($selectedGroup);

        $teacherId = auth()->user()?->teacherProfile?->id ?: $this->currentAssessment->group?->teacher_id;
        $teacherId = $teacherId ?: $selectedGroup->teacher_id;
        $numericScore = (float) $validated['result_scores'][$enrollmentId];

        $result = AssessmentResult::query()->updateOrCreate(
            [
                'assessment_id' => $this->currentAssessment->id,
                'enrollment_id' => $enrollment->id,
            ],
            [
                'student_id' => $enrollment->student_id,
                'teacher_id' => $teacherId,
                'score' => $numericScore,
                'status' => $this->statusForScore($numericScore),
                'attempt_no' => 1,
                'notes' => null,
            ],
        );

        app(AssessmentService::class)->syncResultPoints($result->fresh(['assessment.type', 'enrollment.student']));

        $this->loadResults();
        session()->flash('status', __('workflow.assessments.results.messages.quick_saved'));
    }

    public function updatedQuickEnrollmentId($enrollmentId): void
    {
        $this->quick_score = '';
        $this->resetValidation(['quick_enrollment_id', 'quick_score']);

        if (blank($enrollmentId)) {
            return;
        }

        $enrollment = Enrollment::query()
            ->whereIn('group_id', $this->assessmentGroups()->pluck('id'))
            ->where('status', 'active')
            ->find($enrollmentId);

        if (! $enrollment) {
            return;
        }

        $result = AssessmentResult::query()
            ->where('assessment_id', $this->currentAssessment->id)
            ->where('enrollment_id', $enrollment->id)
            ->first();

        if ($result) {
            $this->quick_score = $result->score !== null ? number_format((float) $result->score, 2, '.', '') : '';
        }
    }

    public function openQuickResultModal(): void
    {
        abort_if($this->archiveReadOnly || $this->currentAssessment->attendance_schedule, 403);
        $this->authorizeScoreRecording();
        $this->quick_enrollment_id = '';
        $this->quick_score = '';
        $this->showQuickResultModal = true;
        $this->resetValidation(['quick_enrollment_id', 'quick_score']);
    }

    public function closeQuickResultModal(): void
    {
        $this->showQuickResultModal = false;
        $this->quick_enrollment_id = '';
        $this->quick_score = '';
        $this->resetValidation(['quick_enrollment_id', 'quick_score']);
    }

    public function saveQuickResult(): void
    {
        abort_if($this->archiveReadOnly || $this->currentAssessment->attendance_schedule, 403);
        $this->authorizeScoreRecording();
        $this->authorizeTeacherAssessmentAccess($this->currentAssessment);

        $maxMark = $this->currentAssessment->total_mark !== null ? (float) $this->currentAssessment->total_mark : 100;
        $validated = $this->validate([
            'quick_enrollment_id' => ['required', 'integer', 'exists:enrollments,id'],
            'quick_score' => ['required', 'numeric', 'min:0', 'max:'.$maxMark],
        ]);

        $enrollment = Enrollment::query()
            ->with('group')
            ->whereIn('group_id', $this->assessmentGroups()->pluck('id'))
            ->where('status', 'active')
            ->findOrFail((int) $validated['quick_enrollment_id']);
        $this->authorizeTeacherGroupAccess($enrollment->group);

        $teacherId = auth()->user()?->teacherProfile?->id ?: $enrollment->group?->teacher_id;
        $numericScore = (float) $validated['quick_score'];

        if ($numericScore === 0.0) {
            $result = AssessmentResult::query()
                ->where('assessment_id', $this->currentAssessment->id)
                ->where('enrollment_id', $enrollment->id)
                ->first();

            if ($result) {
                DB::transaction(function () use ($result, $enrollment): void {
                    $ledger = app(PointLedgerService::class);
                    $ledger->voidSourceTransactions('assessment_result', $result->id, __('workflow.assessments.results.messages.score_removed'));
                    $result->delete();
                    $ledger->syncEnrollmentCaches($enrollment->fresh(['student']));
                });
            }

            $this->quick_enrollment_id = '';
            $this->quick_score = '';
            $this->loadResults();
            $this->dispatch('assessment-quick-score-saved');
            $this->js('window.scheduleAssessmentQuickScoreStudentFocus?.()');
            session()->flash('status', __('workflow.assessments.results.messages.score_removed'));

            return;
        }

        $result = AssessmentResult::query()->updateOrCreate(
            [
                'assessment_id' => $this->currentAssessment->id,
                'enrollment_id' => $enrollment->id,
            ],
            [
                'student_id' => $enrollment->student_id,
                'teacher_id' => $teacherId,
                'score' => $numericScore,
                'status' => $this->statusForScore($numericScore),
                'attempt_no' => 1,
                'notes' => null,
            ],
        );

        app(AssessmentService::class)->syncResultPoints($result->fresh(['assessment.type', 'enrollment.student']));

        $this->quick_enrollment_id = '';
        $this->quick_score = '';
        $this->loadResults();
        $this->dispatch('assessment-quick-score-saved');
        $this->js('window.scheduleAssessmentQuickScoreStudentFocus?.()');
        session()->flash('status', __('workflow.assessments.results.messages.quick_saved'));
    }

    protected function loadResults(): void
    {
        $results = AssessmentResult::query()
            ->where('assessment_id', $this->currentAssessment->id)
            ->get();

        $this->result_scores = $results->mapWithKeys(fn (AssessmentResult $result) => [$result->enrollment_id => $result->score !== null ? number_format((float) $result->score, 2, '.', '') : ''])->toArray();
        $this->result_statuses = $results->mapWithKeys(fn (AssessmentResult $result) => [$result->enrollment_id => $result->status])->toArray();
    }

    public function displayStatusForEnrollment(int $enrollmentId): string
    {
        $score = $this->result_scores[$enrollmentId] ?? null;

        if ($score !== null && $score !== '') {
            return $this->statusForScore((float) $score);
        }

        return $this->result_statuses[$enrollmentId] ?? 'absent';
    }

    public function resultStatusClass(string $status): string
    {
        return match ($status) {
            'passed' => 'status-text status-text--emerald',
            'failed' => 'status-text status-text--rose',
            'absent' => 'status-text status-text--amber',
            default => 'status-text status-text--slate',
        };
    }

    protected function assessmentGroups()
    {
        $groupIds = $this->assessmentGroupIds();

        if ($groupIds === []) {
            return collect();
        }

        $assessmentId = $this->currentAssessment->id;

        return $this->scopeGroupsQuery(
            Group::query()
                ->with(['course', 'teacher'])
                ->withCount([
                    'enrollments as active_enrollments_count' => fn ($query) => $query->whereIn('status', $this->archiveReadOnly ? ['active', 'completed'] : ['active']),
                    'enrollments as assessment_results_count' => fn ($query) => $query
                        ->whereIn('status', $this->archiveReadOnly ? ['active', 'completed'] : ['active'])
                        ->whereHas('assessmentResults', fn ($resultQuery) => $resultQuery
                            ->where('assessment_id', $assessmentId)
                            ->whereIn('status', ['passed', 'failed'])),
                    'enrollments as assessment_passed_count' => fn ($query) => $query
                        ->whereIn('status', $this->archiveReadOnly ? ['active', 'completed'] : ['active'])
                        ->whereHas('assessmentResults', fn ($resultQuery) => $resultQuery
                            ->where('assessment_id', $assessmentId)
                            ->where('status', 'passed')),
                ])
                ->whereIn('id', $groupIds)
        )
            ->orderBy('name')
            ->get();
    }

    protected function assessmentGroupIds(): array
    {
        $this->currentAssessment->loadMissing('groups');

        $groupIds = $this->currentAssessment->groups
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($groupIds === [] && $this->currentAssessment->group_id) {
            $groupIds[] = (int) $this->currentAssessment->group_id;
        }

        return $groupIds;
    }

    protected function assessmentPointsByEnrollment(): array
    {
        $resultIdsByEnrollment = AssessmentResult::query()
            ->where('assessment_id', $this->currentAssessment->id)
            ->pluck('id', 'enrollment_id');

        if ($resultIdsByEnrollment->isEmpty()) {
            return [];
        }

        $pointTotals = PointTransaction::query()
            ->where('source_type', 'assessment_result')
            ->whereIn('source_id', $resultIdsByEnrollment->values())
            ->effectiveActive()
            ->selectRaw('source_id, sum(points) as points')
            ->groupBy('source_id')
            ->pluck('points', 'source_id');

        return $resultIdsByEnrollment
            ->mapWithKeys(fn ($resultId, $enrollmentId) => [(int) $enrollmentId => (int) ($pointTotals[$resultId] ?? 0)])
            ->all();
    }

    protected function statusForScore(?float $score): string
    {
        return app(AssessmentService::class)->statusForScore($this->currentAssessment, $score);
    }

    protected function sortedEnrollments($enrollments)
    {
        $field = in_array($this->sortField, $this->sortableFields, true)
            ? $this->sortField
            : 'student';
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';

        return $enrollments
            ->sort(function (Enrollment $left, Enrollment $right) use ($field, $direction): int {
                $leftResult = $left->assessmentResults->first();
                $rightResult = $right->assessmentResults->first();

                $comparison = match ($field) {
                    'score' => (float) ($leftResult?->score ?? -1) <=> (float) ($rightResult?->score ?? -1),
                    'status' => strnatcasecmp($this->displayStatusForEnrollment($left->id), $this->displayStatusForEnrollment($right->id)),
                    default => strnatcasecmp((string) ($left->student?->full_name ?? ''), (string) ($right->student?->full_name ?? '')),
                };

                if ($comparison === 0) {
                    $comparison = strnatcasecmp((string) ($left->student?->full_name ?? ''), (string) ($right->student?->full_name ?? ''));
                }

                return $direction === 'desc' ? -$comparison : $comparison;
            })
            ->values();
    }

    protected function sortIndicator(string $field): string
    {
        if ($this->sortField !== $field) {
            return '';
        }

        return $this->sortDirection === 'asc' ? '↑' : '↓';
    }

    protected function authorizeScoreRecording(): void
    {
        $this->authorizePermission('assessment-results.record');
        $this->authorizePermission('assessment-results.record-scores');
    }
}; ?>

<div class="page-stack">
    <section class="page-hero p-6 lg:p-8">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div>
                <x-back-link :href="$archiveCourseId ? route('courses.archive-overview', ['course' => $archiveCourseId, 'section' => 'assessments']) : route('assessments.index')" navigate class="assessment-results-back" />
                <h1 class="assessment-results-title font-display mt-4 text-4xl leading-none text-white md:text-5xl">{{ $assessmentRecord->title }}</h1>
                @if($archiveCourse)<p class="mt-3 text-base text-neutral-300" style="display: block;" data-archive-course-subtitle>{{ __('course_archive_overview.archive_name', ['course' => $archiveCourse->name]) }}</p>@endif
                @if ($activityAttendance !== [])
                    <label class="mt-4 grid w-fit max-w-full gap-1 text-sm font-medium">
                        <span class="flex items-center gap-2">
                            {{ __('activity_attendance.session_date') }}
                            <span wire:loading.inline-flex wire:target="attendanceDate" role="status" class="items-center gap-2 text-xs">
                                <span aria-hidden="true" class="h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
                                {{ __('activity_attendance.loading') }}
                            </span>
                        </span>
                        <select id="activity-attendance-date" wire:model.live="attendanceDate" wire:loading.attr="disabled" wire:target="attendanceDate" data-searchable="false" class="h-11 max-w-full rounded-xl px-3 text-sm">
                            @foreach ($activityAttendance['sessionStates'] as $date => $state)
                                <option value="{{ $date }}">{{ $date }} · {{ __('activity_attendance.'.$state) }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>

            <div class="surface-panel px-5 py-4">
                <div class="text-sm font-semibold text-white">{{ $assessmentRecord->title }}</div>
                <div class="mt-1 text-sm text-neutral-400">
                    {{ $assessmentRecord->type?->name ?: __('workflow.common.not_available') }} |
                    {{ $groupSummary }}
                </div>
                <div class="mt-1 text-sm text-neutral-400">{{ __('workflow.assessments.results.details.participants') }}: {{ number_format($totalSavedResults) }} | {{ __('workflow.assessments.results.details.passed') }}: {{ number_format($totalPassedStudents) }}</div>
                <div class="assessment-results-card-actions mt-3">
                    @if (! $archiveReadOnly && auth()->user()->can('assessments.update'))<x-edit-action-button :href="route('assessments.index', ['edit' => $assessmentRecord->id, 'return_to' => 'results'])" wire:navigate :label="__('crud.common.actions.edit')" data-assessment-edit-action />@endif
                    @if ($assessmentRecord->attendance_schedule)
                        <button type="button" wire:click="$set('attendanceExportScope', 'all')" class="admin-icon-button"
                            title="{{ __('workflow.assessments.results.pdf_export') }}" aria-label="{{ __('workflow.assessments.results.pdf_export') }}"><x-pdf-export-icon /></button>
                    @else
                        <a href="{{ route('assessments.results.pdf', array_filter(['assessment' => $assessmentRecord, 'archive_course_id' => $archiveCourseId])) }}" target="_blank" rel="noopener" class="admin-icon-button" title="{{ __('workflow.assessments.results.pdf_export') }}" aria-label="{{ __('workflow.assessments.results.pdf_export') }}"><x-pdf-export-icon /></a>
                    @endif
                    @if ($assessmentRecord->attendance_schedule && $canRecordAttendance)
                        <button type="button" wire:click="openQuickAttendance" class="admin-icon-button admin-icon-button--accent assessment-results-card-actions__add"
                            title="{{ __('activity_attendance.quick_entry') }}" aria-label="{{ __('activity_attendance.quick_entry') }}" data-assessment-add-result-action
                            @disabled($editableAttendanceGroupIds->isEmpty())><x-admin-action-icon name="add" /></button>
                    @elseif ($canRecordAssessmentScores && ! $assessmentRecord->attendance_schedule)
                        <button type="button" wire:click="openQuickResultModal" class="admin-icon-button admin-icon-button--accent assessment-results-card-actions__add" title="{{ __('workflow.assessments.results.student_entry.title') }}" aria-label="{{ __('workflow.assessments.results.student_entry.title') }}" data-assessment-add-result-action><x-admin-action-icon name="add" /></button>
                    @endif
                </div>
            </div>
        </div>
    </section>

    @if (session('status'))
        <div class="flash-success px-4 py-3 text-sm">{{ session('status') }}</div>
    @endif

    <section class="surface-panel p-5 lg:p-6">
        @if ($assessmentGroups->isEmpty())
            <div class="admin-empty-state">{{ __('workflow.assessments.results.groups.empty') }}</div>
        @else
            <div class="grid gap-3 [grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr))]">
                @foreach ($assessmentGroups as $group)
                    <button
                        type="button"
                        wire:click="selectGroup({{ $group->id }})"
                        aria-pressed="{{ (int) $selectedGroupId === (int) $group->id ? 'true' : 'false' }}"
                        class="assessment-group-selector flex w-full flex-col items-start rounded-2xl border px-4 py-3 text-start transition {{ (int) $selectedGroupId === (int) $group->id ? 'border-emerald-400/45 bg-emerald-500/15 text-white shadow-lg shadow-emerald-950/20' : 'border-white/10 bg-white/4 text-neutral-200 hover:border-white/20 hover:bg-white/7' }}"
                    >
                        <span class="font-semibold">{{ $group->name }}</span>
                        <span class="mt-1 text-xs text-neutral-400">{{ number_format($assessmentRecord->attendance_schedule ? $groupPresentCounts->get($group->id, 0) : $group->assessment_results_count) }}</span>
                    </button>
                @endforeach
            </div>

        @endif
    </section>
    <section class="surface-table">
        <div class="admin-grid-meta admin-grid-meta--controls assessment-results-toolbar">
            <div>
                <div class="admin-grid-meta__title">
                    {{ __($activityAttendance !== [] && ! $selectedGroup ? 'activity_attendance.results' : 'workflow.assessments.results.table.title') }}
                    @if ($selectedGroup)
                        <span class="text-neutral-400">| {{ $selectedGroup->name }}</span>
                    @endif
                </div>
                <div class="admin-grid-meta__summary">{{ __('crud.common.badges.in_view', ['count' => number_format($enrollments->count())]) }}</div>
            </div>
            <div class="admin-toolbar__controls">
                <div class="admin-filter-field">
                    <label class="sr-only" for="assessment-result-search">{{ __('crud.common.filters.search') }}</label>
                    <input id="assessment-result-search" wire:model.live.debounce.500ms="search" type="text" placeholder="{{ $assessmentRecord->attendance_schedule ? __('workflow.common.student_name_placeholder') : __('workflow.assessments.results.filters.search_placeholder') }}">
                </div>
                <div class="admin-filter-field">
                    <label class="sr-only" for="assessment-result-status-filter">{{ __('workflow.assessments.results.filters.status') }}</label>
                    <select id="assessment-result-status-filter" wire:model.live="resultStatusFilter">
                        <option value="all">{{ __('workflow.assessments.results.filters.all_statuses') }}</option>
                        @if ($assessmentRecord->attendance_schedule)
                            @if ($activityAttendance['session']?->is_cancelled ?? false)
                                <option value="cancelled">{{ __('activity_attendance.cancelled') }}</option>
                            @else
                                <option value="present">{{ __('activity_attendance.present') }}</option>
                                <option value="absent">{{ __('activity_attendance.absent') }}</option>
                                @if ($activityAttendance !== [] && $activityAttendance['statuses']->contains('upcoming'))
                                    <option value="upcoming">{{ __('activity_attendance.upcoming') }}</option>
                                @endif
                                @unless ($selectedGroup)
                                    <option value="cancelled">{{ __('activity_attendance.cancelled') }}</option>
                                @endunless
                            @endif
                        @else
                            <option value="absent">{{ __('workflow.common.result_status.absent') }}</option>
                            <option value="passed">{{ __('workflow.common.result_status.passed') }}</option>
                            <option value="failed">{{ __('workflow.common.result_status.failed') }}</option>
                        @endif
                    </select>
                </div>
                @if ($selectedGroup)
                    @if ($assessmentRecord->attendance_schedule)
                        <button type="button" wire:click="$set('attendanceExportScope', 'group')" class="admin-icon-button assessment-results-filter-pdf-button"
                            title="{{ __('workflow.assessments.results.pdf_export') }}" aria-label="{{ __('workflow.assessments.results.pdf_export') }}"><x-pdf-export-icon /></button>
                    @else
                        <a href="{{ route('assessments.results.pdf', array_filter(['assessment' => $assessmentRecord, 'group_id' => $selectedGroup->id, 'archive_course_id' => $archiveCourseId])) }}" target="_blank" rel="noopener" class="admin-icon-button assessment-results-filter-pdf-button" title="{{ __('workflow.assessments.results.pdf_export') }}" aria-label="{{ __('workflow.assessments.results.pdf_export') }}"><x-pdf-export-icon /></a>
                    @endif
                @endif
            </div>
        </div>

        @if ($activityAttendance !== [] && $selectedGroup)
            @include('livewire.assessments.attendance-results')
        @endif

        @if (! $selectedGroup && $activityAttendance === [])
            @error('selectedGroupId')
                <div class="mx-5 mb-4 rounded-2xl border border-red-500/25 bg-red-500/10 px-3 py-2 text-sm text-red-200">{{ $message }}</div>
            @enderror
            <div class="admin-empty-state">{{ __('workflow.assessments.results.groups.select_first') }}</div>
        @else
        @php($assessmentResultRowNumbers = $enrollments->values()->mapWithKeys(fn ($enrollment, $index) => [$enrollment->id => $index + 1]))
        @php($assessmentResultsUseTwoColumns = $enrollments->count() > 5)
        @php($assessmentResultColumns = $enrollments->isEmpty() ? collect([collect()]) : $enrollments->chunk((int) ceil($enrollments->count() / 2)))
        @php($formatAssessmentResultScore = static function ($score): string {
            $number = (float) $score;
            $decimals = abs($number - round($number)) < 0.00001 ? 0 : 2;

            return number_format($number, $decimals, '.', '').' %';
        })
        <div class="assessment-results-single {{ $assessmentResultsUseTwoColumns ? '' : 'assessment-results-single--full' }}">
            <table class="assessment-results-data-table w-full table-fixed text-sm">
                <thead>
                    <tr>
                        <th data-table-number-column class="px-2 py-2 text-center font-medium">#</th>
                        <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('student')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __('workflow.assessments.results.table.headers.student') }} <span>{{ $this->sortIndicator('student') }}</span></button></th>
                        <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('score')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __($assessmentRecord->attendance_schedule ? 'activity_attendance.attendance_rate' : 'workflow.assessments.results.table.headers.score') }} <span>{{ $this->sortIndicator('score') }}</span></button></th>
                        <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('status')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __($assessmentRecord->attendance_schedule ? 'activity_attendance.session_status' : 'workflow.assessments.results.table.headers.status') }} <span>{{ $this->sortIndicator('status') }}</span></button></th>
                        <th class="px-3 py-2 text-left font-medium">{{ __('workflow.assessments.results.table.headers.cached_points') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/6">
                    @forelse ($enrollments as $enrollment)
                        @if ($activityAttendance !== [])
                            @include('livewire.assessments.attendance-result-row')
                            @continue
                        @endif
                        @php($displayStatus = $this->displayStatusForEnrollment($enrollment->id))
                        @php($result = $enrollment->assessmentResults->first())
                        <tr>
                            <td class="px-2 py-2 text-center text-neutral-400">{{ $assessmentResultRowNumbers[$enrollment->id] }}</td>
                            <td class="px-3 py-2"><div class="record-person-name student-inline__name">{{ $enrollment->student?->full_name }}</div></td>
                            <td class="px-3 py-2"><bdi dir="ltr">{{ $displayStatus === 'absent' ? '--' : $formatAssessmentResultScore($result?->score ?? 0) }}</bdi></td>
                            <td class="px-3 py-2"><span class="assessment-result-status-text {{ $this->resultStatusClass($displayStatus) }}" aria-label="{{ __('workflow.common.result_status.'.$displayStatus) }}" data-assessment-status-label data-assessment-status="{{ $displayStatus }}" data-assessment-status-target="{{ __('workflow.common.result_status.absent') }}">{{ __('workflow.common.result_status.'.$displayStatus) }}</span></td>
                            <td class="px-3 py-2"><span class="assessment-result-points-text status-text status-text--slate">{{ $assessmentPointsByEnrollment[$enrollment->id] ?? 0 }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-3 py-8 text-center text-sm text-neutral-500">{{ $activityAttendance === [] ? __('workflow.assessments.results.table.empty') : __('activity_attendance.'.($activityAttendance['eligible']->isEmpty() ? 'no_students' : 'no_matches')) }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="assessment-results-dual {{ $assessmentResultsUseTwoColumns ? '' : 'assessment-results-dual--inactive' }}">
            @foreach ($assessmentResultColumns as $columnEnrollments)
                <div class="assessment-results-table-wrap">
                    <table class="assessment-results-data-table w-full table-fixed text-sm">
                        <thead>
                            <tr>
                                <th data-table-number-column class="px-2 py-2 text-center font-medium">#</th>
                                <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('student')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __('workflow.assessments.results.table.headers.student') }} <span>{{ $this->sortIndicator('student') }}</span></button></th>
                                <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('score')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __($assessmentRecord->attendance_schedule ? 'activity_attendance.attendance_rate' : 'workflow.assessments.results.table.headers.score') }} <span>{{ $this->sortIndicator('score') }}</span></button></th>
                                <th class="px-3 py-2 text-left font-medium"><button type="button" wire:click="sortBy('status')" class="inline-flex items-center gap-1 font-medium text-inherit">{{ __($assessmentRecord->attendance_schedule ? 'activity_attendance.session_status' : 'workflow.assessments.results.table.headers.status') }} <span>{{ $this->sortIndicator('status') }}</span></button></th>
                                <th class="px-3 py-2 text-left font-medium">{{ __('workflow.assessments.results.table.headers.cached_points') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/6">
                            @forelse ($columnEnrollments as $enrollment)
                                @if ($activityAttendance !== [])
                                    @include('livewire.assessments.attendance-result-row')
                                    @continue
                                @endif
                                @php($displayStatus = $this->displayStatusForEnrollment($enrollment->id))
                                @php($result = $enrollment->assessmentResults->first())
                                <tr>
                                    <td class="px-2 py-2 text-center text-neutral-400">{{ $assessmentResultRowNumbers[$enrollment->id] }}</td>
                                    <td class="px-3 py-2"><div class="record-person-name student-inline__name">{{ $enrollment->student?->full_name }}</div></td>
                                    <td class="px-3 py-2"><bdi dir="ltr">{{ $displayStatus === 'absent' ? '--' : $formatAssessmentResultScore($result?->score ?? 0) }}</bdi></td>
                                    <td class="px-3 py-2"><span class="assessment-result-status-text {{ $this->resultStatusClass($displayStatus) }}" aria-label="{{ __('workflow.common.result_status.'.$displayStatus) }}" data-assessment-status-label data-assessment-status="{{ $displayStatus }}" data-assessment-status-target="{{ __('workflow.common.result_status.absent') }}">{{ __('workflow.common.result_status.'.$displayStatus) }}</span></td>
                                    <td class="px-3 py-2"><span class="assessment-result-points-text status-text status-text--slate">{{ $assessmentPointsByEnrollment[$enrollment->id] ?? 0 }}</span></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-8 text-center text-sm text-neutral-500">{{ $activityAttendance === [] ? __('workflow.assessments.results.table.empty') : __('activity_attendance.'.($activityAttendance['eligible']->isEmpty() ? 'no_students' : 'no_matches')) }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
        @endif
    </section>

    @if ($assessmentRecord->attendance_schedule && $editableAttendanceGroupIds->isNotEmpty())
        @include('livewire.assessments.quick-attendance')
    @elseif($canRecordAssessmentScores && ! $assessmentRecord->attendance_schedule)
        <x-admin.modal
            :show="$showQuickResultModal"
            :title="__('workflow.assessments.results.student_entry.title')"
            close-method="closeQuickResultModal"
            max-width="xl"
            compact
        >
            <form
                wire:submit="saveQuickResult"
                class="space-y-4"
                data-searchable-refresh
                data-assessment-quick-score-form
            >
                <div class="assessment-quick-score-identity-row grid gap-3 sm:grid-cols-[minmax(0,1fr)_12rem] sm:items-end">
                    <div>
                        <label for="assessment-student-entry" class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.results.quick_entry.student') }}</label>
                        <select
                            id="assessment-student-entry"
                            wire:model.live="quick_enrollment_id"
                            class="h-11 w-full rounded-xl px-4 text-sm"
                            data-search-input="true"
                            data-open-on-focus="true"
                            data-hide-placeholder-option="true"
                            data-search-placeholder="{{ __('workflow.common.student_name_placeholder') }}"
                         data-record-label="person">
                            <option value="">{{ __('workflow.assessments.results.quick_entry.select_student') }}</option>
                            @foreach ($quickEntryEnrollments as $enrollment)
                                <option value="{{ $enrollment->id }}">{{ $enrollment->student?->full_name }}</option>
                            @endforeach
                        </select>
                        @error('quick_enrollment_id') <div class="mt-1 text-sm text-red-400">{{ $message }}</div> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.group') }}</label>
                        <div id="assessment-selected-group" class="assessment-quick-score-group flex items-center rounded-xl border border-white/10 px-4 text-sm text-neutral-200">{{ $quickSelectedEnrollment?->group?->name ?: '—' }}</div>
                    </div>
                </div>

                <div>
                    <label for="assessment-student-score" class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.results.quick_entry.score') }}</label>
                    <input id="assessment-student-score" wire:model="quick_score" wire:keydown.enter.prevent.stop="saveQuickResult" wire:keydown.tab.prevent.stop="saveQuickResult" type="number" min="0" max="{{ $assessmentRecord->total_mark !== null ? (float) $assessmentRecord->total_mark : 100 }}" step="0.01" class="h-11 w-full rounded-xl px-4 text-sm">
                    @error('quick_score') <div class="mt-1 text-sm text-red-400">{{ $message }}</div> @enderror
                </div>

                <div>
                    <button
                        type="submit"
                        class="admin-icon-button admin-icon-button--accent admin-modal-action-button"
                        title="{{ __('crud.common.actions.add_and_new') }}"
                        aria-label="{{ __('crud.common.actions.add_and_new') }}"
                        data-assessment-quick-score-save
                    >
                        <x-admin-action-icon name="save-new" class="admin-modal-action__icon admin-modal-action__icon--save-new" />
                    </button>
                </div>
            </form>
        </x-admin.modal>
    @endif

    @if ($assessmentRecord->attendance_schedule && $attendanceExportScope)
        @php($schedule = $assessmentRecord->attendance_schedule)
        <x-admin.modal :show="true" :title="__('workflow.assessments.results.pdf_export')" close-method="closeAttendanceExport" max-width="xl">
            <form method="get" action="{{ route('assessments.results.pdf', $assessmentRecord) }}" target="_blank" rel="noopener"
                x-data="{ start: '{{ $schedule['starts_on'] }}', end: '{{ $schedule['ends_on'] }}' }" data-attendance-export>
                @if ($attendanceExportScope === 'group' && $selectedGroup)
                    <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                    <p class="mb-4">{{ $selectedGroup->name }}</p>
                @endif
                @if ($archiveCourseId)
                    <input type="hidden" name="archive_course_id" value="{{ $archiveCourseId }}">
                @endif
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="grid gap-1">{{ __('reports.filters.date_from') }}
                        <input type="date" name="date_from" required data-clearable="false" x-bind:max="end" min="{{ $schedule['starts_on'] }}" max="{{ $schedule['ends_on'] }}"
                            value="{{ $schedule['starts_on'] }}" x-model="start">
                    </label>
                    <label class="grid gap-1">{{ __('reports.filters.date_to') }}
                        <input type="date" name="date_to" required data-clearable="false" x-model="end" min="{{ $schedule['starts_on'] }}" x-bind:min="start" max="{{ $schedule['ends_on'] }}"
                            value="{{ $schedule['ends_on'] }}">
                    </label>
                </div>
                <div class="mt-5 flex justify-end">
                    <button type="submit" class="pill-link"><x-pdf-export-icon /> {{ __('workflow.assessments.results.pdf_export') }}</button>
                </div>
            </form>
        </x-admin.modal>
    @endif
</div>
