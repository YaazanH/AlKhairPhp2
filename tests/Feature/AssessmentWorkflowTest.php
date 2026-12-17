<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\AssessmentScoreBand;
use App\Models\AssessmentType;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\ParentProfile;
use App\Models\PointTransaction;
use App\Models\PointType;
use App\Models\Student;
use App\Models\StudentAttendanceRecord;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Livewire\Volt\Volt;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\StreamReader;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssessmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_assessment_pages_require_authentication(): void
    {
        [$assessment] = $this->assessmentContext(false);

        foreach ([
            route('assessments.index', absolute: false),
            route('assessments.bands', absolute: false),
            route('assessments.results', $assessment, absolute: false),
            route('assessments.results.pdf', $assessment, absolute: false),
        ] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_manager_can_configure_bands_create_assessments_and_award_points(): void
    {
        [$assessment, $enrollment] = $this->assessmentContext();
        $quizType = AssessmentType::query()->where('code', 'quiz')->firstOrFail();
        $quizPointType = PointType::query()->where('code', 'quiz-score')->firstOrFail();

        $excellentBand = AssessmentScoreBand::query()
            ->where('assessment_type_id', $quizType->id)
            ->where('name', 'Quiz Excellent')
            ->firstOrFail();

        Volt::test('assessments.bands')
            ->call('edit', $excellentBand->id)
            ->set('points', '8')
            ->call('save')
            ->assertHasNoErrors();

        Volt::test('assessments.results', ['assessment' => $assessment])
            ->set('result_scores.'.$enrollment->id, '100')
            ->set('result_statuses.'.$enrollment->id, 'passed')
            ->call('saveResults')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('assessment_results', [
            'assessment_id' => $assessment->id,
            'enrollment_id' => $enrollment->id,
            'status' => 'passed',
            'attempt_no' => 1,
        ]);

        $perfectTransaction = PointTransaction::query()
            ->where('source_type', 'assessment_result')
            ->where('points', 8)
            ->firstOrFail();

        $this->assertSame(8, $enrollment->fresh()->final_points_cached);

        Volt::test('assessments.results', ['assessment' => $assessment])
            ->set('result_scores.'.$enrollment->id, '70')
            ->set('result_statuses.'.$enrollment->id, 'passed')
            ->call('saveResults')
            ->assertHasNoErrors();

        $this->assertNotNull($perfectTransaction->fresh()->voided_at);
        $this->assertDatabaseHas('point_transactions', [
            'source_type' => 'assessment_result',
            'points' => 2,
            'voided_at' => null,
        ]);
        $this->assertSame(2, $enrollment->fresh()->final_points_cached);
    }

    public function test_result_roster_defaults_attempt_to_one_and_saves_a_single_student_inline(): void
    {
        [$assessment, $enrollment] = $this->assessmentContext();

        Volt::test('assessments.results', ['assessment' => $assessment])
            ->assertSet('selectedGroupId', $enrollment->group_id)
            ->assertSee('assessment-results-single', false)
            ->assertSee('assessment-results-dual', false)
            ->assertSee('assessment-results-single--full', false)
            ->assertSee('assessment-results-dual--inactive', false)
            ->assertSee('assessment-result-status-text status-text status-text--amber', false)
            ->assertSee('data-assessment-status-label', false)
            ->assertSee('data-assessment-status="absent"', false)
            ->assertSee('<bdi dir="ltr">--</bdi>', false)
            ->assertSee('assessment-result-points-text status-text status-text--slate', false)
            ->assertDontSee('assessment-result-status-chip', false)
            ->assertDontSee('assessment-student-attempt')
            ->assertDontSee('assessment-student-notes')
            ->set('result_scores.'.$enrollment->id, '85')
            ->call('saveEnrollmentResult', $enrollment->id)
            ->assertSee('<bdi dir="ltr">85 %</bdi>', false)
            ->assertSee('data-assessment-status="passed"', false)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('assessment_results', [
            'assessment_id' => $assessment->id,
            'enrollment_id' => $enrollment->id,
            'score' => 85,
            'status' => 'passed',
            'attempt_no' => 1,
        ]);
    }

    public function test_result_roster_splits_into_two_tables_only_after_five_students(): void
    {
        [$assessment, $enrollment] = $this->assessmentContext();

        foreach (range(2, 6) as $number) {
            $student = Student::create([
                'parent_id' => $enrollment->student->parent_id,
                'first_name' => 'Assessment',
                'last_name' => 'Student '.$number,
                'birth_date' => '2014-05-12',
                'status' => 'active',
            ]);

            Enrollment::create([
                'student_id' => $student->id,
                'group_id' => $enrollment->group_id,
                'enrolled_at' => '2026-09-01',
                'status' => 'active',
            ]);
        }

        Volt::test('assessments.results', ['assessment' => $assessment])
            ->assertSee('assessment-results-single', false)
            ->assertSee('assessment-results-dual', false)
            ->assertDontSee('assessment-results-single--full', false)
            ->assertDontSee('assessment-results-dual--inactive', false);
    }

    public function test_only_whole_assessment_pdf_sorts_students_by_mark_descending_then_name(): void
    {
        [$assessment, $existingEnrollment] = $this->assessmentContext();

        $enrollments = collect([
            ['first_name' => 'Beta', 'last_name' => 'Student', 'score' => 90],
            ['first_name' => 'Alpha', 'last_name' => 'Student', 'score' => 90],
            ['first_name' => 'Zero', 'last_name' => 'Student', 'score' => null],
        ])->map(function (array $studentData) use ($assessment, $existingEnrollment) {
            $student = Student::create([
                'parent_id' => $existingEnrollment->student->parent_id,
                'first_name' => $studentData['first_name'],
                'last_name' => $studentData['last_name'],
                'birth_date' => '2014-05-12',
                'status' => 'active',
            ]);

            $enrollment = Enrollment::create([
                'student_id' => $student->id,
                'group_id' => $existingEnrollment->group_id,
                'enrolled_at' => '2026-09-01',
                'status' => 'active',
            ]);

            if ($studentData['score'] !== null) {
                AssessmentResult::create([
                    'assessment_id' => $assessment->id,
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $student->id,
                    'score' => $studentData['score'],
                    'status' => 'passed',
                    'attempt_no' => 1,
                ]);
            }

            return $enrollment;
        });

        AssessmentResult::create([
            'assessment_id' => $assessment->id,
            'enrollment_id' => $existingEnrollment->id,
            'student_id' => $existingEnrollment->student_id,
            'score' => 70,
            'status' => 'passed',
            'attempt_no' => 1,
        ]);

        $pdfGroups = null;
        $wholeAssessmentPdfIsSingleGroup = null;
        View::composer('exports.assessment-results-pdf', function ($view) use (&$pdfGroups, &$wholeAssessmentPdfIsSingleGroup): void {
            $pdfGroups = $view->getData()['groups'];
            $wholeAssessmentPdfIsSingleGroup = $view->getData()['isSingleGroupPdf'];
        });

        $this->get(route('assessments.results.pdf', $assessment, absolute: false))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertFalse($wholeAssessmentPdfIsSingleGroup);
        $this->assertSame([
            $enrollments[1]->id,
            $enrollments[0]->id,
            $existingEnrollment->id,
            $enrollments[2]->id,
        ], $pdfGroups->first()->enrollments->pluck('id')->all());

        $singleGroupPdfGroups = null;
        $singleGroupPdfIsSingleGroup = null;
        View::composer('exports.assessment-results-pdf', function ($view) use (&$singleGroupPdfGroups, &$singleGroupPdfIsSingleGroup): void {
            $singleGroupPdfGroups = $view->getData()['groups'];
            $singleGroupPdfIsSingleGroup = $view->getData()['isSingleGroupPdf'];
        });

        $this->get(route('assessments.results.pdf', [
            'assessment' => $assessment,
            'group_id' => $existingEnrollment->group_id,
        ], absolute: false))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertTrue($singleGroupPdfIsSingleGroup);
        $this->assertSame([
            $enrollments[1]->id,
            $existingEnrollment->id,
            $enrollments[0]->id,
            $enrollments[2]->id,
        ], $singleGroupPdfGroups->first()->enrollments->pluck('id')->all());
    }

    public function test_score_bands_cannot_overlap_for_the_same_assessment_type(): void
    {
        $this->assessmentContext();

        $type = AssessmentType::create([
            'name' => 'Placement',
            'code' => 'placement',
            'is_scored' => true,
            'is_active' => true,
        ]);

        Volt::test('assessments.bands')
            ->set('assessment_type_id', $type->id)
            ->set('name', 'Placement Lower')
            ->set('from_mark', '0')
            ->set('to_mark', '49.99')
            ->call('save')
            ->assertHasNoErrors();

        Volt::test('assessments.bands')
            ->set('assessment_type_id', $type->id)
            ->set('name', 'Placement Upper')
            ->set('from_mark', '50')
            ->set('to_mark', '100')
            ->call('save')
            ->assertHasNoErrors();

        Volt::test('assessments.bands')
            ->set('assessment_type_id', $type->id)
            ->set('name', 'Placement Overlap')
            ->set('from_mark', '40')
            ->set('to_mark', '60')
            ->call('save')
            ->assertHasErrors(['from_mark']);

        $this->assertDatabaseMissing('assessment_score_bands', [
            'assessment_type_id' => $type->id,
            'name' => 'Placement Overlap',
        ]);
    }

    public function test_score_band_table_shows_only_the_relevant_status(): void
    {
        $this->assessmentContext();

        $quizType = AssessmentType::query()->where('code', 'quiz')->firstOrFail();
        $activePassBand = AssessmentScoreBand::query()->where('assessment_type_id', $quizType->id)->where('is_fail', false)->firstOrFail();
        $activeFailBand = AssessmentScoreBand::query()->where('assessment_type_id', $quizType->id)->where('is_fail', true)->firstOrFail();
        $inactiveBand = AssessmentScoreBand::query()->create([
            'assessment_type_id' => $quizType->id,
            'name' => 'Inactive Fail Band',
            'from_mark' => 0,
            'to_mark' => 10,
            'points' => 0,
            'is_fail' => true,
            'is_active' => false,
        ]);

        $html = Volt::test('assessments.bands')->html();

        foreach ([$activePassBand, $activeFailBand, $inactiveBand] as $band) {
            $this->assertSame(1, substr_count($html, 'data-assessment-band-status="'.$band->id.'"'));
        }

        $this->assertStringContainsString('data-assessment-band-status="'.$activePassBand->id.'" data-state="pass"', $html);
        $this->assertStringContainsString('data-assessment-band-status="'.$activeFailBand->id.'" data-state="fail"', $html);
        $this->assertStringContainsString('data-assessment-band-status="'.$inactiveBand->id.'" data-state="inactive"', $html);
    }

    public function test_manager_can_create_one_assessment_for_multiple_groups_and_record_results(): void
    {
        [$existingAssessment, $firstEnrollment] = $this->assessmentContext();
        $quizType = AssessmentType::query()->where('code', 'quiz')->firstOrFail();
        $course = Course::query()->where('name', 'Assessment Course')->firstOrFail();
        $teacher = Teacher::query()->where('first_name', 'Assessment')->where('last_name', 'Teacher')->firstOrFail();
        $yearId = AcademicYear::query()->where('is_current', true)->value('id');

        $secondParent = ParentProfile::create([
            'father_name' => 'Second Assessment Parent',
            'father_phone' => '0944000202',
        ]);

        $secondStudent = Student::create([
            'parent_id' => $secondParent->id,
            'first_name' => 'Second',
            'last_name' => 'Student',
            'birth_date' => '2015-05-12',
            'status' => 'active',
        ]);

        $secondGroup = Group::create([
            'course_id' => $course->id,
            'academic_year_id' => $yearId,
            'teacher_id' => $teacher->id,
            'name' => 'Second Assessment Group',
            'capacity' => 12,
            'is_active' => true,
        ]);

        $secondEnrollment = Enrollment::create([
            'student_id' => $secondStudent->id,
            'group_id' => $secondGroup->id,
            'enrolled_at' => '2026-09-01',
            'status' => 'active',
        ]);

        $otherCourse = Course::create([
            'name' => 'Other Assessment Course',
            'is_active' => true,
        ]);
        Group::create([
            'course_id' => $otherCourse->id,
            'academic_year_id' => $yearId,
            'teacher_id' => $teacher->id,
            'name' => 'Hidden Other Course Group',
            'capacity' => 12,
            'is_active' => true,
        ]);

        $existingAssessment->delete();

        Volt::test('assessments.index')
            ->call('create')
            ->assertSet('showForm', true)
            ->set('group_scope', 'multiple')
            ->set('groupCourseFilter', (string) $course->id)
            ->call('openGroupPicker')
            ->assertSet('showForm', false)
            ->assertSet('showGroupPicker', true)
            ->assertSee('Second Assessment Group')
            ->assertDontSee('Hidden Other Course Group')
            ->call('toggleGroup', $firstEnrollment->group_id)
            ->call('toggleGroup', $secondGroup->id)
            ->assertSet('group_ids', [
                (string) min($firstEnrollment->group_id, $secondGroup->id),
                (string) max($firstEnrollment->group_id, $secondGroup->id),
            ])
            ->call('saveGroupPicker')
            ->assertSet('showGroupPicker', false)
            ->assertSet('showForm', true)
            ->set('assessment_type_id', $quizType->id)
            ->assertSet('total_mark', '100')
            ->assertSet('pass_mark', '60')
            ->set('title', 'Shared Quiz')
            ->assertSee(__('workflow.assessments.index.form.due_at'))
            ->assertDontSee(__('workflow.assessments.index.form.scheduled_at'))
            ->set('due_at', '2026-10-01')
            ->call('save')
            ->assertHasNoErrors();

        $assessment = Assessment::query()->where('title', 'Shared Quiz')->firstOrFail();

        $this->assertSame(1, Assessment::query()->count());
        $this->assertSame('100.00', $assessment->total_mark);
        $this->assertSame('60.00', $assessment->pass_mark);
        $this->assertSame('multiple', $assessment->group_scope);
        $this->assertSame('2026-10-01', $assessment->due_at?->format('Y-m-d'));
        $this->assertNull($assessment->scheduled_at);
        $this->assertDatabaseHas('assessment_groups', [
            'assessment_id' => $assessment->id,
            'group_id' => $firstEnrollment->group_id,
        ]);
        $this->assertDatabaseHas('assessment_groups', [
            'assessment_id' => $assessment->id,
            'group_id' => $secondGroup->id,
        ]);

        $assessmentFormSource = file_get_contents(resource_path('views/livewire/assessments/index.blade.php'));
        $actionIconSource = file_get_contents(resource_path('views/components/admin-action-icon.blade.php'));
        $styles = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('data-assessment-group-picker-open', $assessmentFormSource);
        $this->assertStringContainsString('class="admin-icon-button admin-modal-action-button"', $assessmentFormSource);
        $this->assertStringContainsString('<x-admin-action-icon name="more" class="admin-modal-action__icon" />', $assessmentFormSource);
        $this->assertStringContainsString('assessment-group-scope-control', $assessmentFormSource);
        $this->assertStringContainsString('wire:model.live="group_scope" required data-search-input="false" data-dropdown-search="false"', $assessmentFormSource);
        $this->assertSame(4, substr_count($assessmentFormSource, 'assessment-form__course-height-control'));
        $this->assertStringContainsString(".assessment-form__course-height-control {\n    height: 3.125rem !important;\n    min-height: 3.125rem !important;", $styles);
        $this->assertStringContainsString(".assessment-group-scope-control {\n    --assessment-group-control-size: 3.125rem;\n    align-items: center;", $styles);
        $this->assertStringContainsString(".assessment-group-scope-control :is(\n    .searchable-select__button,\n    .searchable-select__search--trigger\n) {\n    height: var(--assessment-group-control-size);", $styles);
        $this->assertStringContainsString(".assessment-group-scope-control [data-assessment-group-picker-open] {\n    width: var(--admin-action-button-size) !important;", $styles);
        $this->assertStringContainsString("height: var(--admin-action-button-size) !important;\n    min-height: var(--admin-action-button-size) !important;", $styles);
        $this->assertStringContainsString('data-assessment-group-picker-option', $assessmentFormSource);
        $this->assertStringContainsString('data-assessment-group-picker-check', $assessmentFormSource);
        $this->assertStringNotContainsString('<span class="record-course-name">{{ $group->course?->name }}</span>', $assessmentFormSource);
        $this->assertStringContainsString(".assessment-group-picker-option {\n    display: flex;\n    width: 100%;", $styles);
        $this->assertStringContainsString('justify-content: space-between;', $styles);
        $this->assertLessThan(
            strpos($assessmentFormSource, 'data-assessment-group-picker-check'),
            strpos($assessmentFormSource, 'assessment-group-picker-option__copy'),
        );
        $this->assertStringContainsString('required data-clearable="false" data-search-selection-required="true" data-hide-placeholder-option="true"', $assessmentFormSource);
        $this->assertStringContainsString('wire:model.live="group_scope" required data-search-input="false" data-dropdown-search="false" data-clearable="false" data-search-selection-required="true"', $assessmentFormSource);
        $this->assertStringContainsString('<x-admin.save-button :label="$editingId ?', $assessmentFormSource);
        $this->assertStringContainsString('data-assessment-delete-action', $assessmentFormSource);
        $this->assertStringNotContainsString('<button type="submit" class="pill-link pill-link--accent">', $assessmentFormSource);
        $this->assertStringNotContainsString('class="pill-link border-red-400/25 text-red-200', $assessmentFormSource);
        $this->assertStringContainsString(':show="$showGroupPicker"', $assessmentFormSource);
        $this->assertStringContainsString(':dismissible="false"', $assessmentFormSource);
        $this->assertStringContainsString('wire:click="saveGroupPicker"', $assessmentFormSource);
        $this->assertStringContainsString('data-assessment-group-picker-save', $assessmentFormSource);
        $this->assertStringNotContainsString('wire:click="$set(\'showGroupPicker\', false)"', $assessmentFormSource);
        $this->assertStringContainsString("@case('more')", $actionIconSource);

        Volt::test('assessments.index')
            ->call('edit', $assessment->id)
            ->set('returnToResults', true)
            ->assertSet('editingId', $assessment->id)
            ->assertSet('returnToResults', true)
            ->call('openGroupPicker')
            ->assertSet('showForm', false)
            ->assertSet('showGroupPicker', true)
            ->call('saveGroupPicker')
            ->assertSet('editingId', $assessment->id)
            ->assertSet('showGroupPicker', false)
            ->assertSet('showForm', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('assessments.results', $assessment));

        $resultsComponent = Volt::test('assessments.results', ['assessment' => $assessment])
            ->assertSeeInOrder([__('crud.common.actions.back'), $assessment->title])
            ->assertDontSee(__('workflow.common.back_to_assessments'))
            ->assertSee('assessment-results-title', false)
            ->assertSee('assessment-results-back', false)
            ->assertDontSee('admin-kpi-grid', false)
            ->assertViewHas('groupSummary', trans_choice('counts.groups', 2, ['count' => number_format(2)]))
            ->assertSee('Assessment Group')
            ->assertSee('Second Assessment Group')
            ->assertSee(__('workflow.assessments.results.student_entry.title'))
            ->assertSee('assessment-results-card-actions', false)
            ->assertSee('assessment-results-card-actions__add', false)
            ->assertSee('data-assessment-add-result-action', false)
            ->assertSee('data-assessment-edit-action', false)
            ->assertSee('data-icon-name="add"', false)
            ->assertSee('data-icon-name="edit"', false)
            ->assertDontSee('<div class="admin-toolbar__title">'.__('workflow.assessments.results.groups.choose_title').'</div>', false)
            ->assertSee('assessment-group-selector', false)
            ->assertDontSee(__('workflow.assessments.results.groups.scores_entered', ['count' => 0]))
            ->assertSee(__('workflow.assessments.results.pdf_export'))
            ->assertSee(__('workflow.assessments.results.details.participants').': 0')
            ->assertSee(__('workflow.assessments.results.details.passed').': 0')
            ->assertDontSee(__('workflow.assessments.results.pdf.average_mark'))
            ->assertSet('selectedGroupId', null)
            ->set('quick_enrollment_id', (string) $firstEnrollment->id)
            ->set('quick_score', '80')
            ->call('saveQuickResult')
            ->assertDontSee(__('workflow.assessments.results.groups.scores_entered', ['count' => 1]))
            ->assertViewHas('assessmentAverage', fn ($average) => (float) $average === 80.0)
            ->assertViewHas('totalSavedResults', 1)
            ->assertViewHas('totalPassedStudents', 1)
            ->assertHasNoErrors();

        $resultsComponent
            ->call('selectGroup', $secondGroup->id)
            ->assertDontSee($course->name)
            ->assertDontSee($teacher->first_name.' '.$teacher->last_name)
            ->assertDontSee('wire:model.live.debounce.300ms="result_scores.', false)
            ->set('result_scores.'.$secondEnrollment->id, '40')
            ->call('saveResults')
            ->assertHasNoErrors();

        Volt::test('assessments.index')
            ->set('courseFilter', 'all')
            ->assertDontSee('admin-kpi-grid', false)
            ->assertSee(__('workflow.assessments.index.table.headers.results'))
            ->assertSee(__('workflow.assessments.index.table.headers.average'))
            ->assertSee('60%')
            ->assertViewHas('assessments', fn ($assessments) => (float) $assessments->first()->results_avg_score === 60.0);

        $this->assertDatabaseHas('assessment_results', [
            'assessment_id' => $assessment->id,
            'enrollment_id' => $firstEnrollment->id,
            'status' => 'passed',
        ]);
        $this->assertDatabaseHas('assessment_results', [
            'assessment_id' => $assessment->id,
            'enrollment_id' => $secondEnrollment->id,
            'status' => 'failed',
        ]);

        $pdfResponse = $this->get(route('assessments.results.pdf', $assessment, absolute: false))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString(
            rawurlencode(__('exports.pdf.assessment_results')),
            (string) $pdfResponse->headers->get('content-disposition'),
        );
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());

        $pdfInspector = new Mpdf(['tempDir' => storage_path('app/mpdf')]);
        $this->assertSame(2, $pdfInspector->setSourceFile(StreamReader::createByString($pdfResponse->getContent())));

        $groupPdfResponse = $this->get(route('assessments.results.pdf', [
            'assessment' => $assessment,
            'group_id' => $secondGroup->id,
        ], absolute: false))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, $pdfInspector->setSourceFile(StreamReader::createByString($groupPdfResponse->getContent())));

        $firstEnrollment->update(['status' => 'completed']);
        $secondEnrollment->update(['status' => 'completed']);

        Volt::test('assessments.results', [
            'assessment' => $assessment,
            'archiveCourseId' => $course->id,
        ])
            ->assertViewHas('groupSummary', trans_choice('counts.groups', 2, ['count' => number_format(2)]))
            ->assertViewHas('totalSavedResults', 2)
            ->assertSee('archive_course_id='.$course->id, false)
            ->assertDontSee('data-assessment-add-result-action', false)
            ->assertDontSee('data-assessment-edit-action', false);

        $archivePdfResponse = $this->get(route('assessments.results.pdf', [
            'assessment' => $assessment,
            'archive_course_id' => $course->id,
        ], absolute: false))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(2, $pdfInspector->setSourceFile(StreamReader::createByString($archivePdfResponse->getContent())));
    }

    public function test_assessment_course_and_group_selection_cannot_be_empty(): void
    {
        $this->assessmentContext();
        $courseId = Course::query()->where('name', 'Assessment Course')->value('id');

        Volt::test('assessments.index')
            ->call('create')
            ->set('groupCourseFilter', '')
            ->set('group_scope', 'single')
            ->call('save')
            ->assertHasErrors(['groupCourseFilter' => 'required', 'group_id' => 'required'])
            ->set('groupCourseFilter', (string) $courseId)
            ->set('group_scope', 'multiple')
            ->call('save')
            ->assertHasErrors(['group_ids' => 'required']);
    }

    public function test_assessments_are_sorted_by_date_descending_with_undated_records_last(): void
    {
        [$undatedAssessment, $enrollment] = $this->assessmentContext();

        foreach ([
            ['title' => 'Earlier Due Assessment', 'due_at' => '2026-10-10'],
            ['title' => 'Later Due Assessment', 'due_at' => '2026-10-20'],
        ] as $data) {
            Assessment::create([
                'group_id' => $enrollment->group_id,
                'assessment_type_id' => $undatedAssessment->assessment_type_id,
                'title' => $data['title'],
                'due_at' => $data['due_at'],
                'total_mark' => 100,
                'pass_mark' => 60,
                'is_active' => true,
                'created_by' => auth()->id(),
            ]);
        }

        Volt::test('assessments.index')
            ->set('courseFilter', 'all')
            ->assertDontSee('assessment-index-mobile', false)
            ->assertSee('assessment-index-table-scroll', false)
            ->assertDontSee('status-chip', false)
            ->assertSeeInOrder(['Later Due Assessment', 'Earlier Due Assessment', $undatedAssessment->title]);
    }

    public function test_teacher_assessment_access_is_restricted_to_assigned_groups(): void
    {
        $this->seed();

        $teacherUser = User::factory()->create([
            'username' => 'assessment-teacher',
            'phone' => '0777000200',
        ]);
        $teacherUser->assignRole('teacher');

        $this->assertFalse($teacherUser->can('assessment-results.record-scores'));
        foreach (['super_admin', 'admin', 'manager'] as $roleName) {
            $this->assertTrue(Role::findByName($roleName)->hasPermissionTo('assessment-results.record-scores'));
        }

        $assignedTeacher = Teacher::create([
            'user_id' => $teacherUser->id,
            'first_name' => 'Assigned',
            'last_name' => 'Teacher',
            'phone' => '0991000201',
            'status' => 'active',
        ]);

        $otherTeacher = Teacher::create([
            'first_name' => 'Other',
            'last_name' => 'Teacher',
            'phone' => '0991000202',
            'status' => 'active',
        ]);

        $course = Course::create([
            'name' => 'Assessment Access Course',
            'is_active' => true,
        ]);

        $parent = ParentProfile::create([
            'father_name' => 'Assessment Access Parent',
        ]);

        $student = Student::create([
            'parent_id' => $parent->id,
            'first_name' => 'Access',
            'last_name' => 'Student',
            'birth_date' => '2014-05-12',
            'status' => 'active',
        ]);

        $yearId = AcademicYear::query()->where('is_current', true)->value('id');
        $quizTypeId = AssessmentType::query()->where('code', 'quiz')->value('id');

        $assignedGroup = Group::create([
            'course_id' => $course->id,
            'academic_year_id' => $yearId,
            'teacher_id' => $assignedTeacher->id,
            'name' => 'Assigned Assessment Group',
            'capacity' => 10,
            'is_active' => true,
        ]);

        $otherGroup = Group::create([
            'course_id' => $course->id,
            'academic_year_id' => $yearId,
            'teacher_id' => $otherTeacher->id,
            'name' => 'Other Assessment Group',
            'capacity' => 10,
            'is_active' => true,
        ]);

        $assignedAssessment = Assessment::create([
            'group_id' => $assignedGroup->id,
            'assessment_type_id' => $quizTypeId,
            'title' => 'Assigned Quiz',
            'is_active' => true,
        ]);

        $otherAssessment = Assessment::create([
            'group_id' => $otherGroup->id,
            'assessment_type_id' => $quizTypeId,
            'title' => 'Other Quiz',
            'is_active' => true,
        ]);

        $this->actingAs($teacherUser);

        $this->get(route('assessments.index', absolute: false))->assertOk();
        $this->get(route('assessments.results', $assignedAssessment, absolute: false))
            ->assertOk()
            ->assertDontSee('wire:click="openQuickResultModal"', false);
        $this->get(route('assessments.results', $otherAssessment, absolute: false))->assertForbidden();

        Volt::test('assessments.results', ['assessment' => $assignedAssessment])
            ->call('openQuickResultModal')
            ->assertForbidden();
    }

    public function test_quick_result_modal_keeps_group_separate_and_zero_removes_the_result(): void
    {
        [$assessment, $enrollment] = $this->assessmentContext();
        $script = file_get_contents(resource_path('js/app.js'));
        $styles = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString("window.addEventListener('assessment-quick-score-saved', scheduleAssessmentQuickScoreStudentFocus);", $script);
        $this->assertStringContainsString('window.scheduleAssessmentQuickScoreStudentFocus = scheduleAssessmentQuickScoreStudentFocus;', $script);
        $this->assertStringContainsString("document.getElementById('assessment-student-entry')", $script);
        $this->assertStringContainsString("wrapper.querySelector('.searchable-select__search--trigger')", $script);
        $this->assertStringContainsString('focusAssessmentQuickScoreStudentName();', $script);

        $quickResultSource = file_get_contents(resource_path('views/livewire/assessments/results.blade.php'));
        $this->assertStringContainsString('id="assessment-student-entry"', $quickResultSource);
        $this->assertStringNotContainsString('class="searchable-select h-11 w-full rounded-xl px-4 text-sm"', $quickResultSource);
        $this->assertStringContainsString('assessment-quick-score-identity-row', $quickResultSource);
        $this->assertStringContainsString('assessment-quick-score-group', $quickResultSource);
        $this->assertStringContainsString(".assessment-quick-score-identity-row :is(\n    .searchable-select__search--trigger,\n    .assessment-quick-score-group\n) {", $styles);
        $this->assertStringContainsString("height: 2.875rem;\n    min-height: 2.875rem;", $styles);

        $component = Volt::test('assessments.results', ['assessment' => $assessment])
            ->assertSet('showQuickResultModal', false)
            ->call('openQuickResultModal')
            ->assertSet('showQuickResultModal', true)
            ->assertSee('assessment-selected-group', false)
            ->assertSee('wire:keydown.enter.prevent.stop="saveQuickResult"', false)
            ->assertSee('wire:keydown.tab.prevent.stop="saveQuickResult"', false)
            ->assertSee('data-assessment-quick-score-form', false)
            ->assertSee('data-assessment-quick-score-save', false)
            ->assertSee('data-icon-name="save-new"', false)
            ->assertDontSee('class="pill-link pill-link--accent justify-center" data-assessment-quick-score-save', false)
            ->set('quick_enrollment_id', (string) $enrollment->id)
            ->assertSee($enrollment->group->name)
            ->set('quick_score', '75')
            ->call('saveQuickResult')
            ->assertDispatched('assessment-quick-score-saved')
            ->assertHasNoErrors()
            ->assertSet('showQuickResultModal', true)
            ->assertSet('quick_enrollment_id', '')
            ->assertSet('quick_score', '');

        $result = AssessmentResult::query()
            ->where('assessment_id', $assessment->id)
            ->where('enrollment_id', $enrollment->id)
            ->firstOrFail();

        $component
            ->set('quick_enrollment_id', (string) $enrollment->id)
            ->set('quick_score', '0')
            ->call('saveQuickResult')
            ->assertHasNoErrors()
            ->assertSet('showQuickResultModal', true)
            ->assertSet('quick_enrollment_id', '')
            ->assertSet('quick_score', '');

        $this->assertDatabaseMissing('assessment_results', ['id' => $result->id]);
        $this->assertDatabaseMissing('assessment_results', [
            'assessment_id' => $assessment->id,
            'enrollment_id' => $enrollment->id,
        ]);
    }

    public function test_assessment_delete_is_only_available_in_edit_and_is_blocked_when_results_exist(): void
    {
        [$assessment, $enrollment] = $this->assessmentContext();

        Volt::test('assessments.results', ['assessment' => $assessment])
            ->set('quick_enrollment_id', (string) $enrollment->id)
            ->set('quick_score', '80')
            ->call('saveQuickResult')
            ->assertDontSee('wire:click="deleteAssessment"', false);

        Volt::test('assessments.index')
            ->call('edit', $assessment->id)
            ->assertSee('w-[20%]', false)
            ->assertSee('w-[22%]', false)
            ->assertSee('wire:click="delete('.$assessment->id.')"', false)
            ->assertSee('disabled', false)
            ->call('delete', $assessment->id)
            ->assertHasErrors(['delete']);

        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
    }

    public function test_assessment_form_always_saves_assessments_as_active(): void
    {
        [$assessment] = $this->assessmentContext();
        $assessment->update(['is_active' => false]);

        Volt::test('assessments.index')
            ->call('edit', $assessment->id)
            ->assertDontSee('wire:model="is_active"', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($assessment->fresh()->is_active);
    }

    public function test_recurring_activity_attendance_finalizes_and_corrects_points_without_daily_attendance(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 3));
        [, $enrollment] = $this->assessmentContext();
        $activityType = AssessmentType::query()->where('code', 'activity-attendance')->firstOrFail();
        $mainAttendanceCount = StudentAttendanceRecord::query()->count();

        Volt::test('assessments.index')
            ->call('create')
            ->set('title', 'Reading Club Attendance')
            ->set('assessment_type_id', $activityType->id)
            ->set('attendance_start', '2026-11-30')
            ->set('attendance_end', '2026-12-10')
            ->set('attendance_frequency', 'weekly')
            ->call('save')
            ->assertHasErrors(['attendance_weekdays'])
            ->set('attendance_weekdays', ['1', '3', '5'])
            ->assertSee('2026-12-09')
            ->assertDontSee('2026-12-10')
            ->call('save')
            ->assertHasNoErrors();

        $activity = Assessment::query()->where('title', 'Reading Club Attendance')->firstOrFail();
        $otherTeacher = Teacher::query()->create([
            'first_name' => 'Other',
            'last_name' => 'Teacher',
            'phone' => '0944000202',
            'status' => 'active',
        ]);
        $otherGroup = Group::query()->create([
            'course_id' => $enrollment->group->course_id,
            'academic_year_id' => $enrollment->group->academic_year_id,
            'teacher_id' => $otherTeacher->id,
            'name' => 'Other Activity Group',
            'capacity' => 12,
            'is_active' => true,
        ]);
        $activity->groupDetails()->create(['group_id' => $otherGroup->id]);
        $otherStudent = $enrollment->student->replicate(['student_number']);
        $otherStudent->first_name = 'Other Group';
        $otherStudent->save();
        $otherEnrollment = Enrollment::query()->create([
            'student_id' => $otherStudent->id,
            'group_id' => $otherGroup->id,
            'enrolled_at' => '2026-12-01',
            'status' => 'active',
        ]);
        $student = $enrollment->student->replicate(['student_number']);
        $student->first_name = 'Later';
        $student->save();
        $laterEnrollment = Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $enrollment->group_id,
            'enrolled_at' => '2026-12-04',
            'status' => 'active',
        ]);

        $manager = auth()->user();
        $teacherUser = User::factory()->create();
        $teacherUser->assignRole('teacher');
        $enrollment->group->teacher->update(['user_id' => $teacherUser->id]);
        $this->actingAs($teacherUser);
        Volt::test('assessments.index')->assertSee($activity->title);
        $groupDetail = $activity->groupDetails()->where('group_id', $enrollment->group_id)->firstOrFail();
        Volt::test('assessments.results', ['assessment' => $activity])
            ->assertSee('wire:loading.inline-flex wire:target="attendanceDate"', false)
            ->assertSee(__('activity_attendance.loading'))
            ->assertSee('wire:loading.attr="disabled" wire:target="attendanceDate"', false)
            ->set('attendanceDate', '2026-12-04')
            ->assertSee('data-assessment-status="upcoming"', false)
            ->assertDontSee('data-assessment-status="absent"', false)
            ->call('markQuickAttendance', $enrollment->id)
            ->assertHasErrors(['attendanceDate']);
        $this->assertSame(0, $groupDetail->attendanceSessions()->count());

        $this->travelTo(now()->setDate(2026, 12, 4));
        Volt::test('assessments.results', ['assessment' => $activity])
            ->assertSet('selectedGroupId', $enrollment->group_id)
            ->assertDontSee($otherGroup->name)
            ->set('attendanceDate', '2026-12-04')
            ->assertSee('data-assessment-status="absent"', false)
            ->assertDontSee('saveAttendanceSheet', false)
            ->call('openQuickAttendance')
            ->assertSet('showQuickResultModal', true)
            ->call('markQuickAttendance', $enrollment->id)
            ->assertSet('showQuickResultModal', true)
            ->assertHasNoErrors()
            ->assertSee('data-assessment-status="present"', false)
            ->assertSee('data-assessment-status="absent"', false)
            ->call('finalizeAttendance')
            ->assertForbidden();
        $sheet = $groupDetail->attendanceSessions()->where('session_date', '2026-12-04')->firstOrFail();

        $this->assertSame([$enrollment->id => 'present'], $sheet->marks);
        Volt::test('assessments.results', ['assessment' => $activity])
            ->set('attendanceExportScope', 'group')
            ->assertSee('name="group_id"', false)
            ->assertSee('name="date_from"', false)
            ->assertSee('name="date_to"', false)
            ->call('closeAttendanceExport')
            ->assertDontSee('data-attendance-export', false);

        $pdfGroups = null;
        View::composer('exports.assessment-results-pdf', function ($view) use (&$pdfGroups): void {
            $pdfGroups = $view->getData()['groups'];
        });
        $pdf = fn (array $params) => route('assessments.results.pdf', ['assessment' => $activity] + $params, absolute: false);
        $this->getJson($pdf(['date_from' => '2026-12-04', 'date_to' => '2026-12-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->get($pdf(['group_id' => $enrollment->group_id, 'date_from' => '2026-12-04', 'date_to' => '2026-12-04']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertCount(1, $pdfGroups);
        $this->assertSame(['present' => 1, 'absent' => 0, 'score' => 100.0], $pdfGroups->first()->attendance_summary[$enrollment->id]);
        $this->get($pdf(['date_from' => '2026-12-02', 'date_to' => '2026-12-04']))->assertOk();
        $this->assertCount(1, $pdfGroups);
        $this->assertSame(50.0, $pdfGroups->first()->attendance_summary[$enrollment->id]['score']);
        $this->assertNull($groupDetail->fresh()->attendance_finalized_at);
        Volt::test('assessments.results', ['assessment' => $activity])
            ->set('attendanceDate', '2026-12-04')
            ->assertDontSee('wire:click="toggleAttendanceCancellation"', false)
            ->call('toggleAttendanceCancellation')
            ->assertForbidden();
        $this->assertFalse($sheet->fresh()->is_cancelled);

        $teacherUser->givePermissionTo('assessment-results.cancel-attendance-session');
        Volt::test('assessments.results', ['assessment' => $activity])
            ->set('attendanceDate', '2026-12-04')
            ->assertSee(__('activity_attendance.cancel_session'))
            ->call('toggleAttendanceCancellation')
            ->assertHasNoErrors()
            ->assertSee(__('activity_attendance.restore_session'))
            ->call('toggleAttendanceCancellation')
            ->assertHasNoErrors();
        $this->assertFalse($sheet->fresh()->is_cancelled);
        $this->assertSame($sheet->marks, $sheet->fresh()->marks);
        Volt::test('assessments.results', ['assessment' => $activity])
            ->call('selectGroup', $otherGroup->id)
            ->assertForbidden();
        Volt::test('assessments.results', ['assessment' => $activity])
            ->assertDontSee($otherStudent->full_name)
            ->call('markQuickAttendance', $otherEnrollment->id)
            ->assertNotFound();
        $this->actingAs($manager);

        $results = Volt::test('assessments.results', ['assessment' => $activity])
            ->assertSee($otherGroup->name)
            ->assertSet('selectedGroupId', null)
            ->assertDontSee('selectAllAttendanceGroups', false)
            ->assertSee('2026-12-04 · '.__('activity_attendance.open'))
            ->assertSee('2026-12-07 · '.__('activity_attendance.upcoming'))
            ->assertSee($enrollment->student->full_name)
            ->assertSee($otherStudent->full_name)
            ->set('attendanceDate', '2026-12-02')
            ->call('openQuickAttendance')
            ->call('markQuickAttendance', $otherEnrollment->id)
            ->assertHasNoErrors()
            ->assertSet('selectedGroupId', null)
            ->assertSee('2026-12-02 · '.__('activity_attendance.open'))
            ->call('closeQuickResultModal')
            ->call('selectGroup', $enrollment->group_id)
            ->assertSee('2026-12-02 · '.__('activity_attendance.open'))
            ->assertDontSee($otherStudent->full_name)
            ->call('selectGroup', $enrollment->group_id)
            ->assertSet('selectedGroupId', null)
            ->assertSee($otherStudent->full_name)
            ->call('selectGroup', $enrollment->group_id)
            ->assertDontSee($student->full_name)
            ->set('attendanceDate', '2026-12-04')
            ->assertSee($student->full_name)
            ->call('finalizeAttendance')
            ->assertHasErrors(['attendanceDate']);
        $otherSheet = $activity->groupDetails()->where('group_id', $otherGroup->id)->firstOrFail()
            ->attendanceSessions()->where('session_date', '2026-12-02')->firstOrFail();
        $this->assertSame([$otherEnrollment->id => 'present'], $otherSheet->marks);

        foreach (['2026-11-30', '2026-12-02'] as $date) {
            $results->set('attendanceDate', $date)
                ->call('markQuickAttendance', $enrollment->id)
                ->assertHasNoErrors();
        }
        $results->set('attendanceDate', '2026-12-04')
            ->call('markQuickAttendance', $laterEnrollment->id)
            ->assertHasNoErrors();

        $this->travelTo(now()->setDate(2026, 12, 7));
        $results->set('attendanceDate', '2026-12-07')
            ->assertSee('2026-12-07 · '.__('activity_attendance.open'))
            ->assertSee('data-assessment-status="absent"', false)
            ->assertDontSee('saveAttendanceSheet', false);
        $this->assertFalse($groupDetail->attendanceSessions()->where('session_date', '2026-12-07')->exists());

        $results->set('attendanceDate', '2026-12-09')
            ->call('toggleAttendanceCancellation')
            ->assertHasNoErrors()
            ->assertSee('data-assessment-status="cancelled"', false)
            ->set('resultStatusFilter', 'present')
            ->assertSee(__('activity_attendance.no_matches'))
            ->assertDontSee('data-assessment-status="cancelled"', false);
        $this->assertSame(0, $activity->results()->count());
        $results->call('finalizeAttendance')->assertHasNoErrors();

        $result = $activity->results()->where('enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame('75.00', $result->score);
        $this->assertSame('50.00', $activity->results()->where('enrollment_id', $laterEnrollment->id)->value('score'));
        $this->assertFalse($groupDetail->attendanceSessions()->where('session_date', '2026-12-07')->exists());
        $this->assertSame(8, (int) PointTransaction::query()->where('source_type', 'assessment_result')
            ->where('source_id', $result->id)->effectiveActive()->sum('points'));

        $results->set('attendanceDate', '2026-12-07')
            ->call('markQuickAttendance', $enrollment->id)
            ->assertHasNoErrors()
            ->call('finalizeAttendance')
            ->assertHasNoErrors();
        $this->assertSame('100.00', $result->fresh()->score);
        $this->assertSame(10, (int) PointTransaction::query()->where('source_type', 'assessment_result')
            ->where('source_id', $result->id)->effectiveActive()->sum('points'));
        $this->travelTo(now()->setDate(2026, 12, 9));
        $results->set('attendanceDate', '2026-12-09')
            ->call('toggleAttendanceCancellation')
            ->assertHasNoErrors();
        $this->assertSame('80.00', $result->fresh()->score);
        $this->assertSame(8, (int) PointTransaction::query()->where('source_type', 'assessment_result')
            ->where('source_id', $result->id)->effectiveActive()->sum('points'));
        $this->assertSame($mainAttendanceCount, StudentAttendanceRecord::query()->count());

        Group::query()->create([
            'course_id' => $enrollment->group->course_id,
            'academic_year_id' => $enrollment->group->academic_year_id,
            'teacher_id' => $otherTeacher->id,
            'name' => 'New Group Added After Attendance',
            'capacity' => 12,
            'is_active' => true,
        ]);
        Volt::test('assessments.index')
            ->call('edit', $activity->id)
            ->assertSee(__('activity_attendance.schedule_locked'))
            ->set('title', 'Updated Activity Title')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Updated Activity Title', $activity->fresh()->title);
        $this->assertSame(2, $activity->groups()->count());
    }

    public function test_attendance_pdf_handles_large_branded_reports_across_years(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        [$assessment, $enrollment] = $this->assessmentContext();
        $assessment->update([
            'attendance_schedule' => ['frequency' => 'daily', 'starts_on' => '2026-12-04', 'ends_on' => '2027-01-13'],
            'assessment_type_id' => AssessmentType::where('code', 'activity-attendance')->firstOrFail()->id,
        ]);
        $assessment->groupDetails()->create(['group_id' => $enrollment->group_id]);
        for ($i = 1; $i < 4; $i++) {
            $group = $enrollment->group->replicate();
            $group->name = 'Activity group '.$i;
            $group->save();
            $assessment->groupDetails()->create(['group_id' => $group->id]);
        }

        // Repeating this image in four group headers used to exceed mPDF's 1 MB HTML limit.
        $logo = file_get_contents(public_path('images/course-calendar-background.png'));
        $this->mock(\App\Services\PdfBrandingService::class)->shouldReceive('logoSource')
            ->andReturn('data:image/png;base64,'.base64_encode($logo));

        $response = $this->get(route('assessments.results.pdf', [
            'assessment' => $assessment, 'date_from' => '2026-12-04', 'date_to' => '2027-01-13',
        ], absolute: false))->assertOk()->assertHeader('content-type', 'application/pdf');

        $inspector = new Mpdf(['tempDir' => storage_path('app/mpdf')]);
        $this->assertSame(4, $inspector->setSourceFile(StreamReader::createByString($response->getContent())));
        $this->assertStringContainsString('/Subtype /Image', $response->getContent());
    }

    private function assessmentContext(bool $authenticate = true): array
    {
        $this->seed();

        if ($authenticate) {
            $manager = User::factory()->create([
                'username' => 'assessment-manager',
                'phone' => '0666000200',
            ]);
            $manager->assignRole('manager');
            $this->actingAs($manager);
        }

        $parent = ParentProfile::create([
            'father_name' => 'Assessment Parent',
            'father_phone' => '0944000200',
        ]);

        $teacher = Teacher::create([
            'first_name' => 'Assessment',
            'last_name' => 'Teacher',
            'phone' => '0944000201',
            'status' => 'active',
        ]);

        $course = Course::create([
            'name' => 'Assessment Course',
            'is_active' => true,
        ]);

        $student = Student::create([
            'parent_id' => $parent->id,
            'first_name' => 'Assessment',
            'last_name' => 'Student',
            'birth_date' => '2014-05-12',
            'status' => 'active',
        ]);

        $yearId = AcademicYear::query()->where('is_current', true)->value('id');
        $quizTypeId = AssessmentType::query()->where('code', 'quiz')->value('id');

        $group = Group::create([
            'course_id' => $course->id,
            'academic_year_id' => $yearId,
            'teacher_id' => $teacher->id,
            'name' => 'Assessment Group',
            'capacity' => 12,
            'is_active' => true,
        ]);

        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'enrolled_at' => '2026-09-01',
            'status' => 'active',
        ]);

        $assessment = Assessment::create([
            'group_id' => $group->id,
            'assessment_type_id' => $quizTypeId,
            'title' => 'Weekly Quiz',
            'total_mark' => 100,
            'pass_mark' => 60,
            'is_active' => true,
            'created_by' => $authenticate ? auth()->id() : null,
        ]);

        return [$assessment, $enrollment];
    }
}
