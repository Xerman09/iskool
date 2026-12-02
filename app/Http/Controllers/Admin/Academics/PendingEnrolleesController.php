<?php

namespace App\Http\Controllers\Admin\Academics;

use App\Course;
use App\SmOptionalSubjectAssign;
use App\Models\StudentRecord;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Traits\EnrollmentBalanceBreakdown;
use Brian2694\Toastr\Facades\Toastr;
use Modules\Fees\Entities\FmFeesInvoice;
use Illuminate\Support\Facades\Log;

/**
 * The students whose invoice is the next thing standing between them and being
 * enrolled: registration done, nothing billed yet.
 *
 * 'pending' on its own does not say that. It is one status covering three
 * different jobs - register the subjects, raise the invoice, take the money -
 * and only the middle one belongs here. Reception used to reach it through
 * Assign Program, reading down a table of every student the school has ever
 * admitted and working out for each whether an invoice existed. This queue is
 * that reading, already done: everyone on it can be invoiced right now, and the
 * button does it.
 *
 * For a college, raising the invoice stays with
 * AssignProgramController@generateInvoice, which the button posts to. Basic
 * education raises it through generate() below, which hands the work to the
 * same enrollBasicEdLearner() admission used to call, so there is still one
 * implementation of what a basic-education enrolment invoice is.
 */
class PendingEnrolleesController extends Controller
{
    use EnrollmentBalanceBreakdown;

    public function __construct()
    {
        $this->middleware('PM');
    }

    public function index(Request $request)
    {
        try {
            $schoolId = auth()->user()->school_id;

            $courses = Course::selectable()->where('school_id', $schoolId)->get();

            /* This year's records only, and only the ones not yet promoted - a
               record from a year that has ended keeps the standing it closed on
               and is nobody's work today. */
            $records = StudentRecord::where('school_id', $schoolId)
                ->where('academic_id', getAcademicId())
                ->where('is_promote', 0)
                ->where('enrollment_status', 'pending')
                ->with(['studentDetail.course', 'class'])
                ->get()
                /* studentDetail() is a withDefault() relation, so a record whose
                   student row is gone hands back a blank model rather than null.
                   Guarding on ->id is what actually excludes those; a null check
                   would pass every one of them straight through. */
                ->filter(fn ($record) => optional($record->studentDetail)->id);

            if ($request->filled('course_id')) {
                $records = $records->filter(
                    fn ($record) => $record->studentDetail->course_id == $request->course_id
                );
            }

            /* Two lookups for the whole queue rather than two per row. Registered
               subjects are what generateInvoice() refuses without, and an existing
               enrolment invoice is what means the billing is already done - between
               them they decide who belongs on this screen at all. */
            $subjectCounts = SmOptionalSubjectAssign::where('school_id', $schoolId)
                ->where('academic_id', getAcademicId())
                ->whereIn('student_id', $records->pluck('student_id'))
                ->get(['student_id'])
                ->countBy('student_id');

            // Keyed by record, which is what ties an invoice to a year (see
            // newOrderInvoice()).
            $invoicedRecordIds = FmFeesInvoice::where('school_id', $schoolId)
                ->where('type', 'fees')
                ->whereIn('record_id', $records->pluck('id'))
                ->pluck('record_id');

            // SmStudent carries semester_id but has no semester relation, so the
            // names are looked up once here instead of per row.
            $semesters = \App\Semester::where('school_id', $schoolId)->get()->keyBy('id');

            /* Already billed: their invoice exists, so the money is the cashier's
               business now, not this queue's. */
            $records = $records->reject(fn ($record) => $invoicedRecordIds->contains($record->id));

            /* Registered nothing yet, so there is no load to price and
               generateInvoice() would refuse. They are not this screen's work, but
               neither is anybody else's - nothing in the system lists them - so the
               count is carried through and shown above the table rather than
               dropped silently.

               Basic education registers nothing: the year level is the load. Every
               pending learner there is ready to bill, so nobody is held back. */
            $basicEd = isBasicEd();

            $awaitingRegistration = $basicEd ? collect() : $records->filter(
                fn ($record) => $subjectCounts->get($record->student_id, 0) === 0
            );

            $rows = $records
                ->filter(fn ($record) => $basicEd || $subjectCounts->get($record->student_id, 0) > 0)
                ->map(function ($record) use ($subjectCounts, $semesters, $basicEd) {
                    $student = $record->studentDetail;

                    if ($basicEd) {
                        $this->priceAtRecordLevel($student, $record);
                    }

                    /* What generating will bill, and what has to land before the
                       record flips to 'enrolled' (see FeesExtendedController). Shown
                       before the click, so reception is not generating blind. A
                       student with no year level set prices nothing, so the breakdown
                       is skipped rather than asked for. */
                    $breakdown = $student->class_id ? $this->balanceBreakdownFor($student) : null;

                    return [
                        'record' => $record,
                        'student' => $student,
                        'semester' => optional($semesters->get($student->semester_id))->semester_name,
                        'subjectCount' => $subjectCounts->get($student->id, 0),
                        'totalAmount' => $breakdown['totalAmount'] ?? null,
                        'downPayment' => $breakdown['downPayment'] ?? null,
                    ];
                })
                // So the same student is always in the same place on the screen.
                ->sortBy(fn ($row) => $row['student']->full_name)
                ->values();

            $awaitingRegistrationCount = $awaitingRegistration->count();

            return view('backEnd.academics.pendingEnrollees', compact(
                'rows',
                'courses',
                'awaitingRegistrationCount'
            ));
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': ' . $e->getMessage(), ['exception' => $e]);
            Toastr::error('Operation Failed', 'Failed');
            return redirect()->back();
        }
    }

    /**
     * Raise the enrolment invoice for one or more basic-education learners.
     *
     * A college keeps AssignProgramController@generateInvoice, which checks subject
     * registration first. Basic education has nothing to register, and Assign
     * Program - the permission that route sits behind - is hidden there, so this
     * queue carries its own. One learner opens their invoice for the down payment;
     * several (a section just promoted) come back to the queue with a count.
     */
    public function generate(Request $request)
    {
        if (!isBasicEd()) {
            abort(404);
        }

        $request->validate([
            'student_ids' => 'required|array|min:1',
            'student_ids.*' => 'integer',
        ]);

        $schoolId = auth()->user()->school_id;
        $created = collect();
        $alreadyBilled = 0;
        $nothingToBill = [];

        try {
            /* This year's pending records, the same population the queue lists -
               so a posted id for a learner already enrolled, or from another
               school, is simply not found rather than billed again. */
            $records = StudentRecord::where('school_id', $schoolId)
                ->where('academic_id', getAcademicId())
                ->where('is_promote', 0)
                ->where('enrollment_status', 'pending')
                ->whereIn('student_id', $request->student_ids)
                ->with('studentDetail')
                ->get()
                ->filter(fn ($record) => optional($record->studentDetail)->id);

            foreach ($records as $record) {
                $student = $record->studentDetail;

                $exists = FmFeesInvoice::where('school_id', $schoolId)
                    ->where('record_id', $record->id)
                    ->where('type', 'fees')
                    ->exists();

                if ($exists) {
                    $alreadyBilled++;
                    continue;
                }

                /* Billing is a write, so the corrected year level is kept: the
                   balance summary and the student account read the same row. */
                if ($this->priceAtRecordLevel($student, $record)) {
                    $student->save();
                }

                $invoice = $this->enrollBasicEdLearner($student, $record);

                if ($invoice) {
                    $created->push($invoice);
                } else {
                    $nothingToBill[] = $student->full_name;
                }
            }

            if ($created->count() === 1 && count($request->student_ids) === 1) {
                Toastr::success(__('academics.pending_generated_one'), 'Success');

                return redirect()->route('fees.fees-invoice-view', ['id' => $created->first()->id, 'state' => 'view']);
            }

            if ($created->isNotEmpty()) {
                Toastr::success(__('academics.pending_generated_many', ['count' => $created->count()]), 'Success');
            }
            if ($alreadyBilled) {
                Toastr::info(__('academics.pending_already_billed', ['count' => $alreadyBilled]), 'Info');
            }
            if ($nothingToBill) {
                /* Not an error in the learner: the school has not set tuition or
                   fees for that year level yet. Named, so the gap can be fixed. */
                Toastr::warning(__('academics.pending_nothing_to_bill', ['names' => implode(', ', $nothingToBill)]), 'Warning');
            }

            return redirect()->route('pending-enrollees');
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': ' . $e->getMessage(), ['exception' => $e]);
            Toastr::error('Operation Failed', 'Failed');
            return redirect()->back();
        }
    }

    /**
     * Price a basic-education learner at the year level of this year's record.
     *
     * The breakdown reads the student row's class_id, which promotion only began
     * advancing for basic education with this change - learners promoted before
     * it still carry the year level they were admitted to. The record is what this
     * year's enrolment is for, so it wins. Changes the model in memory and says
     * whether it did; the caller decides whether to keep it.
     */
    private function priceAtRecordLevel($student, StudentRecord $record)
    {
        if ($record->class_id && (int) $student->class_id !== (int) $record->class_id) {
            $student->class_id = $record->class_id;
            $student->unsetRelation('class');

            return true;
        }

        return false;
    }
}
