<label class="grid gap-1 text-sm">
    {{ __('activity_attendance.grading_method') }}
    @if ($assessment_type_editing_id)
        <span>{{ __('activity_attendance.methods.'.$assessment_type_grading_method) }}</span>
    @else
        <select wire:model.live="assessment_type_grading_method" class="h-11 w-full rounded-lg px-3">
            <option value="manual">{{ __('activity_attendance.methods.manual') }}</option>
            <option value="attendance">{{ __('activity_attendance.methods.attendance') }}</option>
        </select>
        @error('assessment_type_grading_method') <span class="text-red-400">{{ $message }}</span> @enderror
    @endif
</label>
