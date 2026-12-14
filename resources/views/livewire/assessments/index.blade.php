<?php

use App\Livewire\Concerns\AuthorizesPermissions;
use App\Livewire\Concerns\AuthorizesTeacherAssignments;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\AssessmentType;
use App\Models\Course;
use App\Models\Group;
use App\Services\AssessmentAttendanceService;
use App\Services\AssessmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component
{
    use AuthorizesPermissions;
    use AuthorizesTeacherAssignments;
    use WithPagination;

    #[Locked]
    public ?int $archiveCourseId = null;

    #[Locked]
    public bool $archiveReadOnly = false;

    public ?int $editingId = null;

    public ?int $group_id = null;

    public array $group_ids = [];

    public string $group_scope = 'all';

    public ?int $assessment_type_id = null;

    public string $title = '';

    public string $description = '';

    public string $due_at = '';

    public string $attendance_start = '';

    public string $attendance_end = '';

    public string $attendance_frequency = 'daily';

    public array $attendance_weekdays = [];

    public string $total_mark = '';

    public string $pass_mark = '';

    public string $groupCourseFilter = 'all';

    public string $courseFilter = 'all';

    public string $statusFilter = 'active';

    public int $perPage = 15;

    public bool $showForm = false;

    public bool $showGroupPicker = false;

    public bool $returnToResults = false;

    public function mount(?int $archiveCourseId = null, bool $archiveReadOnly = false): void
    {
        $this->authorizePermission('assessments.view');
        $this->archiveCourseId = $archiveCourseId;
        $this->archiveReadOnly = $archiveReadOnly;
        $defaultCourseId = $archiveCourseId ?: Course::query()->where('is_default', true)->where('is_active', true)->value('id');
        $this->courseFilter = (string) ($defaultCourseId ?? 'all');
        $this->groupCourseFilter = (string) ($archiveCourseId ?: ($this->defaultGroupCourseId() ?? ''));
        $this->statusFilter = $archiveCourseId ? 'all' : 'active';
        if (request()->filled('edit')) {
            $this->returnToResults = request('return_to') === 'results';
            $this->edit((int) request('edit'));
        }
    }

    public function with(): array
    {
        $attendanceType = $this->isAttendanceType();
        $scheduleValid = $attendanceType && validator($this->all(), $this->attendanceRules())->passes();
        $attendanceDates = $scheduleValid
            ? app(AssessmentAttendanceService::class)->dates($this->attendanceSchedule())
            : [];
        $groupQuery = $this->scopeGroupsQuery(
            Group::query()
                ->with(['course', 'academicYear'])
                ->when($this->archiveCourseId,
                    fn ($query) => $query->where('course_id', $this->archiveCourseId),
                    fn ($query) => $query->where('is_active', true)->whereHas('course', fn ($course) => $course->where('is_active', true)),
                )
                ->orderBy('name')
        );
        $allAvailableGroups = (clone $groupQuery)->get();
        $availableGroups = $allAvailableGroups
            ->when($this->groupCourseFilter !== 'all', fn ($groups) => $groups->where('course_id', (int) $this->groupCourseFilter))
            ->values();
        $courseIds = $allAvailableGroups->pluck('course_id')->filter()->unique()->values();
        $assessmentQuery = $this->visibleAssessmentsQuery(
            Assessment::query()
                ->with(['group.course', 'groups.course', 'type'])
                ->withCount('results')
                ->withAvg('results', 'score')
                ->when($this->archiveCourseId, fn ($query) => $query->where(fn ($assessment) => $assessment
                    ->whereHas('group', fn ($group) => $group->where('course_id', $this->archiveCourseId))
                    ->orWhereHas('groups', fn ($group) => $group->where('course_id', $this->archiveCourseId))))
                ->when($this->statusFilter === 'active', fn ($query) => $query->where('is_active', true))
                ->when(! $this->archiveCourseId && $this->courseFilter !== 'all', function ($query) {
                    $query->where(function ($builder) {
                        $builder
                            ->whereHas('group', fn ($groupQuery) => $groupQuery->where('course_id', (int) $this->courseFilter))
                            ->orWhereHas('groups', fn ($groupQuery) => $groupQuery->where('course_id', (int) $this->courseFilter));
                    });
                })
                ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('due_at')
                ->latest('id')
        );

        $filteredCount = (clone $assessmentQuery)->count();
        $editingAssessment = $this->editingId ? Assessment::query()->find($this->editingId) : null;
        $editingHasResults = $editingAssessment && ($editingAssessment->results()->exists()
            || $editingAssessment->groupDetails()->whereHas('attendanceSessions')->exists());

        return [
            'attendanceType' => $attendanceType,
            'attendanceDates' => $attendanceDates,
            'attendanceHasNoDates' => $scheduleValid && $attendanceDates === [],
            'attendanceScheduleLocked' => $editingAssessment?->attendance_schedule
                && ($editingHasResults || $editingAssessment->progressionLevels()->exists()),
            'groups' => $availableGroups,
            'courses' => Course::query()
                ->when($this->archiveCourseId, fn ($query) => $query->whereKey($this->archiveCourseId), fn ($query) => $query->where('is_active', true))
                ->whereIn('id', $courseIds)
                ->orderBy('name')
                ->get(['id', 'name']),
            'types' => AssessmentType::query()->where('is_active', true)->orderBy('name')->get(),
            'archiveCourse' => $this->archiveCourseId ? Course::query()->find($this->archiveCourseId) : null,
            'assessments' => $assessmentQuery->paginate($this->perPage),
            'filteredCount' => $filteredCount,
            'editingHasResults' => $editingHasResults,
        ];
    }

    public function updatedCourseFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedGroupCourseFilter(): void
    {
        $this->group_id = null;
        $this->group_ids = [];
        $this->resetValidation(['group_id', 'group_ids']);
    }

    public function updatedGroupScope(): void
    {
        $this->group_id = null;
        $this->group_ids = [];
        $this->showGroupPicker = false;
        $this->resetValidation(['group_id', 'group_ids']);
    }

    public function openGroupPicker(): void
    {
        if ($this->group_scope !== 'all') {
            $this->showForm = false;
            $this->showGroupPicker = true;
        }
    }

    public function saveGroupPicker(): void
    {
        if ($this->group_scope === 'single' && ! $this->group_id) {
            $this->addError('group_id', __('workflow.assessments.index.errors.no_groups_selected'));

            return;
        }

        if ($this->group_scope === 'multiple' && $this->group_ids === []) {
            $this->addError('group_ids', __('workflow.assessments.index.errors.no_groups_selected'));

            return;
        }

        $this->showGroupPicker = false;
        $this->showForm = true;
        $this->resetValidation(['group_id', 'group_ids']);
    }

    public function updatedAssessmentTypeId(): void
    {
        $this->syncMarksFromScoreBands();
    }

    public function toggleGroup(int $groupId): void
    {
        if (! in_array($this->group_scope, ['single', 'multiple'], true)) {
            return;
        }

        $group = $this->scopeGroupsQuery(Group::query())
            ->when($this->groupCourseFilter !== 'all', fn ($query) => $query->where('course_id', (int) $this->groupCourseFilter))
            ->findOrFail($groupId);
        $this->authorizeTeacherGroupAccess($group);

        if ($this->group_scope === 'single') {
            $this->group_id = $groupId;
            $this->group_ids = [(string) $groupId];
            $this->resetValidation(['group_id', 'group_ids']);

            return;
        }

        $selected = collect($this->group_ids)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique();

        $this->group_ids = ($selected->contains($groupId)
            ? $selected->reject(fn ($id) => $id === $groupId)
            : $selected->push($groupId))
            ->sort()
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        $this->resetValidation('group_ids');
    }

    public function rules(): array
    {
        $rules = [
            'groupCourseFilter' => ['required', 'integer', 'exists:courses,id'],
            'group_scope' => ['required', 'in:single,multiple,all'],
            'assessment_type_id' => ['required', 'exists:assessment_types,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'due_at' => ['nullable', 'date'],
        ];

        if ($this->group_scope === 'single') {
            $rules['group_id'] = ['required', 'exists:groups,id'];
        }

        if ($this->group_scope === 'multiple') {
            $rules['group_ids'] = ['required', 'array', 'min:1'];
            $rules['group_ids.*'] = ['integer', 'exists:groups,id'];
        }

        return $this->isAttendanceType() ? $rules + $this->attendanceRules() : $rules;
    }

    protected function isAttendanceType(): bool
    {
        return AssessmentType::query()->whereKey($this->assessment_type_id)->value('grading_method') === 'attendance';
    }

    protected function attendanceRules(): array
    {
        return [
            'attendance_start' => ['required', 'date_format:Y-m-d'],
            'attendance_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:attendance_start'],
            'attendance_frequency' => ['required', 'in:daily,weekly'],
            'attendance_weekdays' => ['required_if:attendance_frequency,weekly', 'array', 'max:7'],
            'attendance_weekdays.*' => ['integer', 'between:1,7', 'distinct'],
        ];
    }

    protected function attendanceSchedule(): array
    {
        $weekdays = $this->attendance_frequency === 'weekly' ? array_map('intval', $this->attendance_weekdays) : [];
        sort($weekdays);

        return [
            'starts_on' => $this->attendance_start,
            'ends_on' => $this->attendance_end,
            'frequency' => $this->attendance_frequency,
            'weekdays' => $weekdays,
        ];
    }

    public function create(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('assessments.create');

        $this->cancel(closeForm: false);
        $this->returnToResults = false;
        $this->groupCourseFilter = (string) ($this->defaultGroupCourseId() ?? '');
        $this->group_scope = 'all';
        $this->due_at = '';
        $this->showForm = true;
    }

    public function save(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission($this->editingId ? 'assessments.update' : 'assessments.create');

        $validated = $this->validate();
        $groupIds = $this->selectedGroupIds();
        if ($this->editingId && $validated['group_scope'] === 'all') {
            $editingAssessment = $this->visibleAssessmentsQuery(Assessment::query())->findOrFail($this->editingId);
            if ($editingAssessment->attendance_schedule && $editingAssessment->group_scope === 'all' && $this->hasAttendanceHistory($editingAssessment)) {
                $groupIds = $editingAssessment->groupDetails()->orderBy('id')->pluck('group_id')->map(fn ($id) => (int) $id)->all();
            }
        }
        $marks = app(AssessmentService::class)->markRangeForType((int) $validated['assessment_type_id']);
        $attendanceSchedule = $this->isAttendanceType() ? $this->attendanceSchedule() : null;
        if ($attendanceSchedule && app(AssessmentAttendanceService::class)->dates($attendanceSchedule) === []) {
            $this->addError('attendance_weekdays', __('activity_attendance.no_dates'));

            return;
        }

        if ($groupIds === []) {
            $this->addError('group_id', __('workflow.assessments.index.errors.no_groups_selected'));

            return;
        }

        $groups = Group::query()->whereIn('id', $groupIds)->get()->keyBy('id');

        if ($groups->pluck('course_id')->filter()->unique()->count() !== 1
            || (int) $groups->first()?->course_id !== (int) $validated['groupCourseFilter']) {
            $this->addError('groupCourseFilter', __('workflow.assessments.index.errors.single_course_required'));

            return;
        }

        foreach ($groupIds as $groupId) {
            $this->authorizeTeacherGroupAccess($groups->get($groupId) ?? Group::query()->findOrFail($groupId));
        }

        $payload = [
            'group_id' => $groupIds[0],
            'group_scope' => $validated['group_scope'],
            'assessment_type_id' => $validated['assessment_type_id'],
            'title' => $validated['title'],
            'description' => $validated['description'] ?: null,
            'due_at' => $attendanceSchedule['ends_on'] ?? ($validated['due_at'] ?: null),
            'attendance_schedule' => $attendanceSchedule,
            'total_mark' => $marks['total_mark'],
            'pass_mark' => $marks['pass_mark'],
            'is_active' => true,
        ];

        $assessment = DB::transaction(function () use ($payload, $groupIds): Assessment {
            if ($this->editingId) {
                $assessment = $this->visibleAssessmentsQuery(Assessment::query())->lockForUpdate()->findOrFail($this->editingId);
                $this->authorizeTeacherAssessmentAccess($assessment);
                $this->ensureAttendanceScheduleCanChange($assessment, $payload, $groupIds);
                $assessment->update($payload);
            } else {
                $assessment = Assessment::query()->create($payload + ['created_by' => auth()->id()]);
            }

            $this->syncAssessmentGroups($assessment, $groupIds);

            return $assessment;
        });

        $returnToResults = $this->returnToResults;
        session()->flash('status', $this->editingId ? __('workflow.assessments.index.messages.updated') : __('workflow.assessments.index.messages.created'));
        $this->cancel();

        if ($returnToResults) {
            $this->redirect(route('assessments.results', $assessment), navigate: true);
        }
    }

    public function edit(int $assessmentId): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('assessments.update');

        $assessment = $this->visibleAssessmentsQuery(
            Assessment::query()->with(['group', 'groups'])
        )->findOrFail($assessmentId);
        $this->authorizeTeacherAssessmentAccess($assessment);

        $groupIds = $assessment->groups->pluck('id')->all();
        if ($groupIds === [] && $assessment->group_id) {
            $groupIds = [(int) $assessment->group_id];
        }

        $this->editingId = $assessment->id;
        $this->group_id = $groupIds[0] ?? $assessment->group_id;
        $this->group_ids = array_map('strval', $groupIds);
        $this->group_scope = in_array($assessment->group_scope, ['single', 'multiple', 'all'], true)
            ? $assessment->group_scope
            : (count($groupIds) > 1 ? 'multiple' : 'single');
        $courseIds = $assessment->groups->pluck('course_id')->filter()->unique();
        $this->groupCourseFilter = (string) ($courseIds->first() ?? $assessment->group?->course_id ?? '');
        $this->group_ids = $assessment->groups
            ->where('course_id', (int) $this->groupCourseFilter)
            ->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
        $this->group_id = $this->group_ids !== [] ? (int) $this->group_ids[0] : $assessment->group_id;
        $this->assessment_type_id = $assessment->assessment_type_id;
        $this->title = $assessment->title;
        $this->description = $assessment->description ?? '';
        $this->due_at = $assessment->due_at?->format('Y-m-d') ?? '';
        $this->attendance_start = $assessment->attendance_schedule['starts_on'] ?? '';
        $this->attendance_end = $assessment->attendance_schedule['ends_on'] ?? '';
        $this->attendance_frequency = $assessment->attendance_schedule['frequency'] ?? 'daily';
        $this->attendance_weekdays = array_map('strval', $assessment->attendance_schedule['weekdays'] ?? []);
        $this->syncMarksFromScoreBands();
        $this->showForm = true;

        $this->resetValidation();
    }

    public function cancel(bool $closeForm = true): void
    {
        $this->editingId = null;
        $this->group_id = null;
        $this->group_ids = [];
        $this->group_scope = 'all';
        $this->assessment_type_id = null;
        $this->title = '';
        $this->description = '';
        $this->due_at = '';
        $this->reset(['attendance_start', 'attendance_end', 'attendance_frequency', 'attendance_weekdays']);
        $this->total_mark = '';
        $this->pass_mark = '';
        $this->showGroupPicker = false;
        $this->groupCourseFilter = (string) ($this->defaultGroupCourseId() ?? '');

        if ($closeForm) {
            $this->showForm = false;
        }

        $this->resetValidation();
    }

    public function closeForm(): void
    {
        $assessmentId = $this->editingId;
        $returnToResults = $this->returnToResults;

        $this->cancel();
        $this->returnToResults = false;

        if ($returnToResults && $assessmentId) {
            $this->redirect(route('assessments.results', $assessmentId), navigate: true);
        }
    }

    public function delete(int $assessmentId): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('assessments.delete');

        DB::transaction(function () use ($assessmentId): void {
            $assessment = $this->visibleAssessmentsQuery(Assessment::query())->lockForUpdate()->findOrFail($assessmentId);
            $this->authorizeTeacherAssessmentAccess($assessment);
            if ($assessment->results()->exists()) {
                throw ValidationException::withMessages(['delete' => __('workflow.assessments.index.errors.delete_results')]);
            }
            if ($this->hasActivityAttendanceHistory($assessment)) {
                throw ValidationException::withMessages(['delete' => __('activity_attendance.schedule_locked')]);
            }
            $assessment->groupDetails()->delete();
            $assessment->delete();
        });

        if ($this->editingId === $assessmentId) {
            $this->cancel();
        }

        session()->flash('status', __('workflow.assessments.index.messages.deleted'));
    }

    protected function visibleAssessmentsQuery(Builder $query): Builder
    {
        $query = $this->scopeAssessmentsQuery($query);

        if ($this->archiveCourseId) {
            return $query;
        }

        return $query
            ->whereNull('course_finished_at')
            ->whereDoesntHave('group.course', fn (Builder $courseQuery) => $courseQuery->whereNotNull('finished_at'))
            ->whereDoesntHave('groups.course', fn (Builder $courseQuery) => $courseQuery->whereNotNull('finished_at'));
    }

    protected function syncMarksFromScoreBands(): void
    {
        $marks = app(AssessmentService::class)->markRangeForType($this->assessment_type_id);
        $this->total_mark = $this->formatDerivedMark($marks['total_mark']);
        $this->pass_mark = $this->formatDerivedMark($marks['pass_mark']);
    }

    protected function formatDerivedMark(?float $mark): string
    {
        return $mark === null ? '' : rtrim(rtrim(number_format($mark, 2, '.', ''), '0'), '.');
    }

    protected function defaultGroupCourseId(): ?int
    {
        $courseIds = $this->scopeGroupsQuery(Group::query())
            ->where('is_active', true)
            ->whereHas('course', fn ($query) => $query->where('is_active', true))
            ->pluck('course_id')
            ->filter()
            ->unique();

        return Course::query()
            ->where('is_active', true)
            ->whereIn('id', $courseIds)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->value('id');
    }

    protected function selectedGroupIds(): array
    {
        if ($this->group_scope === 'single') {
            return $this->group_id ? [(int) $this->group_id] : [];
        }

        if ($this->group_scope === 'multiple') {
            return collect($this->group_ids)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return $this->scopeGroupsQuery(Group::query())
            ->where('is_active', true)
            ->whereHas('course', fn ($query) => $query->where('is_active', true))
            ->when($this->groupCourseFilter !== 'all', fn ($query) => $query->where('course_id', (int) $this->groupCourseFilter))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function syncAssessmentGroups(Assessment $assessment, array $groupIds): void
    {
        $assessment->groupDetails()
            ->whereNotIn('group_id', $groupIds)
            ->delete();

        foreach ($groupIds as $groupId) {
            $assessment->groupDetails()->updateOrCreate(
                ['group_id' => $groupId],
                ['group_id' => $groupId],
            );
        }
    }

    protected function ensureAttendanceScheduleCanChange(Assessment $assessment, array $payload, array $groupIds): void
    {
        if (! $assessment->attendance_schedule && ! $payload['attendance_schedule']) {
            return;
        }

        $currentGroups = $assessment->groupDetails()->pluck('group_id')->map(fn ($id) => (int) $id)->all();
        sort($currentGroups);
        sort($groupIds);
        $scheduleChanged = $assessment->attendance_schedule != $payload['attendance_schedule']
            || (int) $assessment->assessment_type_id !== (int) $payload['assessment_type_id']
            || $currentGroups !== $groupIds;

        if ($scheduleChanged && $this->hasAttendanceHistory($assessment)) {
            throw ValidationException::withMessages(['attendanceSchedule' => __('activity_attendance.schedule_locked')]);
        }
    }

    protected function hasAttendanceHistory(Assessment $assessment): bool
    {
        return $assessment->results()->exists()
            || $this->hasActivityAttendanceHistory($assessment)
            || $assessment->progressionLevels()->exists();
    }

    protected function hasActivityAttendanceHistory(Assessment $assessment): bool
    {
        return $assessment->groupDetails()
            ->where(fn ($query) => $query->whereNotNull('attendance_finalized_at')->orWhereHas('attendanceSessions'))
            ->exists();
    }
}; ?>

<div class="page-stack">
    <section class="page-hero p-6 lg:p-8">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <div class="eyebrow">{{ __('ui.nav.assessments') }}</div>
                <h1 class="font-display mt-4 text-4xl leading-none text-white md:text-5xl">{{ __('workflow.assessments.index.title') }}</h1>
                @if($archiveCourse)<p class="mt-3 text-base text-neutral-300" style="display: block;" data-archive-course-subtitle>{{ __('course_archive_overview.archive_name', ['course' => $archiveCourse->name]) }}</p>@endif
                <p class="mt-4 max-w-3xl text-base leading-7 text-neutral-200">{{ __('workflow.assessments.index.subtitle') }}</p>
            </div>

        </div>
    </section>

    @if (session('status'))
        <div class="flash-success px-4 py-3 text-sm">{{ session('status') }}</div>
    @endif

    <div class="space-y-6">
        @if ($showForm)
        <section class="admin-modal" role="dialog" aria-modal="true">
            <div class="admin-modal__backdrop" wire:click="closeForm"></div>
            <div class="admin-modal__viewport">
                <div class="admin-modal__dialog admin-modal__dialog--3xl">
                    <div class="admin-modal__header">
                        <div>
                            <div class="admin-modal__title">{{ $editingId ? __('workflow.assessments.index.form.edit_title') : __('workflow.assessments.index.form.create_title') }}</div>
                        </div>
                        <button type="button" wire:click="closeForm" class="admin-modal__close" aria-label="{{ __('crud.common.actions.cancel') }}">×</button>
                    </div>
                    <div class="admin-modal__body">
            @if (auth()->user()->can('assessments.create') || auth()->user()->can('assessments.update'))
                <form wire:submit.prevent="save" class="assessment-form space-y-4">
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.title') }}</label>
                            <input wire:model="title" type="text" class="assessment-form__course-height-control w-full rounded-xl border border-neutral-300 px-3 text-sm dark:border-neutral-700 dark:bg-neutral-900">
                            @error('title') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror
                        </div>
                        @unless ($attendanceType)
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.due_at') }}</label>
                            <input wire:model="due_at" type="date" class="assessment-form__course-height-control w-full rounded-xl px-3 text-sm">
                            @error('due_at')<div class="mt-1 text-sm text-red-600">{{ $message }}</div>@enderror
                        </div>
                        @endunless
                    </div>

                    <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_9rem_9rem] md:items-end">
                        <div><label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.assessment_type') }}</label><select wire:model.live="assessment_type_id" @disabled($attendanceScheduleLocked) class="h-11 w-full rounded-lg px-3 text-sm"><option value="">{{ __('workflow.assessments.index.form.select_type') }}</option>@foreach ($types as $type)<option value="{{ $type->id }}">{{ $type->name }}</option>@endforeach</select>@error('assessment_type_id')<div class="mt-1 text-sm text-red-600">{{ $message }}</div>@enderror</div>
                        <div><label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.pass_mark') }}</label><div class="assessment-form__course-height-control flex items-center rounded-xl border border-white/10 px-3 text-sm font-semibold text-white">{{ $pass_mark !== '' ? $pass_mark : '—' }}</div></div>
                        <div><label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.total_mark') }}</label><div class="assessment-form__course-height-control flex items-center rounded-xl border border-white/10 px-3 text-sm font-semibold text-white">{{ $total_mark !== '' ? $total_mark : '—' }}</div></div>
                    </div>

                    @if ($attendanceType)
                        @include('livewire.assessments.attendance-schedule')
                    @endif
                    @error('attendanceSchedule') <p role="alert" class="text-sm text-red-400">{{ $message }}</p> @enderror
                    @if ($attendanceScheduleLocked && ! $errors->has('attendanceSchedule'))
                        <p class="admin-grid-meta__summary">{{ __('activity_attendance.schedule_locked') }}</p>
                    @endif

                    <fieldset @disabled($attendanceScheduleLocked) class="grid gap-4 md:grid-cols-2">
                        <div><label for="assessment-group-course" class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.course') }}</label><select id="assessment-group-course" wire:model.live="groupCourseFilter" required data-clearable="false" data-search-selection-required="true" data-hide-placeholder-option="true" class="w-full rounded-lg px-3 py-2 text-sm" data-record-label="course"><option value="" disabled hidden>{{ __('crud.common.select') }}</option>@foreach ($courses as $course)<option value="{{ $course->id }}">{{ $course->name }}</option>@endforeach</select>@error('groupCourseFilter')<div class="mt-1 text-sm text-red-600">{{ $message }}</div>@enderror</div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('workflow.assessments.index.form.groups') }}</label>
                            <div class="assessment-group-scope-control flex gap-2">
                                <select wire:model.live="group_scope" required data-search-input="false" data-dropdown-search="false" data-clearable="false" data-search-selection-required="true" class="min-w-0 flex-1 rounded-lg px-3 py-2 text-sm"><option value="single">{{ __('workflow.assessments.index.form.group_scope_options.single') }}</option><option value="multiple">{{ __('workflow.assessments.index.form.group_scope_options.multiple') }}</option><option value="all">{{ __('workflow.assessments.index.form.group_scope_options.all') }}</option></select>
                                @if ($group_scope !== 'all')
                                    <button type="button" wire:click="openGroupPicker" class="admin-icon-button admin-modal-action-button" title="{{ __('workflow.assessments.index.form.groups') }}" aria-label="{{ __('workflow.assessments.index.form.groups') }}" data-assessment-group-picker-open>
                                        <x-admin-action-icon name="more" class="admin-modal-action__icon" />
                                    </button>
                                @endif
                            </div>
                            @error('group_id')<div class="mt-1 text-sm text-red-600">{{ $message }}</div>@enderror
                            @error('group_ids')<div class="mt-1 text-sm text-red-600">{{ $message }}</div>@enderror
                        </div>
                    </fieldset>

                    @error('delete') <div class="rounded-2xl border border-red-500/25 bg-red-500/10 px-3 py-2 text-sm text-red-200">{{ $message }}</div> @enderror

                    <div class="flex gap-3">
                        <x-admin.save-button :label="$editingId ? __('workflow.assessments.index.form.update_submit') : __('crud.common.actions.save')" data-assessment-save-action />
                        @if ($editingId)
                            @can('assessments.delete')
                                <x-delete-action-button wire:click="delete({{ $editingId }})" wire:confirm="{{ __('crud.common.confirm_delete.message') }}" :disabled="$editingHasResults" class="disabled:cursor-not-allowed disabled:opacity-40" :label="__('crud.common.actions.delete')" data-assessment-delete-action />
                            @endcan
                        @endif
                    </div>
                </form>
            @else
                <div class="admin-empty-state">{{ __('workflow.assessments.index.read_only') }}</div>
            @endif
                    </div>
                </div>
            </div>
        </section>
        @endif

        <x-admin.modal :show="$showGroupPicker" :title="__('workflow.assessments.index.form.groups')" :dismissible="false" max-width="2xl">
            <x-slot:header-actions>
                <button type="button" wire:click="saveGroupPicker" class="admin-modal__close" title="{{ __('crud.common.actions.save') }}" aria-label="{{ __('crud.common.actions.save') }}" data-assessment-group-picker-save>
                    <x-admin-action-icon name="save" class="size-5" />
                </button>
            </x-slot:header-actions>

            <div data-assessment-group-picker>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($groups as $group)
                        @php
                            $isSelected = $group_scope === 'single'
                                ? (int) $group_id === $group->id
                                : in_array((string) $group->id, array_map('strval', $group_ids), true);
                        @endphp
                        <button type="button" wire:click="toggleGroup({{ $group->id }})" class="assessment-group-picker-option rounded-xl border px-3 py-3 text-start {{ $isSelected ? 'border-emerald-400/40 bg-emerald-500/10 text-white' : 'border-white/10 text-neutral-300' }}" data-assessment-group-picker-option>
                            <span class="assessment-group-picker-option__copy"><span class="block font-medium">{{ $group->name }}</span></span>
                            <span class="assessment-group-picker-option__check flex h-5 w-5 shrink-0 items-center justify-center rounded border {{ $isSelected ? 'border-emerald-400 bg-emerald-500' : 'border-white/20' }}" data-assessment-group-picker-check>{{ $isSelected ? '✓' : '' }}</span>
                        </button>
                    @endforeach
                </div>
                @error('group_id')<div class="mt-3 text-sm text-red-400">{{ $message }}</div>@enderror
                @error('group_ids')<div class="mt-3 text-sm text-red-400">{{ $message }}</div>@enderror
            </div>
        </x-admin.modal>

        <section class="surface-table mobile-records-surface">
            <div class="admin-grid-meta admin-grid-meta--controls">
                <div>
                    <div class="admin-grid-meta__title">{{ __('workflow.assessments.index.table.title') }}</div>
                    <div class="admin-grid-meta__summary">{{ __('crud.common.badges.in_view', ['count' => number_format($filteredCount)]) }}</div>
                </div>
                <div class="admin-toolbar__controls">
                    @unless ($archiveReadOnly)
                        <div class="admin-filter-field admin-filter-field--course">
                            <label class="sr-only" for="assessment-course-filter">{{ __('workflow.assessments.index.filters.course') }}</label>
                            <select id="assessment-course-filter" wire:model.live="courseFilter" data-record-label="course">
                                <option value="all">{{ __('workflow.assessments.index.filters.all_courses') }}</option>
                                @foreach ($courses as $course)
                                    <option value="{{ $course->id }}">{{ $course->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endunless
                    @unless ($archiveReadOnly)
                    <div class="admin-filter-field">
                        <label class="sr-only" for="assessment-status-filter">{{ __('workflow.assessments.index.table.headers.status') }}</label>
                        <select id="assessment-status-filter" wire:model.live="statusFilter">
                            <option value="active">{{ __('crud.common.status_options.active') }}</option>
                            <option value="all">{{ __('crud.common.filters.all_statuses') }}</option>
                        </select>
                    </div>
                    @endunless
                    @if (! $archiveReadOnly && auth()->user()->can('assessments.create'))
                        <x-add-action-button wire:click="create" :label="__('workflow.assessments.index.form.create_title')" />
                    @endif
                </div>
            </div>

            @if ($assessments->isEmpty())
                <div class="admin-empty-state">{{ __('workflow.assessments.index.table.empty') }}</div>
            @else
                <div class="assessment-index-table-scroll overflow-x-auto">
                    <table class="w-full text-sm assessment-index-table">
                        <thead>
                            <tr>
                                <th data-table-number-column class="w-[4%] px-2 py-3 text-center font-medium">#</th>
                                <th class="w-[22%] px-4 py-3 text-left font-medium">{{ __('workflow.assessments.index.table.headers.assessment') }}</th>
                                <th class="w-[20%] px-4 py-3 text-left font-medium">{{ __('workflow.assessments.index.form.course') }}</th>
                                <th class="w-[13%] px-3 py-3 text-left font-medium">{{ __('workflow.assessments.index.table.headers.schedule') }}</th>
                                <th class="w-[10%] px-2 py-3 text-left font-medium">{{ __('workflow.assessments.index.table.headers.results') }}</th>
                                <th class="w-[11%] px-3 py-3 text-left font-medium">{{ __('workflow.assessments.index.table.headers.average') }}</th>
                                <th class="admin-actions-column w-[20%] px-3 py-3 text-center font-medium">{{ __('workflow.assessments.index.table.headers.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-700">
                            @foreach ($assessments as $assessment)
                                @php
                                    $assessmentGroups = $assessment->groups->isNotEmpty()
                                        ? $assessment->groups
                                        : collect([$assessment->group])->filter();
                                @endphp
                                <tr>
                                    <td class="px-2 py-3 text-center text-neutral-400">{{ $assessments->firstItem() + $loop->index }}</td>
                                    <td class="px-4 py-3">
                                        <div class="truncate whitespace-nowrap font-medium" title="{{ $assessment->title }}">{{ $assessment->title }}</div>
                                        <div class="text-xs text-neutral-500">
                                            {{ $assessment->type?->name ?: __('workflow.common.not_available') }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3"><div class="truncate" title="{{ $assessmentGroups->pluck('course.name')->filter()->unique()->implode(', ') }}"><span class="record-course-name">{{ $assessmentGroups->pluck('course.name')->filter()->unique()->implode(', ') ?: __('workflow.common.not_available') }}</span></div></td>
                                    <td class="px-5 py-3">
                                        <div>{{ \App\Support\DateDisplay::html($assessment->due_at?->format('d-m-Y') ?: __('workflow.common.not_available')) }}</div>
                                    </td>
                                    <td class="px-5 py-3">{{ number_format($assessment->results_count) }}</td>
                                    <td class="px-3 py-3">
                                        @if ($assessment->results_avg_score !== null)
                                            <span dir="ltr">{{ number_format((float) $assessment->results_avg_score, 0) }}%</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-5 py-3 text-end">
                                        <div class="admin-action-cluster admin-action-cluster--end">
                                            @can('assessment-results.view')
                                                <x-open-action-button :href="route('assessments.results', array_filter(['assessment' => $assessment, 'archive_course_id' => $archiveCourseId]))" wire:navigate :label="__('crud.common.actions.open')" />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($assessments->hasPages())
                    <div class="border-t border-white/8 px-5 py-4 lg:px-6">
                        {{ $assessments->links() }}
                    </div>
                @endif
            @endif
        </section>
    </div>
</div>
