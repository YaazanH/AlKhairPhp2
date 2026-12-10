<div class="flex flex-wrap items-end gap-3 border-b border-current/10 px-5 py-3">
    @if ($canEditActivitySheet)
        @php
            $cancelled = $activityAttendance['session']?->is_cancelled ?? false;
            $sessionConfirmation = match (true) {
                ! $cancelled => 'confirm_cancel',
                $activityAttendance['finalized'] && $activityPointsEnabled => 'confirm_restore_finalized_with_points',
                $activityAttendance['finalized'] => 'confirm_restore_finalized',
                default => 'confirm_restore',
            };
        @endphp
        @if (in_array($activityAttendance['sessionStates'][$attendanceDate] ?? null, ['pending', 'in_progress', 'upcoming'], true))
            <button type="button" wire:click="saveAttendanceSheet" wire:loading.attr="disabled"
                wire:confirm="{{ __('activity_attendance.confirm_absences') }}"
                class="pill-link pill-link--compact min-h-11">{{ __('activity_attendance.record_absences') }}</button>
        @endif
        <button type="button" wire:click="toggleAttendanceCancellation" wire:loading.attr="disabled"
            wire:confirm="{{ __('activity_attendance.'.$sessionConfirmation) }}"
            class="pill-link pill-link--compact min-h-11">
            {{ __('activity_attendance.'.($cancelled ? 'restore_session' : 'cancel_session')) }}
        </button>
    @endif
    @if (! $selectedGroup)
        @if ($canRecordAttendance)
            <p class="admin-grid-meta__summary">{{ __('activity_attendance.group_actions_hint') }}</p>
        @endif
    @elseif ($activityAttendance['finalized'])
        <p class="status-text status-text--emerald text-sm">{{ __('activity_attendance.finalized') }}</p>
    @elseif ($canRecordAssessmentScores && $activityAttendance['unfinishedSessions'] === 0)
        <button type="button" wire:click="finalizeAttendance" wire:loading.attr="disabled"
            wire:confirm="{{ __('activity_attendance.'.($activityPointsEnabled ? 'confirm_finalize' : 'confirm_finalize_attendance')) }}"
            class="pill-link pill-link--accent pill-link--compact min-h-11">{{ __('activity_attendance.'.($activityPointsEnabled ? 'finalize' : 'finalize_attendance')) }}</button>
    @elseif ($canRecordAssessmentScores)
        <p class="admin-grid-meta__summary">{{ __('activity_attendance.unfinished_sessions', ['count' => $activityAttendance['unfinishedSessions']]) }}</p>
    @endif
</div>
@error('attendanceDate') <p role="alert" class="px-5 py-3 text-sm text-red-500">{{ $message }}</p> @enderror
