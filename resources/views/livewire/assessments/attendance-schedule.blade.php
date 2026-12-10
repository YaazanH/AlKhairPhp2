<fieldset @disabled($attendanceScheduleLocked) class="activity-attendance-schedule space-y-4 rounded-xl p-4">
    <legend class="px-2 text-sm font-semibold">{{ __('activity_attendance.schedule') }}</legend>
    <div class="grid gap-3 sm:grid-cols-3">
        <label class="grid gap-1 text-sm">
            {{ __('activity_attendance.starts_on') }}
            <input wire:model.live="attendance_start" type="date" class="assessment-form__course-height-control w-full rounded-xl px-3">
            @error('attendance_start') <span class="text-red-400">{{ $message }}</span> @enderror
        </label>
        <label class="grid gap-1 text-sm">
            {{ __('activity_attendance.ends_on') }}
            <input wire:model.live="attendance_end" type="date" class="assessment-form__course-height-control w-full rounded-xl px-3">
            @error('attendance_end') <span class="text-red-400">{{ $message }}</span> @enderror
        </label>
        <label class="grid gap-1 text-sm">
            {{ __('activity_attendance.frequency') }}
            <select wire:model.live="attendance_frequency" data-clearable="false" data-search-input="false" class="h-11 w-full rounded-lg px-3">
                <option value="daily">{{ __('activity_attendance.daily') }}</option>
                <option value="weekly">{{ __('activity_attendance.weekly') }}</option>
            </select>
            @error('attendance_frequency') <span class="text-red-400">{{ $message }}</span> @enderror
        </label>
    </div>
    @if ($attendance_frequency === 'weekly')
        <fieldset>
            <legend class="mb-1 text-sm">{{ __('activity_attendance.weekdays') }}</legend>
            <div class="flex flex-wrap gap-2">
                @foreach (range(1, 7) as $weekday)
                    <label class="activity-attendance-weekday inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-lg px-3 text-sm">
                        <input type="checkbox" wire:model.live="attendance_weekdays" value="{{ $weekday }}">
                        {{ __('activity_attendance.days.'.$weekday) }}
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    @error('attendance_weekdays') <p role="alert" class="text-sm text-red-400">{{ $message }}</p> @enderror
    @error('attendance_weekdays.*') <p role="alert" class="text-sm text-red-400">{{ $message }}</p> @enderror
    @if ($attendanceHasNoDates && ! $errors->has('attendance_weekdays'))
        <p class="admin-grid-meta__summary" role="status">{{ __('activity_attendance.no_dates') }}</p>
    @elseif ($attendanceDates !== [])
        <details class="text-sm" open>
            <summary class="cursor-pointer font-medium">{{ __('activity_attendance.preview', ['count' => count($attendanceDates)]) }}</summary>
            <ul class="mt-2 grid max-h-36 grid-cols-2 gap-1 overflow-y-auto text-neutral-300 sm:grid-cols-4">
                @foreach ($attendanceDates as $date)
                    <li><time datetime="{{ $date }}" dir="ltr">{{ $date }}</time></li>
                @endforeach
            </ul>
        </details>
    @endif
</fieldset>
