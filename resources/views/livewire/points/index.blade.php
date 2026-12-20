<?php

use App\Livewire\Concerns\AuthorizesPermissions;
use App\Livewire\Concerns\AuthorizesTeacherAssignments;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\PointTransaction;
use App\Models\PointType;
use App\Models\Student;
use App\Services\Landlord\CurrentModuleAccess;
use App\Services\PointLedgerService;
use App\Support\ArabicSearch;
use Illuminate\Database\Eloquent\Builder;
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

    #[Locked]
    public ?int $editingTransactionId = null;

    public string $editingStudentName = '';

    public ?int $selectedStudentId = null;

    public ?int $selectedCourseId = null;

    public ?int $manual_point_type_id = null;
    public string $manual_notes = '';

    public string $search = '';

    public string $stateFilter = 'active';

    public string $sortField = 'entered_at';

    public string $sortDirection = 'desc';

    public int $perPage = 15;

    public bool $showFormModal = false;

    public bool $showVoidModal = false;

    public ?int $voidTransactionId = null;

    public string $void_reason = '';

    protected array $sortableFields = [
        'entered_at',
        'points',
        'point_type',
        'state',
        'student',
    ];

    public function mount(?int $archiveCourseId = null, bool $archiveReadOnly = false): void
    {
        $this->authorizePermission('points.view');
        $this->archiveCourseId = $archiveCourseId;
        $this->archiveReadOnly = $archiveReadOnly;
        if ($archiveCourseId) {
            $this->stateFilter = 'all';
        }
        $this->resetManualForm();
    }

    public function with(): array
    {
        $transactionsQuery = $this->visiblePointTransactionsQuery(
            PointTransaction::query()->with([
                'enteredBy',
                'pointType',
                'policy',
                'voidedBy',
                'enrollment.group.course',
                'student.parentProfile',
            ])
        )
            ->when(filled($this->search), function (Builder $query) {
                ArabicSearch::whereAllTokens($query, $this->search, function (Builder $builder, string $token): void {
                    $search = '%'.$token.'%';
                    $builder
                        ->whereHas('student', fn (Builder $studentQuery) => $studentQuery->whereMatchesSearchToken($token))
                        ->orWhereHas('enrollment.group.course', fn (Builder $courseQuery) => $courseQuery->where('name', 'like', $search))
                        ->orWhereHas('pointType', fn (Builder $typeQuery) => $typeQuery->where('name', 'like', $search))
                        ->orWhere('notes', 'like', $search);
                });
            })
            ->when($this->archiveCourseId, fn (Builder $query) => $query->whereNull('voided_at'))
            ->when(! $this->archiveCourseId && $this->stateFilter === 'active', fn (Builder $query) => $query->effectiveActive())
            ->when(! $this->archiveCourseId && $this->stateFilter === 'voided', fn (Builder $query) => $query->whereNotNull('voided_at'));
        $this->applyPointSort($transactionsQuery);

        $usesCourses = app(CurrentModuleAccess::class)->enabled('classes');
        $courseOptions = $studentOptions = collect();
        if ($this->showFormModal && $usesCourses) {
            $eligible = $this->availableEnrollmentsQuery()
                ->when($this->editingTransactionId, fn ($query) => $query->where('student_id', $this->selectedStudentId));
            $courseOptions = Course::query()
                ->whereIn('id', Group::query()->whereIn('id', $eligible->select('group_id'))->select('course_id'))
                ->orderBy('name')->get(['id', 'name']);
        }
        if ($this->showFormModal && ! $this->editingTransactionId && (! $usesCourses || $this->selectedCourseId)) {
            $studentOptions = $this->scopeStudentsQuery(Student::query()->where('status', 'active'))
                ->when($usesCourses, fn ($query) => $query->whereIn('id', $this->availableEnrollmentsQuery($this->selectedCourseId)->select('student_id')))
                ->with('parentProfile')->orderBy('first_name')->orderBy('last_name')->get();
        }

        return [
            'transactions' => $transactionsQuery->paginate($this->perPage),
            'filteredCount' => (clone $transactionsQuery)->count(),
            'usesCourses' => $usesCourses,
            'courseOptions' => $courseOptions,
            'studentOptions' => $studentOptions,
            'manualPointTypes' => PointType::query()
                ->where('is_active', true)
                ->where('allow_manual_entry', true)
                ->where('default_points', '!=', 0)
                ->where(fn (Builder $query) => $query->where('allow_negative', true)->orWhere('default_points', '>', 0))
                ->orderBy('name')
                ->get(),
        ];
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStateFilter(): void
    {
        $this->resetPage();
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
            $this->sortDirection = in_array($field, ['student', 'point_type', 'state'], true) ? 'asc' : 'desc';
        }

        $this->resetPage();
    }

    public function updatedSelectedCourseId(): void
    {
        if (! $this->editingTransactionId) {
            $this->selectedStudentId = null;
        }
        $this->resetValidation(['selectedCourseId', 'selectedStudentId']);
    }

    public function openCreateModal(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('points.create-manual');

        $this->resetManualForm();
        $this->showFormModal = true;
    }

    public function closeFormModal(): void
    {
        $this->resetManualForm();
        $this->showFormModal = false;
    }

    public function editManual(int $transactionId): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('points.create-manual');

        $transaction = $this->visiblePointTransactionsQuery(PointTransaction::query()->with('student'))
            ->findOrFail($transactionId);

        if ($transaction->source_type !== 'manual' || $transaction->voided_at) {
            $this->addError('manual_point_type_id', __('workflow.points.errors.edit_manual_only'));

            return;
        }

        $this->editingTransactionId = $transaction->id;
        $this->editingStudentName = $transaction->student?->full_name ?? '';
        $this->selectedStudentId = $transaction->student_id;
        $this->selectedCourseId = $transaction->enrollment?->group?->course_id;
        $this->manual_point_type_id = $transaction->point_type_id;
        $this->manual_notes = (string) $transaction->notes;
        $this->showFormModal = true;

        $this->resetValidation();
    }

    public function saveManual(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('points.create-manual');

        $modules = app(CurrentModuleAccess::class);
        $modules->ensure('points_rewards');
        $usesCourses = $modules->enabled('classes');
        $validated = $this->validate([
            'selectedStudentId' => ['required', 'exists:students,id'],
            'selectedCourseId' => [$usesCourses ? 'required' : 'nullable', 'integer'],
            'manual_point_type_id' => ['required', 'exists:point_types,id'],
            'manual_notes' => ['required', 'string', 'max:500'],
        ], [], [
            'selectedStudentId' => __('workflow.points.workbench.form.student'),
            'selectedCourseId' => __('workflow.points.workbench.table.headers.course'),
        ]);

        $pointType = PointType::query()->findOrFail((int) $validated['manual_point_type_id']);
        $points = (int) $pointType->default_points;

        if (! $pointType->is_active || ! $pointType->allow_manual_entry || $points === 0) {
            $this->addError('manual_point_type_id', __('workflow.points.errors.invalid_manual_point_type'));

            return;
        }

        if (! $pointType->allow_negative && $points < 0) {
            $this->addError('manual_point_type_id', __('workflow.points.errors.negative_not_allowed'));

            return;
        }

        $ledger = app(PointLedgerService::class);
        $notes = trim($validated['manual_notes']);
        $student = $this->scopeStudentsQuery(Student::query()->where('status', 'active'))
            ->findOrFail($validated['selectedStudentId']);
        $this->authorizeScopedStudentAccess($student);

        $student->getConnection()->transaction(function () use ($student, $ledger, $pointType, $points, $notes, $usesCourses) {
            $transaction = null;
            if ($this->editingTransactionId) {
                $transaction = $this->visiblePointTransactionsQuery(PointTransaction::query())
                    ->where('student_id', $student->id)->lockForUpdate()->findOrFail($this->editingTransactionId);
                if ($transaction->source_type !== 'manual' || $transaction->voided_at) {
                    throw ValidationException::withMessages(['manual_point_type_id' => __('workflow.points.errors.edit_manual_only')]);
                }
            }

            $previous = $transaction?->enrollment;
            $enrollment = $previous;
            if ($usesCourses) {
                $enrollment = $this->availableEnrollmentsQuery($this->selectedCourseId)
                    ->where('student_id', $student->id)->lockForUpdate()->first();
                if (! $enrollment) {
                    throw ValidationException::withMessages(['selectedCourseId' => __('workflow.points.errors.invalid_course_enrollment')]);
                }
            }

            if ($transaction) {
                $transaction->update([
                    'enrollment_id' => $enrollment?->id,
                    'point_type_id' => $pointType->id,
                    'points' => $transaction->point_type_id == $pointType->id ? $transaction->points : $points,
                    'notes' => $notes,
                ]);
            } else {
                $created = $enrollment
                    ? $ledger->recordManualPoints($enrollment, $pointType, $points, $notes)
                    : $ledger->recordManualStudentPoints($student, $pointType, $points, $notes);
                if (! $created) {
                    throw ValidationException::withMessages(['manual_point_type_id' => __('workflow.points.errors.invalid_manual_point_type')]);
                }
            }

            if ($previous && ! $previous->is($enrollment)) {
                $ledger->syncEnrollmentCaches($previous);
            }
            if ($enrollment) {
                $ledger->syncEnrollmentCaches($enrollment);
            }
        });

        session()->flash(
            'status',
            $this->editingTransactionId
                ? __('workflow.points.messages.updated')
                : __('workflow.points.messages.created'),
        );

        $this->closeFormModal();
    }

    public function saveManualAndNew(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $courseId = $this->selectedCourseId;
        $pointTypeId = $this->manual_point_type_id;
        $this->saveManual();

        if (! $this->showFormModal && ! $this->getErrorBag()->any()) {
            $this->selectedCourseId = $courseId;
            $this->manual_point_type_id = $pointTypeId;
            $this->showFormModal = true;
        }
    }

    public function openVoidModal(int $transactionId): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('points.void');

        $this->visiblePointTransactionsQuery(PointTransaction::query())
            ->whereNull('voided_at')
            ->findOrFail($transactionId);

        $this->voidTransactionId = $transactionId;
        $this->void_reason = '';
        $this->showVoidModal = true;
        $this->resetValidation(['void_reason']);
    }

    public function closeVoidModal(): void
    {
        $this->showVoidModal = false;
        $this->voidTransactionId = null;
        $this->void_reason = '';
        $this->resetValidation(['void_reason']);
    }

    public function voidSelected(): void
    {
        abort_if($this->archiveReadOnly, 403);
        $this->authorizePermission('points.void');

        $validated = $this->validate([
            'void_reason' => ['required', 'string', 'max:500'],
        ], [], [
            'void_reason' => __('workflow.points.void.form.reason'),
        ]);

        if (! $this->voidTransactionId) {
            $this->addError('void_reason', __('workflow.points.errors.void_transaction_missing'));

            return;
        }

        $transaction = $this->visiblePointTransactionsQuery(PointTransaction::query())
            ->whereKey($this->voidTransactionId)
            ->first();

        if (! $transaction) {
            $this->addError('void_reason', __('workflow.points.errors.void_transaction_missing'));

            return;
        }

        if ($transaction->voided_at) {
            $this->closeVoidModal();

            return;
        }

        $transaction->update([
            'voided_at' => now(),
            'voided_by' => auth()->id(),
            'void_reason' => $validated['void_reason'],
        ]);

        $enrollment = $transaction->enrollment_id
            ? $this->scopeEnrollmentsQuery(Enrollment::query()->with('student'))->find($transaction->enrollment_id)
            : null;

        if ($enrollment) {
            app(PointLedgerService::class)->syncEnrollmentCaches($enrollment->fresh(['student']));
        }

        if ($this->editingTransactionId === $transaction->id) {
            $this->resetManualForm();
            $this->showFormModal = false;
        }

        $this->closeVoidModal();

        session()->flash('status', __('workflow.points.messages.voided'));
    }

    public function resetManualForm(): void
    {
        $this->editingTransactionId = null;
        $this->editingStudentName = '';
        $this->selectedStudentId = null;
        $this->selectedCourseId = null;
        $this->manual_point_type_id = null;
        $this->manual_notes = '';
        $this->resetValidation();
    }

    protected function availableEnrollmentsQuery(?int $courseId = null): Builder
    {
        return $this->scopeEnrollmentsQuery(Enrollment::query())
            ->where('status', 'active')->whereNull('course_finished_at')
            ->whereHas('student', fn ($student) => $student->where('status', 'active'))
            ->whereHas('group', fn ($group) => $group->where('is_active', true)
                ->when($courseId !== null, fn ($query) => $query->where('course_id', $courseId))
                ->whereHas('course', fn ($course) => $course->where('is_active', true)
                    ->where('awards_points', true)->whereNull('finished_at')));
    }

    protected function visiblePointTransactionsQuery(Builder $query): Builder
    {
        $query = $this->scopePointTransactionsQuery($query);

        if ($this->archiveCourseId) {
            return $query->whereHas('enrollment.group', fn (Builder $groupQuery) => $groupQuery->where('course_id', $this->archiveCourseId));
        }

        return $query
            ->where(function (Builder $transactionQuery): void {
                $transactionQuery
                    ->whereNull('enrollment_id')
                    ->orWhereHas('enrollment', fn (Builder $enrollmentQuery) => $enrollmentQuery
                        ->whereNull('course_finished_at')
                        ->whereHas('group.course', fn (Builder $courseQuery) => $courseQuery->where('is_active', true)->where('awards_points', true))
                        ->whereDoesntHave('group.course', fn (Builder $courseQuery) => $courseQuery->whereNotNull('finished_at')));
            });
    }

    protected function applyPointSort(Builder $query): void
    {
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';

        match ($this->sortField) {
            'points' => $query->orderBy('points', $direction)->orderByDesc('id'),
            'point_type' => $query
                ->orderBy(
                    PointType::query()
                        ->select('name')
                        ->whereColumn('point_types.id', 'point_transactions.point_type_id')
                        ->limit(1),
                    $direction,
                )
                ->orderByDesc('id'),
            'state' => $query->orderByRaw('case when voided_at is null then 0 else 1 end '.($direction === 'desc' ? 'desc' : 'asc'))->orderByDesc('id'),
            'student' => $query
                ->orderBy(
                    Student::query()
                        ->select('first_name')
                        ->whereColumn('students.id', 'point_transactions.student_id')
                        ->limit(1),
                    $direction,
                )
                ->orderBy(
                    Student::query()
                        ->select('last_name')
                        ->whereColumn('students.id', 'point_transactions.student_id')
                        ->limit(1),
                    $direction,
                )
                ->orderByDesc('id'),
            default => $query->orderBy('entered_at', $direction)->orderBy('id', $direction),
        };
    }

    protected function sortIndicator(string $field): string
    {
        if ($this->sortField !== $field) {
            return '';
        }

        return $this->sortDirection === 'asc' ? '↑' : '↓';
    }
}; ?>

<div class="page-stack">
    <section class="page-hero p-6 lg:p-8">
        <div class="eyebrow">{{ __('ui.nav.tracking') }}</div>
        <h1 class="font-display mt-4 text-4xl leading-none text-white md:text-5xl">{{ __('workflow.points.workbench.title') }}</h1>
    </section>

    @if (session('status'))
        <div class="flash-success px-4 py-3 text-sm">{{ session('status') }}</div>
    @endif

    <section class="surface-table points-ledger-surface standard-mobile-table">
        <div class="admin-grid-meta admin-grid-meta--controls">
            <div class="admin-grid-meta__title">{{ __('workflow.points.workbench.table.title') }}</div>
            <div class="admin-toolbar__controls admin-toolbar__controls--compact">
                <div class="admin-filter-field">
                    <label class="sr-only" for="points-search">{{ __('crud.common.filters.search') }}</label>
                    <input id="points-search" wire:model.live.debounce.500ms="search" type="text" placeholder="{{ __('crud.common.filters.search_placeholder') }}">
                </div>

                @unless ($archiveReadOnly)
                <div class="admin-filter-field">
                    <label class="sr-only" for="points-state-filter">{{ __('workflow.points.workbench.filters.state') }}</label>
                    <select id="points-state-filter" wire:model.live="stateFilter">
                        <option value="all">{{ __('workflow.points.workbench.filters.all_states') }}</option>
                        <option value="active">{{ __('workflow.common.ledger_state.active') }}</option>
                        <option value="voided">{{ __('workflow.common.ledger_state.voided') }}</option>
                    </select>
                </div>
                @endunless

                <div class="admin-toolbar__actions">
                    @if (! $archiveReadOnly && auth()->user()->can('points.create-manual'))
                        <x-add-action-button wire:click="openCreateModal" :label="__('workflow.points.workbench.create')" />
                    @endif
                </div>
            </div>
        </div>

        @if ($transactions->isEmpty())
            <div class="admin-empty-state">{{ __('workflow.points.workbench.table.empty') }}</div>
        @else
            <div class="points-ledger-desktop overflow-x-auto">
                <table class="points-ledger-table table-content text-sm" data-has-void-reason="{{ ! $archiveReadOnly && $stateFilter !== 'active' ? 'true' : 'false' }}" data-shows-state="{{ ! $archiveReadOnly && $stateFilter === 'all' ? 'true' : 'false' }}">
                    <thead>
                        <tr>
                            <th class="points-ledger-col--student px-3 py-4 text-left">
                                <button type="button" wire:click="sortBy('student')" class="inline-flex items-center gap-2 font-medium text-inherit">
                                    {{ __('workflow.points.workbench.table.headers.student') }} <span>{{ $this->sortIndicator('student') }}</span>
                                </button>
                            </th>
                            <th class="points-ledger-col--type px-3 py-4 text-left">
                                <button type="button" wire:click="sortBy('point_type')" class="inline-flex items-center gap-2 font-medium text-inherit">
                                    {{ __('workflow.points.workbench.table.headers.type') }} <span>{{ $this->sortIndicator('point_type') }}</span>
                                </button>
                            </th>
                            <th class="points-ledger-col--points px-3 py-4 text-left">
                                <button type="button" wire:click="sortBy('points')" class="inline-flex items-center gap-2 font-medium text-inherit">
                                    {{ __('workflow.points.workbench.table.headers.points') }} <span>{{ $this->sortIndicator('points') }}</span>
                                </button>
                            </th>
                            <th class="points-ledger-col--source px-3 py-4 text-left">{{ __('workflow.points.workbench.table.headers.source') }}</th>
                            <th class="points-ledger-col--entered px-3 py-4 text-left">
                                <button type="button" wire:click="sortBy('entered_at')" class="inline-flex items-center gap-2 font-medium text-inherit">
                                    {{ __('workflow.points.workbench.table.headers.entered_at') }} <span>{{ $this->sortIndicator('entered_at') }}</span>
                                </button>
                            </th>
                            <th class="points-ledger-col--course px-3 py-4 text-left">{{ __('workflow.points.workbench.table.headers.course') }}</th>
                            @if (! $archiveReadOnly && $stateFilter === 'all')
                                <th class="points-ledger-col--state px-3 py-4 text-left">
                                    <button type="button" wire:click="sortBy('state')" class="inline-flex items-center gap-2 font-medium text-inherit">
                                        {{ __('workflow.points.workbench.table.headers.state') }} <span>{{ $this->sortIndicator('state') }}</span>
                                    </button>
                                </th>
                            @endif
                            @if (! $archiveReadOnly && $stateFilter !== 'active')
                                <th class="points-ledger-col--void-reason px-3 py-4 text-left">{{ __('workflow.points.workbench.table.headers.void_reason') }}</th>
                            @endif
                            <th class="admin-actions-column points-ledger-col--actions px-3 py-4 text-center">{{ __('workflow.points.workbench.table.headers.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/6">
                        @foreach ($transactions as $transaction)
                            @php
                                $sourceTranslationKey = 'workflow.common.source_type.' . $transaction->source_type;
                                $sourceLabel = trans()->has($sourceTranslationKey)
                                    ? __($sourceTranslationKey)
                                    : str($transaction->source_type)->headline();
                                $state = $archiveReadOnly ? 'active' : $transaction->effectiveState();
                            @endphp
                            <tr
                                @class([
                                    'opacity-60' => $state !== 'active',
                                    'points-ledger-row--voided' => $state === 'voided',
                                ])
                                @if ($state === 'voided') data-points-ledger-voided="{{ $transaction->id }}" @endif
                            >
                                <td class="points-ledger-col--student table-cell-name px-3 py-4">
                                    @if ($transaction->student)
                                        <div class="student-inline">
                                            <x-student-avatar :student="$transaction->student" size="sm" />
                                            <div class="student-inline__body">
                                                <div class="record-person-name student-inline__name whitespace-nowrap" data-points-ledger-strike>{{ $transaction->student->full_name }}</div>
                                            </div>
                                        </div>
                                    @else
                                        <span class="text-white" data-points-ledger-strike>{{ __('crud.common.not_available') }}</span>
                                    @endif
                                </td>
                                <td class="points-ledger-col--type whitespace-nowrap px-3 py-4 text-white" data-points-ledger-strike>{{ $transaction->pointType?->name ?: __('workflow.common.not_available') }}</td>
                                <td class="points-ledger-col--points px-3 py-4">
                                    <span
                                        @class([
                                            'status-text',
                                            'status-text--emerald' => $state !== 'voided' && $transaction->points >= 0,
                                            'status-text--rose' => $state !== 'voided' && $transaction->points < 0,
                                        ])
                                        data-points-ledger-value
                                        data-points-ledger-strike
                                    >{{ $transaction->points }}</span>
                                </td>
                                <td class="points-ledger-col--source px-3 py-4 text-neutral-300" data-points-ledger-strike>{{ $sourceLabel }}</td>
                                <td class="points-ledger-col--entered px-3 py-4 text-neutral-300">
                                    <span class="points-ledger-entered-at" dir="ltr">
                                        <span data-points-ledger-strike>{{ \App\Support\DateDisplay::html($transaction->entered_at?->format('d-m-Y')) }}</span>
                                        <span data-points-ledger-strike>{{ $transaction->entered_at?->format('H:i') }}</span>
                                    </span>
                                </td>
                                <td class="points-ledger-col--course px-3 py-4 text-neutral-300">
                                    <div class="points-ledger-course-name font-medium text-white" title="{{ $transaction->enrollment?->group?->course?->name }}" data-points-ledger-strike><span class="record-course-name">{{ $transaction->enrollment?->group?->course?->name ?: __('workflow.common.no_course') }}</span></div>
                                </td>
                                @if (! $archiveReadOnly && $stateFilter === 'all')
                                    <td class="points-ledger-col--state px-3 py-4">
                                        <span
                                            @class([
                                                'status-text',
                                                'status-text--emerald' => $state === 'active',
                                                'status-text--amber' => $state === 'inactive_source',
                                                'status-text--rose' => $state === 'voided',
                                            ])
                                            data-points-ledger-state="{{ $state }}"
                                            data-points-ledger-strike
                                        >{{ __('workflow.common.ledger_state.'.$state) }}</span>
                                    </td>
                                @endif
                                @if (! $archiveReadOnly && $stateFilter !== 'active')
                                    <td class="points-ledger-col--void-reason max-w-xs px-3 py-4 text-neutral-300">
                                        @if ($transaction->voided_at)
                                            <div class="line-clamp-2">{{ $transaction->void_reason ?: __('crud.common.not_available') }}</div>
                                        @else
                                            <span class="text-neutral-500">{{ __('crud.common.not_available') }}</span>
                                        @endif
                                    </td>
                                @endif
                                <td class="points-ledger-col--actions px-3 py-4">
                                    <div class="flex flex-wrap justify-center gap-2">
                                        @if (! $archiveReadOnly && auth()->user()->can('points.create-manual') && $transaction->source_type === 'manual' && ! $transaction->voided_at)
                                            <button type="button" wire:click="editManual({{ $transaction->id }})" class="admin-icon-button points-ledger-action" title="{{ __('workflow.common.actions.edit') }}" aria-label="{{ __('workflow.common.actions.edit') }}"><x-admin-action-icon name="edit" /></button>
                                        @elseif (! $archiveReadOnly && auth()->user()->can('points.void') && ! $transaction->voided_at)
                                            <button type="button" wire:click="openVoidModal({{ $transaction->id }})" class="admin-icon-button admin-icon-button--danger points-ledger-action points-ledger-delete-action" title="{{ __('crud.common.actions.delete') }}" aria-label="{{ __('crud.common.actions.delete') }}" data-points-ledger-delete-action><x-admin-action-icon name="delete" /></button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="points-ledger-mobile">
                @foreach ($transactions as $transaction)
                    @php
                        $sourceTranslationKey = 'workflow.common.source_type.' . $transaction->source_type;
                        $sourceLabel = trans()->has($sourceTranslationKey)
                            ? __($sourceTranslationKey)
                            : str($transaction->source_type)->headline();
                        $state = $archiveReadOnly ? 'active' : $transaction->effectiveState();
                    @endphp
                    <article
                        @class([
                            'points-ledger-mobile__item',
                            'points-ledger-mobile__item--inactive' => $state !== 'active',
                            'points-ledger-mobile__item--voided' => $state === 'voided',
                        ])
                        wire:key="points-mobile-{{ $transaction->id }}"
                    >
                        <div class="points-ledger-mobile__header">
                            @if ($transaction->student)
                                <div class="student-inline min-w-0">
                                    <x-student-avatar :student="$transaction->student" size="sm" />
                                    <div class="student-inline__body min-w-0">
                                        <div class="record-person-name points-ledger-mobile__student-name" data-points-ledger-strike>{{ $transaction->student->full_name }}</div>
                                    </div>
                                </div>
                            @else
                                <span class="text-white" data-points-ledger-strike>{{ __('crud.common.not_available') }}</span>
                            @endif

                            <span
                                @class([
                                    'status-text',
                                    'status-text--emerald' => $state !== 'voided' && $transaction->points >= 0,
                                    'status-text--rose' => $state !== 'voided' && $transaction->points < 0,
                                ])
                                data-points-ledger-value
                                data-points-ledger-strike
                            >
                                <bdi>{{ $transaction->points }}</bdi>
                            </span>
                        </div>

                        <div class="points-ledger-mobile__course">
                            <span class="record-course-name" data-points-ledger-strike>{{ $transaction->enrollment?->group?->course?->name ?: __('workflow.common.no_course') }}</span>
                        </div>

                        <dl class="points-ledger-mobile__metrics">
                            <div>
                                <dt>{{ __('workflow.points.workbench.table.headers.entered_at') }}</dt>
                                <dd>
                                    <span class="points-ledger-entered-at" dir="ltr">
                                        <span data-points-ledger-strike>{{ \App\Support\DateDisplay::html($transaction->entered_at?->format('d-m-Y')) }}</span>
                                        <span data-points-ledger-strike>{{ $transaction->entered_at?->format('H:i') }}</span>
                                    </span>
                                </dd>
                            </div>
                            <div>
                                <dt>{{ __('workflow.points.workbench.table.headers.type') }}</dt>
                                <dd data-points-ledger-strike>{{ $transaction->pointType?->name ?: __('workflow.common.not_available') }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('workflow.points.workbench.table.headers.source') }}</dt>
                                <dd data-points-ledger-strike>{{ $sourceLabel }}</dd>
                            </div>
                            @if (! $archiveReadOnly && $stateFilter === 'all')
                                <div>
                                    <dt>{{ __('workflow.points.workbench.table.headers.state') }}</dt>
                                    <dd>
                                        <span
                                            @class([
                                                'status-text',
                                                'status-text--emerald' => $state === 'active',
                                                'status-text--amber' => $state === 'inactive_source',
                                                'status-text--rose' => $state === 'voided',
                                            ])
                                            data-points-ledger-state="{{ $state }}"
                                            data-points-ledger-strike
                                        >{{ __('workflow.common.ledger_state.'.$state) }}</span>
                                    </dd>
                                </div>
                            @endif
                            @if (! $archiveReadOnly && $stateFilter !== 'active')
                                <div class="points-ledger-mobile__void-reason">
                                    <dt>{{ __('workflow.points.workbench.table.headers.void_reason') }}</dt>
                                    <dd>{{ $transaction->voided_at ? ($transaction->void_reason ?: __('crud.common.not_available')) : __('crud.common.not_available') }}</dd>
                                </div>
                            @endif
                        </dl>

                        @if (! $archiveReadOnly && ((auth()->user()->can('points.create-manual') && $transaction->source_type === 'manual' && ! $transaction->voided_at) || (auth()->user()->can('points.void') && ! $transaction->voided_at)))
                            <div class="points-ledger-mobile__actions">
                                @if (auth()->user()->can('points.create-manual') && $transaction->source_type === 'manual')
                                    <button type="button" wire:click="editManual({{ $transaction->id }})" class="admin-icon-button points-ledger-action" title="{{ __('workflow.common.actions.edit') }}" aria-label="{{ __('workflow.common.actions.edit') }}"><x-admin-action-icon name="edit" /></button>
                                @elseif (auth()->user()->can('points.void') && ! $transaction->voided_at)
                                    <button type="button" wire:click="openVoidModal({{ $transaction->id }})" class="admin-icon-button admin-icon-button--danger points-ledger-action points-ledger-delete-action" title="{{ __('crud.common.actions.delete') }}" aria-label="{{ __('crud.common.actions.delete') }}" data-points-ledger-delete-action><x-admin-action-icon name="delete" /></button>
                                @endif
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>

            @if ($transactions->hasPages())
                <div class="border-t border-white/8 px-5 py-4 lg:px-6">
                    {{ $transactions->links() }}
                </div>
            @endif
        @endif
    </section>

    <x-admin.modal
        :show="$showFormModal"
        :title="$editingTransactionId ? __('workflow.points.workbench.form.edit_title') : __('workflow.points.workbench.form.title')"
        close-method="closeFormModal"
        max-width="fit"
        compact
    >
        <form wire:submit="saveManual" class="w-[min(28rem,calc(100vw-3rem))] space-y-3">
            <div class="space-y-3">
                @if ($usesCourses)
                    <div>
                        <label for="points-workbench-course" class="mb-1 block text-sm font-medium">{{ __('workflow.points.workbench.table.headers.course') }}</label>
                        <select id="points-workbench-course" wire:model.live="selectedCourseId" data-record-label="course" class="w-full rounded-xl px-4 py-3 text-sm">
                            <option value="">{{ __('workflow.points.workbench.form.select_course') }}</option>
                            @foreach ($courseOptions as $course)
                                <option value="{{ $course->id }}">{{ $course->name }}</option>
                            @endforeach
                        </select>
                        @if ($courseOptions->isEmpty())
                            <p class="mt-1 text-sm text-neutral-300">{{ __('workflow.points.workbench.form.no_courses') }}</p>
                        @endif
                        @error('selectedCourseId')
                            <div class="mt-1 text-sm text-red-400">{{ $message }}</div>
                        @enderror
                    </div>
                @endif
                <div wire:key="manual-student-{{ $selectedCourseId ?? 'none' }}">
                    <label for="points-workbench-student" class="mb-1 block text-sm font-medium">{{ __('workflow.points.workbench.form.student') }}</label>
                    @if ($editingTransactionId)
                        <input id="points-workbench-student" type="text" value="{{ $editingStudentName }}" readonly aria-readonly="true" data-points-edit-student-name class="w-full rounded-xl px-4 py-3 text-sm">
                    @else
                        <select id="points-workbench-student" wire:model.live="selectedStudentId" @disabled($usesCourses && ! $selectedCourseId) data-search-input="true" data-open-on-focus="true" data-hide-placeholder-option="true" data-search-placeholder="{{ __('workflow.common.student_name_placeholder') }}" class="w-full rounded-xl px-4 py-3 text-sm" data-record-label="person">
                            <option value="">{{ __('workflow.points.workbench.form.select_student') }}</option>
                            @foreach ($studentOptions as $student)
                                <option value="{{ $student->id }}">
                                    {{ $student->full_name }}
                                </option>
                            @endforeach
                        </select>
                    @endif
                    @error('selectedStudentId')
                        <div class="mt-1 text-sm text-red-400">{{ $message }}</div>
                    @enderror
                </div>

                <div>
                    <label for="points-workbench-type" class="mb-1 block text-sm font-medium">{{ __('workflow.points.form.point_type') }}</label>
                    <select id="points-workbench-type" wire:model="manual_point_type_id" data-search-input="true" data-open-on-focus="true" data-hide-placeholder-option="true" data-search-placeholder="{{ __('workflow.points.form.select_point_type') }}" class="w-full rounded-xl px-4 py-3 text-sm">
                        <option value="">{{ __('workflow.points.form.select_point_type') }}</option>
                        @foreach ($manualPointTypes as $pointType)
                            <option value="{{ $pointType->id }}">{{ $pointType->name }} ({{ $pointType->default_points > 0 ? '+'.$pointType->default_points : $pointType->default_points }})</option>
                        @endforeach
                    </select>
                    @error('manual_point_type_id')
                        <div class="mt-1 text-sm text-red-400">{{ $message }}</div>
                    @enderror
                </div>

                <div>
                    <label for="points-workbench-notes" class="mb-1 block text-sm font-medium">{{ __('workflow.points.form.notes') }}</label>
                    <textarea id="points-workbench-notes" wire:model="manual_notes" rows="3" required class="w-full rounded-xl px-4 py-3 text-sm"></textarea>
                    @error('manual_notes')
                        <div class="mt-1 text-sm text-red-400">{{ $message }}</div>
                    @enderror
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-start gap-2">
                @if ($editingTransactionId)
                    <button
                        type="submit"
                        class="admin-icon-button admin-icon-button--accent admin-modal-action-button"
                        title="{{ __('workflow.common.actions.update_point_entry') }}"
                        aria-label="{{ __('workflow.common.actions.update_point_entry') }}"
                        data-points-manual-update-action
                    >
                        <x-admin-action-icon name="save" class="admin-modal-action__icon" />
                    </button>
                    @if (auth()->user()->can('points.void'))
                        <x-delete-action-button
                            wire:click="openVoidModal({{ $editingTransactionId }})"
                            :label="__('crud.common.actions.delete')"
                            data-points-manual-delete-action
                        />
                    @endif
                @else
                    <x-admin.create-and-new-button click="saveManualAndNew" />
                @endif
            </div>
        </form>
    </x-admin.modal>

    <x-admin.modal
        :show="$showVoidModal"
        :title="__('workflow.points.void.title')"
        :description="__('workflow.points.void.description')"
        close-method="closeVoidModal"
        max-width="xl"
    >
        <form wire:submit="voidSelected" class="space-y-4">
            <div>
                <label for="point-void-reason" class="mb-1 block text-sm font-medium">{{ __('workflow.points.void.form.reason') }}</label>
                <textarea id="point-void-reason" wire:model="void_reason" rows="4" class="w-full rounded-xl px-4 py-3 text-sm"></textarea>
                @error('void_reason')
                    <div class="mt-1 text-sm text-red-400">{{ $message }}</div>
                @enderror
            </div>

            <div class="admin-action-cluster admin-action-cluster--end">
                <button type="submit" wire:loading.attr="disabled" wire:target="voidSelected" class="admin-icon-button admin-icon-button--danger admin-modal-action-button" title="{{ __('crud.common.actions.delete') }}" aria-label="{{ __('crud.common.actions.delete') }}" data-points-void-confirm-action>
                    <x-admin-action-icon name="delete" class="admin-modal-action__icon" />
                </button>
            </div>
        </form>
    </x-admin.modal>
</div>
