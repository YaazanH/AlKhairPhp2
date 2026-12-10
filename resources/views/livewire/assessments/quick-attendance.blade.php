<x-admin.modal :show="$showQuickResultModal" :title="__('activity_attendance.quick_entry')"
    close-method="closeQuickResultModal" max-width="xl" compact>
    @php
        $editableStudents = $activityAttendance['eligible']->filter(fn ($enrollment) => $editableAttendanceGroupIds->contains($enrollment->group_id));
        $studentsToMark = $editableStudents->reject(fn ($enrollment) => $activityAttendance['statuses'][$enrollment->id] === 'present');
    @endphp
    <div class="space-y-3">
        <p class="text-sm">{{ $selectedGroup?->name ?? __('crud.common.filters.all_groups') }} · <bdi dir="ltr">{{ $attendanceDate }}</bdi></p>
        @if ($studentsToMark->isEmpty())
            <p role="status" class="admin-empty-state">{{ __('activity_attendance.'.($editableStudents->isEmpty() ? 'no_students' : 'all_present')) }}</p>
        @else
        <label for="assessment-student-entry" class="block text-sm font-medium">{{ __('workflow.assessments.results.quick_entry.student') }}</label>
        <select id="assessment-student-entry" wire:model="quick_enrollment_id"
            wire:change="markQuickAttendance($event.target.value)" wire:loading.attr="disabled"
            class="h-11 w-full rounded-xl px-4 text-sm"
            data-search-input="true" data-open-on-focus="true" data-hide-placeholder-option="true"
            data-clearable="false" data-clear-search-after-select="true" data-defer-clear-after-select="true"
            data-select-single-result-on-enter="true"
            data-search-placeholder="{{ __('workflow.common.student_name_placeholder') }}" data-record-label="person">
            <option value="">{{ __('workflow.assessments.results.quick_entry.select_student') }}</option>
            @foreach ($studentsToMark as $enrollment)
                <option value="{{ $enrollment->id }}">{{ $enrollment->student?->full_name }}@unless ($selectedGroup) · {{ $attendanceGroupNames[$enrollment->group_id] }}@endunless</option>
            @endforeach
        </select>
        <p class="admin-grid-meta__summary">{{ __('activity_attendance.quick_entry_help') }}</p>
        @endif
        @error('attendanceDate') <p role="alert" class="text-sm text-red-500">{{ $message }}</p> @enderror
    </div>
</x-admin.modal>
