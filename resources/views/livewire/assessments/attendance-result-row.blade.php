@php
    $summary = $activityAttendance['summaries'][$enrollment->id];
    $mark = $activityAttendance['statuses'][$enrollment->id];
@endphp
<tr>
    <td class="px-2 py-2 text-center text-neutral-400">{{ $assessmentResultRowNumbers[$enrollment->id] }}</td>
    <td class="px-3 py-2">
        <div class="record-person-name student-inline__name">{{ $enrollment->student?->full_name }}</div>
        @unless ($selectedGroup)
            <div class="admin-grid-meta__summary truncate">{{ $attendanceGroupNames[$enrollment->group_id] }}</div>
        @endunless
    </td>
    <td class="px-3 py-2"><bdi dir="ltr">{{ $summary['score'] === null ? '--' : $formatAssessmentResultScore($summary['score']) }}</bdi></td>
    <td class="px-3 py-2">
        @if ($mark === 'present' && $editableAttendanceGroupIds->contains($enrollment->group_id))
            <button type="button" wire:click="markActivityAbsent({{ $enrollment->id }})" wire:loading.attr="disabled"
                wire:confirm="{{ __('activity_attendance.confirm_absent', ['student' => $enrollment->student?->full_name]) }}"
                title="{{ __('activity_attendance.mark_absent') }}"
                aria-label="{{ __('activity_attendance.mark_student_absent', ['student' => $enrollment->student?->full_name]) }}"
                class="assessment-result-status-text status-text status-text--emerald underline decoration-dotted"
                data-assessment-status="present">{{ __('activity_attendance.present') }}</button>
        @else
            <span class="assessment-result-status-text status-text {{ $mark === 'present' ? 'status-text--emerald' : ($mark === 'absent' ? 'status-text--amber' : 'status-text--slate') }}"
                data-assessment-status="{{ $mark }}">{{ __('activity_attendance.'.$mark) }}</span>
        @endif
    </td>
    <td class="px-3 py-2"><span class="assessment-result-points-text status-text status-text--slate">{{ $activityAttendance['groupViews'][$enrollment->group_id]['finalized'] && $activityPointsEnabled ? ($assessmentPointsByEnrollment[$enrollment->id] ?? 0) : '—' }}</span></td>
</tr>
