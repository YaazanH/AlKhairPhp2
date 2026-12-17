<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\Group;
use App\Services\AccessScopeService;
use App\Services\AssessmentAttendanceService;
use App\Services\PdfBrandingService;
use App\Support\ArabicKashidaJustifier;
use App\Support\ArchivePdfWatermark;
use App\Support\ExportFilename;
use App\Support\PdfOptions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class AssessmentResultPdfController extends Controller
{
    public function __invoke(Request $request, Assessment $assessment, AccessScopeService $scopes): Response
    {
        abort_unless($request->user()?->can('assessment-results.view'), 403);
        abort_unless($scopes->canAccessAssessment($request->user(), $assessment), 403);

        $groupIds = $assessment->groups()->pluck('groups.id');
        if ($assessment->group_id !== null && ! $groupIds->contains($assessment->group_id)) {
            $groupIds->push($assessment->group_id);
        }

        $archiveCourseId = $request->integer('archive_course_id') ?: null;
        $archiveCourse = null;
        if ($archiveCourseId !== null) {
            $archiveCourse = Course::query()->findOrFail($archiveCourseId);
            abort_unless(
                Group::query()->whereIn('id', $groupIds)->where('course_id', $archiveCourseId)->exists(),
                404,
            );
        }

        $selectedGroupId = $request->integer('group_id');
        $sortStudentsByMark = $selectedGroupId === 0;
        if ($selectedGroupId !== 0) {
            abort_unless($groupIds->contains($selectedGroupId), 404);
            $groupIds = collect([$selectedGroupId]);
        }

        $query = $scopes->scopeGroups(Group::query()->whereIn('id', $groupIds), $request->user());
        $range = null;
        if ($schedule = $assessment->attendance_schedule) {
            $bounds = ['date_format:Y-m-d', 'after_or_equal:'.$schedule['starts_on'], 'before_or_equal:'.$schedule['ends_on']];
            $range = $request->validate([
                'date_from' => ['required_with:date_to', ...$bounds],
                'date_to' => ['required_with:date_from', ...$bounds, 'after_or_equal:date_from'],
            ]) + ['date_from' => $schedule['starts_on'], 'date_to' => $schedule['ends_on']];

            $groups = $query->when($archiveCourseId, fn ($q) => $q->where('course_id', $archiveCourseId))
                ->orderBy('name')->get();
            $this->loadAttendance($assessment, $groups, $range, $sortStudentsByMark);
        } else {
            $groups = $query
                ->with(['enrollments' => fn ($query) => $query
                    ->whereIn('status', $archiveCourseId !== null ? ['active', 'completed'] : ['active'])
                    ->with([
                        'student',
                        'assessmentResults' => fn ($results) => $results->where('assessment_id', $assessment->id),
                    ])])
                ->orderBy('name')
                ->get()
                ->map(function (Group $group) use ($sortStudentsByMark) {
                    $group->setRelation('enrollments', $group->enrollments
                        ->sort(function ($first, $second) use ($sortStudentsByMark) {
                            $firstScore = (float) ($first->assessmentResults->first()?->score ?? 0);
                            $secondScore = (float) ($second->assessmentResults->first()?->score ?? 0);

                            if ($sortStudentsByMark && ($scoreComparison = $secondScore <=> $firstScore) !== 0) {
                                return $scoreComparison;
                            }

                            return strnatcasecmp(
                                mb_strtolower($first->student?->full_name ?? ''),
                                mb_strtolower($second->student?->full_name ?? ''),
                            );
                        })
                        ->values());

                    $group->setAttribute('average_mark', $group->enrollments
                        ->map(fn ($enrollment) => ($result = $enrollment->assessmentResults->first()) && $result->status !== 'absent' ? $result->score : null)
                        ->filter(fn ($score) => $score !== null)
                        ->avg());

                    return $group;
                });
        }

        $tempDir = storage_path('app/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf(PdfOptions::make([
            'autoLangToFont' => false,
            'autoScriptToLang' => false,
            'format' => 'A4',
            'orientation' => 'P',
            'margin_bottom' => 12,
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 12,
        ]));
        $mpdf->autoLangToFont = false;
        $mpdf->autoScriptToLang = false;
        $mpdf->useSubstitutions = true;
        $mpdf->SetDirectionality(app()->isLocale('ar') ? 'rtl' : 'ltr');

        $assessmentMetaLabels = [
            'date' => __('workflow.assessments.results.pdf.due_date'),
            'average' => __('workflow.assessments.results.pdf.average_mark'),
        ];
        $assessmentStatusLabels = [];

        if (! $range && app()->isLocale('ar')) {
            $mpdf->SetFont('dubaimedium', '', 9);
            $assessmentMetaLabels = ArabicKashidaJustifier::column(
                $assessmentMetaLabels,
                fn (string $value): float => $mpdf->GetStringWidth($value),
            );

            $statusKeys = $groups
                ->flatMap(fn (Group $group) => $group->enrollments->map(
                    fn ($enrollment): string => $enrollment->assessmentResults->first()?->status ?? 'absent',
                ))
                ->unique()
                ->values();
            $statusLabels = $statusKeys->mapWithKeys(
                fn (string $status): array => [$status => __('workflow.common.result_status.'.$status)],
            )->all();
            $mpdf->SetFont('dubai', '', 11);
            $assessmentStatusLabels = ArabicKashidaJustifier::column(
                $statusLabels,
                fn (string $value): float => $mpdf->GetStringWidth($value),
            );
        }

        ArchivePdfWatermark::apply($mpdf, $archiveCourse);
        // Keep the binary logo out of the HTML repeated for every group.
        $logo = $archiveCourse ? null : app(PdfBrandingService::class)->logoSource();
        if ($logo && str_contains($logo, ';base64,')) {
            $mpdf->imageVars['assessmentLogo'] = base64_decode(explode(';base64,', $logo, 2)[1]);
            $logo = 'var:assessmentLogo';
        }

        $html = view('exports.assessment-results-pdf', [
            'attendanceRange' => $range,
            'assessment' => $assessment,
            'assessmentMetaLabels' => $assessmentMetaLabels,
            'assessmentStatusLabels' => $assessmentStatusLabels,
            'archiveCourse' => $archiveCourse,
            'groups' => $groups,
            'isSingleGroupPdf' => $selectedGroupId !== 0,
            'logo' => $logo,
        ])->render();
        $this->writeReport($mpdf, $html);

        return response($mpdf->Output('', Destination::STRING_RETURN), 200, [
            'Content-Disposition' => ExportFilename::inlinePdf([
                __('exports.pdf.assessment_results'),
                $assessment->title,
                $groups->count() === 1 ? $groups->first()?->name : null,
                $range ? $range['date_from'].'_'.$range['date_to'] : $assessment->scheduled_at?->format('d-m-Y'),
            ], 'assessment-results-'.$assessment->id.'.pdf'),
            'Content-Type' => 'application/pdf',
        ]);
    }

    private function writeReport(Mpdf $pdf, string $html): void
    {
        // Preserve the template's page breaks and keep large tables open between row batches.
        $limit = min(500000, (int) ini_get('pcre.backtrack_limit'));
        foreach (explode('<pagebreak />', $html) as $index => $section) {
            $section = ($index ? '<pagebreak />' : '').$section;
            $first = true;
            while ($limit > 0 && strlen($section) > $limit) {
                $rowEnd = strrpos(substr($section, 0, $limit), '</tr>');
                if ($rowEnd === false) {
                    break;
                }
                $offset = $rowEnd + strlen('</tr>');
                $pdf->WriteHTML(substr($section, 0, $offset), HTMLParserMode::DEFAULT_MODE, $first, false);
                $section = substr($section, $offset);
                $first = false;
            }
            $pdf->WriteHTML($section, HTMLParserMode::DEFAULT_MODE, $first, true);
        }
    }

    private function loadAttendance(Assessment $assessment, Collection $groups, array $range, bool $sortByRate): void
    {
        $service = app(AssessmentAttendanceService::class);
        $dates = array_filter($service->dates($assessment->attendance_schedule),
            fn ($date) => $date >= $range['date_from'] && $date <= $range['date_to']);
        $groupIds = $groups->pluck('id')->all();
        $records = $assessment->groupDetails()->whereIn('group_id', $groupIds)
            ->with(['attendanceSessions' => fn ($query) => $query->whereBetween('session_date', [$range['date_from'], $range['date_to']])])
            ->get()->keyBy('group_id');
        $rosters = $service->enrollmentsForGroups($assessment, $groupIds)->groupBy('group_id');

        foreach ($groups as $group) {
            $roster = $rosters->get($group->id, collect());
            $sessions = $records->get($group->id)?->attendanceSessions->keyBy('session_date') ?? collect();
            $summaries = $service->summaries($roster, $dates, $sessions);
            $rows = $roster->filter(fn ($row) => $summaries[$row->id]['score'] !== null);
            if ($sortByRate) {
                $rows = $rows->sortByDesc(fn ($row) => $summaries[$row->id]['score']);
            }
            $group->setRelation('enrollments', $rows->values());
            $group->setAttribute('attendance_summary', $summaries);
        }
    }
}
