<?php

use App\Livewire\Concerns\AuthorizesPermissions;
use App\Livewire\Concerns\SupportsCreateAndNew;
use App\Models\Assessment;
use App\Models\AssessmentScoreBand;
use App\Models\AssessmentType;
use App\Models\AttendanceStatus;
use App\Models\QuranTest;
use App\Models\QuranTestType;
use App\Services\Landlord\CurrentModuleAccess;
use App\Services\QuranFinalTestRuleService;
use App\Services\QuranPartialTestRuleService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    use AuthorizesPermissions;
    use SupportsCreateAndNew;

    #[Locked]
    public string $section = 'all';

    public bool $embedded = false;

    protected array $reservedQuranTestTypeCodes = ['partial'];

    public ?int $attendance_status_editing_id = null;

    public string $attendance_status_name = '';

    public string $attendance_status_code = '';

    public string $attendance_status_scope = 'both';

    public string $attendance_status_default_points = '0';

    public string $attendance_status_color = '';

    public bool $attendance_status_is_present = false;

    public bool $attendance_status_is_default = false;

    public bool $attendance_status_is_active = true;

    public bool $showAttendanceStatusModal = false;

    public ?int $assessment_type_editing_id = null;

    public string $assessment_type_name = '';

    public string $assessment_type_code = '';

    public bool $assessment_type_is_scored = true;

    public string $assessment_type_grading_method = 'manual';

    public bool $assessment_type_is_active = true;

    public bool $showAssessmentTypeModal = false;

    public ?int $quran_test_type_editing_id = null;

    public string $quran_test_type_name = '';

    public string $quran_test_type_code = '';

    public string $quran_test_type_sort_order = '0';

    public bool $quran_test_type_is_active = true;

    public bool $showQuranTestTypeModal = false;

    public string $partial_test_fail_threshold = '5';

    public string $final_test_passed_from = '60';

    public function mount(string $section = 'all', bool $embedded = false): void
    {
        $this->authorizePermission('settings.manage');
        abort_unless(in_array($section, ['all', 'attendance', 'assessments', 'references'], true), 404);
        $this->section = $section;
        $this->embedded = $embedded;
        if ($section === 'attendance') {
            $this->authorizeAttendanceSettings();
        } elseif ($section === 'assessments') {
            $this->authorizeAssessmentSettings();
        } elseif ($section === 'references') {
            $this->authorizeReferenceSettings();
        } else {
            app(CurrentModuleAccess::class)->ensure('points_rewards');
            $this->loadPartialTestRuleSettings();
            $this->loadFinalTestRuleSettings();
        }
    }

    public function hydrate(): void
    {
        if ($this->section === 'attendance') {
            $this->authorizeAttendanceSettings();
        } elseif ($this->section === 'assessments') {
            $this->authorizeAssessmentSettings();
        } elseif ($this->section === 'references') {
            $this->authorizeReferenceSettings();
        } else {
            $this->authorizePermission('settings.manage');
            app(CurrentModuleAccess::class)->ensure('points_rewards');
        }
    }

    protected function authorizeAttendanceSettings(): void
    {
        $this->authorizePermission('settings.manage');
        abort_unless(in_array($this->section, ['all', 'attendance', 'references'], true), 403);
        $access = app(CurrentModuleAccess::class);
        abort_unless($access->enabled('student_attendance') || $access->enabled('teacher_attendance'), 403);
    }

    protected function authorizeAssessmentSettings(): void
    {
        $this->authorizePermission('settings.manage');
        abort_unless(in_array($this->section, ['all', 'assessments', 'references'], true), 403);
        app(CurrentModuleAccess::class)->ensure('assessments');
    }

    protected function authorizeReferenceSettings(): void
    {
        $this->authorizePermission('settings.manage');
        $access = app(CurrentModuleAccess::class);
        abort_unless(
            $access->enabled('student_attendance')
            || $access->enabled('teacher_attendance')
            || $access->enabled('assessments'),
            403,
        );
    }

    protected function authorizeQuranSettings(): void
    {
        $this->authorizePermission('settings.manage');
        abort_unless($this->section === 'all', 403);
        app(CurrentModuleAccess::class)->ensure('quran_tests');
    }

    public function attendanceStatusRules(): array
    {
        return [
            'attendance_status_code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('attendance_statuses', 'code')->ignore($this->attendance_status_editing_id),
            ],
            'attendance_status_color' => ['nullable', 'string', 'max:32'],
            'attendance_status_default_points' => app(CurrentModuleAccess::class)->enabled('points_rewards') ? ['required', 'integer'] : ['exclude'],
            'attendance_status_is_active' => ['boolean'],
            'attendance_status_is_default' => ['boolean'],
            'attendance_status_is_present' => ['boolean'],
            'attendance_status_name' => ['required', 'string', 'max:255'],
            'attendance_status_scope' => ['required', Rule::in(['student', 'teacher', 'both'])],
        ];
    }

    public function assessmentTypeRules(): array
    {
        return [
            'assessment_type_code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('assessment_types', 'code')->ignore($this->assessment_type_editing_id),
            ],
            'assessment_type_is_active' => ['boolean'],
            'assessment_type_is_scored' => ['boolean'],
            'assessment_type_grading_method' => ['required', 'in:manual,attendance'],
            'assessment_type_name' => ['required', 'string', 'max:255'],
        ];
    }

    public function deleteAssessmentType(int $assessmentTypeId): void
    {
        $this->authorizeAssessmentSettings();

        $assessmentType = AssessmentType::query()->findOrFail($assessmentTypeId);

        if (Assessment::query()->where('assessment_type_id', $assessmentType->id)->exists() || AssessmentScoreBand::query()->where('assessment_type_id', $assessmentType->id)->exists()) {
            $this->addError('assessmentTypeDelete', __('settings.tracking.errors.assessment_type_delete_linked'));

            return;
        }

        $assessmentType->delete();

        if ($this->assessment_type_editing_id === $assessmentTypeId) {
            $this->cancelAssessmentType();
        }

        session()->flash('status', __('settings.tracking.messages.assessment_type_deleted'));
    }

    public function deleteAttendanceStatus(int $attendanceStatusId): void
    {
        $this->authorizeAttendanceSettings();

        $attendanceStatus = AttendanceStatus::query()->findOrFail($attendanceStatusId);
        $wasDefault = $attendanceStatus->is_default;
        $attendanceStatus->delete();

        if ($wasDefault) {
            AttendanceStatus::query()
                ->where('is_active', true)
                ->orderByDesc('is_present')
                ->orderBy('id')
                ->first()
                ?->update(['is_default' => true]);
        }

        if ($this->attendance_status_editing_id === $attendanceStatusId) {
            $this->cancelAttendanceStatus();
        }

        session()->flash('status', __('settings.tracking.messages.attendance_status_deleted'));
    }

    public function deleteQuranTestType(int $quranTestTypeId): void
    {
        $this->authorizeQuranSettings();

        $quranTestType = QuranTestType::query()->findOrFail($quranTestTypeId);

        if (QuranTest::query()->where('quran_test_type_id', $quranTestType->id)->exists()) {
            $this->addError('quranTestTypeDelete', __('settings.tracking.errors.quran_test_type_delete_linked'));

            return;
        }

        $quranTestType->delete();

        if ($this->quran_test_type_editing_id === $quranTestTypeId) {
            $this->cancelQuranTestType();
        }

        session()->flash('status', __('settings.tracking.messages.quran_test_type_deleted'));
    }

    public function editAssessmentType(int $assessmentTypeId): void
    {
        $this->authorizeAssessmentSettings();

        $assessmentType = AssessmentType::query()->findOrFail($assessmentTypeId);

        $this->assessment_type_editing_id = $assessmentType->id;
        $this->assessment_type_name = $assessmentType->name;
        $this->assessment_type_code = $assessmentType->code;
        $this->assessment_type_is_scored = $assessmentType->is_scored;
        $this->assessment_type_grading_method = $assessmentType->grading_method;
        $this->assessment_type_is_active = $assessmentType->is_active;
        $this->showAssessmentTypeModal = true;

        $this->resetValidation();
    }

    public function editAttendanceStatus(int $attendanceStatusId): void
    {
        $this->authorizeAttendanceSettings();

        $attendanceStatus = AttendanceStatus::query()->findOrFail($attendanceStatusId);

        $this->attendance_status_editing_id = $attendanceStatus->id;
        $this->attendance_status_name = $attendanceStatus->name;
        $this->attendance_status_code = $attendanceStatus->code;
        $this->attendance_status_scope = $attendanceStatus->scope;
        $this->attendance_status_default_points = app(CurrentModuleAccess::class)->enabled('points_rewards') ? (string) $attendanceStatus->default_points : '0';
        $this->attendance_status_color = $attendanceStatus->color ?? '';
        $this->attendance_status_is_present = $attendanceStatus->is_present;
        $this->attendance_status_is_default = $attendanceStatus->is_default;
        $this->attendance_status_is_active = $attendanceStatus->is_active;
        $this->showAttendanceStatusModal = true;

        $this->resetValidation();
    }

    public function editQuranTestType(int $quranTestTypeId): void
    {
        $this->authorizeQuranSettings();

        $quranTestType = QuranTestType::query()->findOrFail($quranTestTypeId);

        $this->quran_test_type_editing_id = $quranTestType->id;
        $this->quran_test_type_name = $quranTestType->name;
        $this->quran_test_type_code = $quranTestType->code;
        $this->quran_test_type_sort_order = (string) $quranTestType->sort_order;
        $this->quran_test_type_is_active = $quranTestType->is_active;
        $this->showQuranTestTypeModal = true;

        $this->resetValidation();
    }

    public function openAttendanceStatusModal(): void
    {
        $this->authorizeAttendanceSettings();
        $this->cancelAttendanceStatus();
        $this->showAttendanceStatusModal = true;
    }

    public function closeAttendanceStatusModal(): void
    {
        $this->cancelAttendanceStatus();
    }

    public function openAssessmentTypeModal(): void
    {
        $this->authorizeAssessmentSettings();
        $this->cancelAssessmentType();
        $this->showAssessmentTypeModal = true;
    }

    public function closeAssessmentTypeModal(): void
    {
        $this->cancelAssessmentType();
    }

    public function openQuranTestTypeModal(): void
    {
        $this->authorizeQuranSettings();
        $this->cancelQuranTestType();
        $this->showQuranTestTypeModal = true;
    }

    public function closeQuranTestTypeModal(): void
    {
        $this->cancelQuranTestType();
    }

    public function quranTestTypeRules(): array
    {
        return [
            'quran_test_type_code' => [
                'required',
                'string',
                'max:50',
                Rule::notIn($this->reservedQuranTestTypeCodes),
                Rule::unique('quran_test_types', 'code')->ignore($this->quran_test_type_editing_id),
            ],
            'quran_test_type_is_active' => ['boolean'],
            'quran_test_type_name' => ['required', 'string', 'max:255'],
            'quran_test_type_sort_order' => ['required', 'integer', 'min:0'],
        ];
    }

    public function saveAssessmentType(): void
    {
        $this->authorizeAssessmentSettings();

        $validated = $this->validate($this->assessmentTypeRules());
        $gradingMethod = $this->assessment_type_editing_id
            ? AssessmentType::query()->findOrFail($this->assessment_type_editing_id)->grading_method
            : $validated['assessment_type_grading_method'];

        AssessmentType::query()->updateOrCreate(
            ['id' => $this->assessment_type_editing_id],
            [
                'code' => $validated['assessment_type_code'],
                'is_active' => $validated['assessment_type_is_active'],
                'grading_method' => $gradingMethod,
                'is_scored' => $gradingMethod === 'attendance' || $validated['assessment_type_is_scored'],
                'name' => $validated['assessment_type_name'],
            ],
        );

        session()->flash(
            'status',
            $this->assessment_type_editing_id
                ? __('settings.tracking.messages.assessment_type_updated')
                : __('settings.tracking.messages.assessment_type_created'),
        );
        $this->cancelAssessmentType();
    }

    public function saveAttendanceStatus(): void
    {
        $this->authorizeAttendanceSettings();

        $validated = $this->validate($this->attendanceStatusRules());

        if ($validated['attendance_status_is_default'] && (! $validated['attendance_status_is_active'] || ! in_array($validated['attendance_status_scope'], ['student', 'both'], true))) {
            $this->addError('attendance_status_is_default', __('settings.tracking.errors.default_requires_student_scope'));

            return;
        }

        if (! $validated['attendance_status_is_default'] && $this->attendance_status_editing_id && AttendanceStatus::query()->whereKey($this->attendance_status_editing_id)->where('is_default', true)->exists()) {
            $hasOtherDefault = AttendanceStatus::query()
                ->whereKeyNot($this->attendance_status_editing_id)
                ->where('is_default', true)
                ->where('is_active', true)
                ->whereIn('scope', ['student', 'both'])
                ->exists();

            if (! $hasOtherDefault) {
                $this->addError('attendance_status_is_default', __('settings.tracking.errors.default_attendance_required'));

                return;
            }
        }

        $attendanceStatus = AttendanceStatus::query()->updateOrCreate(
            ['id' => $this->attendance_status_editing_id],
            [
                'code' => $validated['attendance_status_code'],
                'color' => blank($validated['attendance_status_color']) ? null : $validated['attendance_status_color'],
                ...($this->attendance_status_editing_id ? [] : ['default_points' => 0]),
                ...(app(CurrentModuleAccess::class)->enabled('points_rewards') ? ['default_points' => (int) $validated['attendance_status_default_points']] : []),
                'is_active' => $validated['attendance_status_is_active'],
                'is_default' => $validated['attendance_status_is_default'],
                'is_present' => $validated['attendance_status_is_present'],
                'name' => $validated['attendance_status_name'],
                'scope' => $validated['attendance_status_scope'],
            ],
        );

        if ($attendanceStatus->is_default) {
            AttendanceStatus::query()
                ->whereKeyNot($attendanceStatus->id)
                ->update(['is_default' => false]);
        }

        session()->flash(
            'status',
            $this->attendance_status_editing_id
                ? __('settings.tracking.messages.attendance_status_updated')
                : __('settings.tracking.messages.attendance_status_created'),
        );
        $this->cancelAttendanceStatus();
    }

    public function saveQuranTestType(): void
    {
        $this->authorizeQuranSettings();

        if (in_array(mb_strtolower(trim($this->quran_test_type_code)), $this->reservedQuranTestTypeCodes, true)) {
            $this->addError('quran_test_type_code', __('settings.tracking.errors.quran_test_type_reserved'));

            return;
        }

        $validated = $this->validate($this->quranTestTypeRules());

        QuranTestType::query()->updateOrCreate(
            ['id' => $this->quran_test_type_editing_id],
            [
                'code' => $validated['quran_test_type_code'],
                'is_active' => $validated['quran_test_type_is_active'],
                'name' => $validated['quran_test_type_name'],
                'sort_order' => (int) $validated['quran_test_type_sort_order'],
            ],
        );

        session()->flash(
            'status',
            $this->quran_test_type_editing_id
                ? __('settings.tracking.messages.quran_test_type_updated')
                : __('settings.tracking.messages.quran_test_type_created'),
        );
        $this->cancelQuranTestType();
    }

    public function savePartialTestRules(): void
    {
        $this->authorizeQuranSettings();

        $validated = $this->validate([
            'partial_test_fail_threshold' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        app(QuranPartialTestRuleService::class)->store((int) $validated['partial_test_fail_threshold']);

        $this->loadPartialTestRuleSettings();

        session()->flash('status', __('settings.tracking.messages.partial_test_rules_saved'));
    }

    public function saveFinalTestRules(): void
    {
        $this->authorizeQuranSettings();

        $validated = $this->validate([
            'final_test_passed_from' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ]);

        $passedFrom = (float) $validated['final_test_passed_from'];
        app(QuranFinalTestRuleService::class)->storePassingGrade($passedFrom);

        $this->loadFinalTestRuleSettings();

        session()->flash('status', __('settings.tracking.messages.final_test_rules_saved'));
    }

    public function saveSaberRules(): void
    {
        $this->authorizeQuranSettings();

        $validated = $this->validate([
            'partial_test_fail_threshold' => ['required', 'integer', 'min:1', 'max:999'],
            'final_test_passed_from' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ]);

        $passedFrom = (float) $validated['final_test_passed_from'];

        app(QuranPartialTestRuleService::class)->store((int) $validated['partial_test_fail_threshold']);
        app(QuranFinalTestRuleService::class)->storePassingGrade($passedFrom);
        $this->loadPartialTestRuleSettings();
        $this->loadFinalTestRuleSettings();
        session()->flash('status', __('settings.tracking.messages.final_test_rules_saved'));
    }

    public function with(): array
    {
        $access = app(CurrentModuleAccess::class);
        $showAttendanceSettings = in_array($this->section, ['all', 'attendance', 'references'], true)
            && ($access->enabled('student_attendance') || $access->enabled('teacher_attendance'));
        $showAssessmentSettings = in_array($this->section, ['all', 'assessments', 'references'], true) && $access->enabled('assessments');

        return [
            'showAttendanceSettings' => $showAttendanceSettings,
            'showAssessmentSettings' => $showAssessmentSettings,
            'showPoints' => $access->enabled('points_rewards'),
            'pageTitle' => match ($this->section) {
                'attendance' => __('settings.tracking.sections.attendance_status.table'),
                'assessments' => __('settings.tracking.sections.assessment_type.table'),
                'references' => __('learning_progression.sections.reference_types.title'),
                default => __('ui.common.settings'),
            },
            'settingsRoute' => match ($this->section) {
                'attendance' => 'settings.attendance-statuses',
                'assessments' => 'settings.assessment-types',
                default => 'settings.points',
            },
            'assessmentTypes' => $showAssessmentSettings ? AssessmentType::query()->withCount('assessments')->orderBy('name')->get() : collect(),
            'attendanceStatuses' => $showAttendanceSettings ? AttendanceStatus::query()->orderBy('scope')->orderBy('name')->get() : collect(),
            'totals' => [
                'assessment_types' => $showAssessmentSettings ? AssessmentType::count() : 0,
                'attendance_statuses' => $showAttendanceSettings ? AttendanceStatus::count() : 0,
            ],
        ];
    }

    protected function cancelAssessmentType(): void
    {
        $this->assessment_type_editing_id = null;
        $this->assessment_type_name = '';
        $this->assessment_type_code = '';
        $this->assessment_type_is_scored = true;
        $this->assessment_type_grading_method = 'manual';
        $this->assessment_type_is_active = true;
        $this->showAssessmentTypeModal = false;
        $this->resetValidation();
    }

    protected function cancelAttendanceStatus(): void
    {
        $this->attendance_status_editing_id = null;
        $this->attendance_status_name = '';
        $this->attendance_status_code = '';
        $this->attendance_status_scope = 'both';
        $this->attendance_status_default_points = '0';
        $this->attendance_status_color = '';
        $this->attendance_status_is_present = false;
        $this->attendance_status_is_default = false;
        $this->attendance_status_is_active = true;
        $this->showAttendanceStatusModal = false;
        $this->resetValidation();
    }

    protected function cancelQuranTestType(): void
    {
        $this->quran_test_type_editing_id = null;
        $this->quran_test_type_name = '';
        $this->quran_test_type_code = '';
        $this->quran_test_type_sort_order = '0';
        $this->quran_test_type_is_active = true;
        $this->showQuranTestTypeModal = false;
        $this->resetValidation();
    }

    protected function loadPartialTestRuleSettings(): void
    {
        $this->partial_test_fail_threshold = (string) app(QuranPartialTestRuleService::class)->failThreshold();
    }

    protected function loadFinalTestRuleSettings(): void
    {
        $ranges = app(QuranFinalTestRuleService::class)->ranges();

        $this->final_test_passed_from = $this->formatRuleValue($ranges['passed']['from']);
    }

    protected function formatRuleValue(float $value): string
    {
        if ((float) (int) $value === $value) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}; ?>

<div class="{{ $embedded ? 'space-y-6' : 'page-stack settings-admin-page' }}">
    @unless ($embedded)
    <section class="page-hero p-6 lg:p-8">
        <h1 class="font-display mt-4 text-4xl leading-none text-white md:text-5xl">{{ $pageTitle }}</h1>
    </section>

    <x-settings.admin-nav section="dashboard" :current="$settingsRoute" />
    @endunless

    @if (session('status'))
        <div class="flash-success rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">{{ session('status') }}</div>
    @endif

    @if ($section === 'all')
    <livewire:settings.points :embedded="true" />
    @endif

    <div class="space-y-6">
        @if ($section === 'all')
        <section class="hidden">
            <div class="rounded-xl border border-neutral-200 p-5 dark:border-neutral-700">
                <div class="mb-4"><h2 class="text-lg font-semibold">{{ $attendance_status_editing_id ? __('settings.tracking.sections.attendance_status.edit') : __('settings.tracking.sections.attendance_status.create') }}</h2><p class="text-sm text-neutral-500">{{ __('settings.tracking.sections.attendance_status.copy') }}</p></div>
                <form wire:submit="saveAttendanceStatus" class="space-y-4">
                    <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.name') }}</label><input wire:model="attendance_status_name" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_name') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.code') }}</label><input wire:model="attendance_status_code" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_code') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.scope') }}</label><select wire:model="attendance_status_scope" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"><option value="both">{{ __('settings.tracking.scopes.both') }}</option><option value="student">{{ __('settings.tracking.scopes.student') }}</option><option value="teacher">{{ __('settings.tracking.scopes.teacher') }}</option></select>@error('attendance_status_scope') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        @if ($showPoints)
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.default_points') }}</label><input wire:model="attendance_status_default_points" type="number" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_default_points') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                        @endif
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.color') }}</label><input wire:model="attendance_status_color" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_color') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    </div>
                    <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_present" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.counts_as_present') }}</span></label>
                    <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_default" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.default_attendance_status') }}</span></label>
                    @error('attendance_status_is_default') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror
                    <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_active" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_active') }}</span></label>
                    @error('attendanceStatusDelete') <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div> @enderror
                    <div class="flex gap-3"><button type="submit" class="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white dark:bg-white dark:text-neutral-900">{{ $attendance_status_editing_id ? __('settings.tracking.actions.update_status') : __('settings.tracking.actions.create_status') }}</button>@if ($attendance_status_editing_id)<button type="button" wire:click="cancelAttendanceStatus" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium dark:border-neutral-700">{{ __('crud.common.actions.cancel') }}</button>@endif</div>
                </form>
            </div>

            <div class="rounded-xl border border-neutral-200 p-5 dark:border-neutral-700">
                <div class="mb-4"><h2 class="text-lg font-semibold">{{ $assessment_type_editing_id ? __('settings.tracking.sections.assessment_type.edit') : __('settings.tracking.sections.assessment_type.create') }}</h2><p class="text-sm text-neutral-500">{{ __('settings.tracking.sections.assessment_type.copy') }}</p></div>
                <form wire:submit="saveAssessmentType" class="space-y-4">
                    <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.name') }}</label><input wire:model="assessment_type_name" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('assessment_type_name') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.code') }}</label><input wire:model="assessment_type_code" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('assessment_type_code') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    @include('livewire.assessments.grading-method')
                    @if ($assessment_type_grading_method === 'manual')
                        <label class="flex items-center gap-3 text-sm"><input wire:model="assessment_type_is_scored" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_scored') }}</span></label>
                    @endif
                    <label class="flex items-center gap-3 text-sm"><input wire:model="assessment_type_is_active" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_active') }}</span></label>
                    @error('assessmentTypeDelete') <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div> @enderror
                    <div class="flex gap-3"><button type="submit" class="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white dark:bg-white dark:text-neutral-900">{{ $assessment_type_editing_id ? __('settings.tracking.actions.update_type') : __('settings.tracking.actions.create_type') }}</button>@if ($assessment_type_editing_id)<button type="button" wire:click="cancelAssessmentType" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium dark:border-neutral-700">{{ __('crud.common.actions.cancel') }}</button>@endif</div>
                </form>
            </div>

            <div class="rounded-xl border border-neutral-200 p-5 dark:border-neutral-700">
                <div class="mb-4"><h2 class="text-lg font-semibold">{{ $quran_test_type_editing_id ? __('settings.tracking.sections.quran_test_type.edit') : __('settings.tracking.sections.quran_test_type.create') }}</h2><p class="text-sm text-neutral-500">{{ __('settings.tracking.sections.quran_test_type.copy') }}</p></div>
                <form wire:submit="saveQuranTestType" class="space-y-4">
                    <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.name') }}</label><input wire:model="quran_test_type_name" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('quran_test_type_name') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.code') }}</label><input wire:model="quran_test_type_code" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('quran_test_type_code') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                        <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.sort_order') }}</label><input wire:model="quran_test_type_sort_order" type="number" min="0" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('quran_test_type_sort_order') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                    </div>
                    <label class="flex items-center gap-3 text-sm"><input wire:model="quran_test_type_is_active" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_active') }}</span></label>
                    @error('quranTestTypeDelete') <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div> @enderror
                    <div class="flex gap-3"><button type="submit" class="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white dark:bg-white dark:text-neutral-900">{{ $quran_test_type_editing_id ? __('settings.tracking.actions.update_type') : __('settings.tracking.actions.create_type') }}</button>@if ($quran_test_type_editing_id)<button type="button" wire:click="cancelQuranTestType" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium dark:border-neutral-700">{{ __('crud.common.actions.cancel') }}</button>@endif</div>
                </form>
            </div>
        </section>

        @endif
        <section class="space-y-6">
            @if ($showAttendanceSettings)
            <div class="overflow-hidden rounded-xl border border-neutral-200 dark:border-neutral-700">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 px-5 py-4 dark:border-neutral-700">
                    <div>
                        <div class="text-sm font-medium">{{ __('settings.tracking.sections.attendance_status.table') }}</div>
                        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('settings.tracking.sections.attendance_status.copy') }}</p>
                    </div>
                    <x-add-action-button wire:click="openAttendanceStatusModal" :label="__('settings.tracking.actions.create_status')" />
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-700">
                        <thead class="bg-neutral-50 dark:bg-neutral-900/60"><tr><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.name') }}</th><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.code') }}</th><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.scope') }}</th>@if ($showPoints)<th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.default_points') }}</th>@endif<th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.state') }}</th><th class="admin-actions-column px-5 py-3 text-center font-medium">{{ __('settings.tracking.table.actions') }}</th></tr></thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-700">
                            @foreach ($attendanceStatuses as $attendanceStatus)
                                <tr>
                                    <td class="px-5 py-3"><div class="font-medium">{{ $attendanceStatus->name }}</div><div class="text-xs text-neutral-500">{{ $attendanceStatus->is_present ? __('settings.tracking.labels.present_status') : __('settings.tracking.labels.non_present_status') }}</div>@if ($attendanceStatus->is_default)<div class="text-xs font-semibold text-emerald-600 dark:text-emerald-300">{{ __('settings.tracking.labels.default_attendance_status') }}</div>@endif</td>
                                    <td class="px-5 py-3">{{ $attendanceStatus->code }}</td>
                                    <td class="px-5 py-3">{{ __('settings.tracking.scopes.'.$attendanceStatus->scope) }}</td>
                                    @if ($showPoints)<td class="px-5 py-3">{{ $attendanceStatus->default_points }}</td>@endif
                                    <td class="px-5 py-3">{{ $attendanceStatus->is_active ? __('settings.common.states.active') : __('settings.common.states.inactive') }}</td>
                                    <td class="px-5 py-3"><div class="admin-action-cluster admin-action-cluster--end"><x-edit-action-button wire:click="editAttendanceStatus({{ $attendanceStatus->id }})" :label="__('crud.common.actions.edit')" data-settings-attendance-status-edit-action /></div></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            @endif
            @if ($showAssessmentSettings)
            <div class="overflow-hidden rounded-xl border border-neutral-200 dark:border-neutral-700">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 px-5 py-4 dark:border-neutral-700">
                    <div>
                        <div class="text-sm font-medium">{{ __('settings.tracking.sections.assessment_type.table') }}</div>
                        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('settings.tracking.sections.assessment_type.copy') }}</p>
                    </div>
                    <x-add-action-button wire:click="openAssessmentTypeModal" :label="__('settings.tracking.actions.create_type')" />
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-700">
                        <thead class="bg-neutral-50 dark:bg-neutral-900/60"><tr><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.type') }}</th><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.code') }}</th><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.assessments') }}</th><th class="px-5 py-3 text-left font-medium">{{ __('settings.tracking.table.state') }}</th><th class="admin-actions-column px-5 py-3 text-center font-medium">{{ __('settings.tracking.table.actions') }}</th></tr></thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-700">
                            @foreach ($assessmentTypes as $assessmentType)
                                <tr>
                                    <td class="px-5 py-3"><div class="font-medium">{{ $assessmentType->name }}</div><div class="text-xs text-neutral-500">{{ $assessmentType->is_scored ? __('settings.tracking.labels.scored') : __('settings.tracking.labels.unscored') }}</div></td>
                                    <td class="px-5 py-3">{{ $assessmentType->code }}</td>
                                    <td class="px-5 py-3">{{ $assessmentType->assessments_count }}</td>
                                    <td class="px-5 py-3">{{ $assessmentType->is_active ? __('settings.common.states.active') : __('settings.common.states.inactive') }}</td>
                                    <td class="px-5 py-3"><div class="admin-action-cluster admin-action-cluster--end"><x-edit-action-button wire:click="editAssessmentType({{ $assessmentType->id }})" :label="__('crud.common.actions.edit')" data-settings-assessment-type-edit-action /></div></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            @endif
        </section>
    </div>

    @if ($showAttendanceSettings)
    <x-admin.modal :show="$showAttendanceStatusModal" :title="$attendance_status_editing_id ? __('settings.tracking.sections.attendance_status.edit') : __('settings.tracking.sections.attendance_status.create')" :description="__('settings.tracking.sections.attendance_status.copy')" close-method="closeAttendanceStatusModal" max-width="4xl">
        <form wire:submit="saveAttendanceStatus" class="space-y-4">
            <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.name') }}</label><input wire:model="attendance_status_name" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_name') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
            <div class="grid gap-4 md:grid-cols-2">
                <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.code') }}</label><input wire:model="attendance_status_code" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_code') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.scope') }}</label><select wire:model="attendance_status_scope" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"><option value="both">{{ __('settings.tracking.scopes.both') }}</option><option value="student">{{ __('settings.tracking.scopes.student') }}</option><option value="teacher">{{ __('settings.tracking.scopes.teacher') }}</option></select>@error('attendance_status_scope') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                @if ($showPoints)
                <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.default_points') }}</label><input wire:model="attendance_status_default_points" type="number" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_default_points') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
                @endif
                <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.color') }}</label><input wire:model="attendance_status_color" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('attendance_status_color') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
            </div>
            <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_present" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.counts_as_present') }}</span></label>
            <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_default" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.default_attendance_status') }}</span></label>
            @error('attendance_status_is_default') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror
            <label class="flex items-center gap-3 text-sm"><input wire:model="attendance_status_is_active" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_active') }}</span></label>
            @error('attendanceStatusDelete') <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div> @enderror
            <div class="flex justify-end gap-3">
                <button type="button" wire:click="closeAttendanceStatusModal" class="pill-link">{{ __('crud.common.actions.cancel') }}</button>
                @if ($attendance_status_editing_id)
                    <x-delete-action-button wire:click="deleteAttendanceStatus({{ $attendance_status_editing_id }})" wire:confirm="{{ __('crud.common.confirm_delete.message') }}" :label="__('crud.common.actions.delete')" data-settings-attendance-status-delete-action />
                @endif
                @if ($attendance_status_editing_id)
                    <x-admin.save-button :label="__('settings.tracking.actions.update_status')" data-settings-attendance-status-save-action />
                @else
                    <x-admin.create-and-new-button click="saveAndNew('saveAttendanceStatus', 'openAttendanceStatusModal')" />
                @endif
            </div>
        </form>
    </x-admin.modal>

    @endif
    @if ($showAssessmentSettings)
    <x-admin.modal :show="$showAssessmentTypeModal" :title="$assessment_type_editing_id ? __('settings.tracking.sections.assessment_type.edit') : __('settings.tracking.sections.assessment_type.create')" :description="__('settings.tracking.sections.assessment_type.copy')" close-method="closeAssessmentTypeModal" max-width="3xl">
        <form wire:submit="saveAssessmentType" class="space-y-4">
            <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.name') }}</label><input wire:model="assessment_type_name" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('assessment_type_name') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
            <div><label class="mb-1 block text-sm font-medium">{{ __('settings.tracking.fields.code') }}</label><input wire:model="assessment_type_code" type="text" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900">@error('assessment_type_code') <div class="mt-1 text-sm text-red-600">{{ $message }}</div> @enderror</div>
            @include('livewire.assessments.grading-method')
            @if ($assessment_type_grading_method === 'manual')
                <label class="flex items-center gap-3 text-sm"><input wire:model="assessment_type_is_scored" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_scored') }}</span></label>
            @endif
            <label class="flex items-center gap-3 text-sm"><input wire:model="assessment_type_is_active" type="checkbox" class="rounded border-neutral-300 text-neutral-900"><span>{{ __('settings.tracking.fields.is_active') }}</span></label>
            @error('assessmentTypeDelete') <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div> @enderror
            <div class="flex justify-end gap-3">
                <button type="button" wire:click="closeAssessmentTypeModal" class="pill-link">{{ __('crud.common.actions.cancel') }}</button>
                @if ($assessment_type_editing_id)
                    <x-delete-action-button wire:click="deleteAssessmentType({{ $assessment_type_editing_id }})" wire:confirm="{{ __('crud.common.confirm_delete.message') }}" :label="__('crud.common.actions.delete')" data-settings-assessment-type-delete-action />
                @endif
                @if ($assessment_type_editing_id)
                    <x-admin.save-button :label="__('settings.tracking.actions.update_type')" data-settings-assessment-type-save-action />
                @else
                    <x-admin.create-and-new-button click="saveAndNew('saveAssessmentType', 'openAssessmentTypeModal')" />
                @endif
            </div>
        </form>
    </x-admin.modal>
    @endif

</div>
