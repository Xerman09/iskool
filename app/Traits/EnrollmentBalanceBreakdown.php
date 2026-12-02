<?php

namespace App\Traits;

use App\Course;
use App\ClassTuition;
use App\SmStudent;
use App\SmSubject;
use App\SmAcademicYear;
use App\PaymentPlanAssign;
use App\Models\StudentRecord;
use App\Scopes\AcademicSchoolScope;
use Modules\Fees\Entities\FmFeesType;
use Modules\Fees\Entities\FmFeesInvoice;
use Modules\Fees\Entities\FmFeesTransaction;
use Modules\Fees\Entities\FmFeesInvoiceChield;

trait EnrollmentBalanceBreakdown
{
    use EnrollmentInvoicing;

    protected function balanceBreakdownFor(SmStudent $student)
    {
        $basicEd = isBasicEd();

        $course = Course::where('school_id', $student->school_id)->find($student->course_id);
        $pricePerUnit = $basicEd ? 0 : (optional($course)->price_per_unit ?: 0);

        /* Basic education's tuition, which is priced per year level rather than
           per unit and so belongs to the year, not to a term. Read once here and
           added as a single line after the term loop below - splitting it across
           quarters would invent a division the school never made. */
        $basicEdTuition = $basicEd
            ? ClassTuition::amountFor($student->class_id, getAcademicId(), $student->school_id)
            : 0.0;

        // Which terms this learner is billed for. A college reads them off the
        // curriculum, because the subject load is what sets the price. Basic education
        // charges a flat amount per grade level instead, so the terms that matter are
        // simply the ones someone has defined a fee against for this year level.
        $semesterIds = $basicEd
            ? FmFeesType::where('school_id', $student->school_id)
                ->where('class_id', $student->class_id)
                ->distinct()
                ->orderBy('semester_id')
                ->pluck('semester_id')
            : SmSubject::where('course_id', $student->course_id)
                ->where('curriculum_version_id', $student->curriculum_version_id)
                ->where('class_id', $student->class_id)
                ->distinct()
                ->orderBy('semester_id')
                ->pluck('semester_id');

        $allLines = collect();
        $firstSemLines = collect();
        $firstSemTotal = null;
        $total = 0;

        foreach ($semesterIds as $index => $semesterId) {
            $semester = \App\Semester::find($semesterId);

            /* One curriculum version. A student follows the version they were admitted
               under, and the others stay on file for the cohorts still finishing them -
               so summing without this charged every version of the year level at once,
               and the bill grew by a whole curriculum each time one was added. */
            $units = $basicEd ? 0 : SmSubject::where('course_id', $student->course_id)
                ->where('curriculum_version_id', $student->curriculum_version_id)
                ->where('class_id', $student->class_id)
                ->where('semester_id', $semesterId)
                ->sum('units');
            $unitsPrice = $units * $pricePerUnit;

            // 'feesType' is null for the tuition line (billing resolves it lazily via
            // tuitionFeesType(), which finds-or-creates - we don't want a plain read
            // like this to have the side effect of creating that fee type row).
            //
            // Basic education has no units line at all: every peso it charges is a fee
            // type entered against the grade level, tuition included, so a computed
            // line here would only add a zero on top of them.
            $semesterLines = $basicEd ? collect() : collect([[
                'label' => trim('Tuition' . ($semester ? ' — ' . $semester->semester_name : '') . " ({$units} units)"),
                'amount' => $unitsPrice,
                'feesType' => null,
            ]]);

            $miscFees = FmFeesType::where('school_id', $student->school_id)
                ->when(!$basicEd, function ($q) use ($student) {
                    // Scoped by program for a college. Basic education has none, so the
                    // grade level and term are the whole key.
                    $q->where('course_id', $student->course_id);
                })
                ->where('class_id', $student->class_id)
                ->where('semester_id', $semesterId)
                ->get();

            foreach ($miscFees as $fee) {
                $semesterLines->push(['label' => $fee->name, 'amount' => (float) $fee->amount, 'feesType' => $fee]);
            }

            $semesterTotal = $unitsPrice + $miscFees->sum('amount');

            if ($index === 0) {
                $firstSemLines = $semesterLines;
                $firstSemTotal = $semesterTotal;
            }

            $allLines = $allLines->concat($semesterLines->all());
            $total += $semesterTotal;
        }

        /* The year's tuition, led rather than trailed: it is the charge the family
           came about, and the fees under it are the additions. Added outside the
           loop because it belongs to the year - and so it still appears for a
           school that has set tuition but no other fees, where the loop above
           never runs at all.

           feesType is null for the same reason as the college tuition line:
           billing resolves it lazily through tuitionFeesType(), and a plain read
           should not have the side effect of creating that row. */
        if ($basicEd && $basicEdTuition > 0) {
            $allLines->prepend([
                'label' => trim(__('academics.tuition') . ' — ' . optional($student->class)->class_name),
                'amount' => $basicEdTuition,
                'feesType' => null,
            ]);

            $total += $basicEdTuition;
        }

        // A college student chooses whether to settle a semester at a time or the whole
        // year. Basic education enrolls for the school year as a whole - the quarters
        // are grading periods, not separate enrollments - so the invoice covers the
        // year and a payment plan is what spreads it across months.
        $isPerYear = $basicEd ? true : ($student->payment_plan == 'per_year');
        $tuitionMiscTotal = $isPerYear ? $total : ($firstSemTotal ?: 0);
        $lines = $isPerYear ? $allLines : $firstSemLines;

        $standardDownPayment = optional(generalSetting())->down_payment_amount;
        $downPayment = $standardDownPayment ? min($standardDownPayment, $tuitionMiscTotal) : $tuitionMiscTotal;

        $invoiceIds = FmFeesInvoice::where('school_id', $student->school_id)
            ->where('student_id', $student->id)
            ->where('course_id', $student->course_id)
            ->pluck('id');

        $itemsBilled = (float) FmFeesInvoiceChield::where('school_id', $student->school_id)
            ->whereIn('fees_invoice_id', $invoiceIds)
            ->whereNotNull('sm_item_id')
            ->sum('amount');

        $itemsPaid = (float) FmFeesInvoiceChield::where('school_id', $student->school_id)
            ->whereIn('fees_invoice_id', $invoiceIds)
            ->whereNotNull('sm_item_id')
            ->sum('paid_amount');

        $itemsDue = max(0, $itemsBilled - $itemsPaid);

        // "Everything added upon enrollment": the tuition/misc projection plus whatever
        // items have actually been billed onto this order's invoice(s).
        $totalAmount = $tuitionMiscTotal + $itemsBilled;

        // Only actually paid amounts reduce the balance — an unpaid line does not
        // lower what the student still owes. Covers every chield across every
        // invoice for this course (tuition/misc, items, whatever's been billed).
        $amountPaid = $this->totalAmountPaidFor($student, $invoiceIds);
        $remainingBalance = max(0, $totalAmount - $amountPaid);

        // Items are always billed/paid on their own chield line, independent of the
        // tuition payment plan - so what actually gets split into installments is the
        // tuition/misc balance only, never items (otherwise an unpaid item would get
        // paid down twice: once via the installment schedule, once via its own line).
        $tuitionRemainingBalance = max(0, $tuitionMiscTotal - ($amountPaid - $itemsPaid));

        $paymentPlan = $this->activePaymentPlanFor($student);

        if ($paymentPlan) {
            $dueNow = $itemsDue + $this->nextInstallmentRemaining($paymentPlan['schedule'], $paymentPlan['paidSoFar']);
        } else {
            // Nothing paid toward tuition/misc yet reduces the down payment owed -
            // this is the same "paid toward the enrollment invoice" figure used above
            // for tuitionRemainingBalance, since there's no separate "Down Payment"
            // line anymore - the enrollment invoice's real tuition/misc lines are it.
            $downPaymentPaid = min($downPayment, $amountPaid - $itemsPaid);
            $dueNow = max(0, $downPayment - $downPaymentPaid) + $itemsDue;
        }

        return [
            'course' => $course,
            'lines' => $lines,
            'totalAmount' => $totalAmount,
            'downPayment' => $downPayment,
            'amountPaid' => $amountPaid,
            'remainingBalance' => $remainingBalance,
            'tuitionRemainingBalance' => $tuitionRemainingBalance,
            'paymentPlan' => $paymentPlan,
            'itemsBilled' => $itemsBilled,
            'itemsDue' => $itemsDue,
            'dueNow' => $dueNow,
        ];
    }

    /**
     * Raise the enrollment invoice for a basic-education learner.
     *
     * A college takes five screens to enroll someone: admit, assign a program, let the
     * student register subjects, generate the invoice, collect. The two middle steps
     * mean nothing here - there is no program to assign and the curriculum already
     * decides the subject load - so admission or promotion leaves the learner pending,
     * and Pending Enrollees calls this once the registrar confirms they are attending
     * (PendingEnrolleesController::generate). It is not called on save: that billed
     * every promoted learner, including those who had left over the break.
     *
     * Returns the invoice, or null when there is nothing to bill yet: no grade level
     * on the record, or no fees defined against that grade level, which is simply a
     * school that has not finished its fee setup. That is not an error - admission
     * still succeeds, and the invoice appears once the fees exist.
     */
    protected function enrollBasicEdLearner(SmStudent $student, StudentRecord $record)
    {
        if (!isBasicEd() || !$record->class_id) {
            return null;
        }

        // Admission is editable, so this runs again on every save. One invoice per
        // record, and never a second set of lines on top of the first.
        $existing = FmFeesInvoice::where('school_id', $student->school_id)
            ->where('record_id', $record->id)
            ->where('type', 'fees')
            ->first();

        if ($existing) {
            return $existing;
        }

        $breakdown = $this->balanceBreakdownFor($student);

        if ($breakdown['lines']->isEmpty()) {
            return null;
        }

        if ($record->enrollment_status === null) {
            $record->enrollment_status = 'pending';
            $record->save();
        }

        // Reuse an open store order if the learner already bought something, so the
        // order of operations does not strand two invoices against one record.
        $invoice = $this->openOrderInvoiceFor($record) ?: $this->newOrderInvoice($student, $record, 'fees', 3);
        $invoice->type = 'fees';
        $invoice->save();

        foreach ($breakdown['lines'] as $line) {
            $this->addChieldLine($invoice, $line['feesType'] ?? $this->tuitionFeesType(), $line['amount']);
        }

        return $invoice;
    }

    /**
     * How much more is owed to fully cover the schedule's currently-"next"
     * installment - installment.amount minus whatever partial has already landed
     * on it (prior installments are, by definition of "next", already covered).
     */
    protected function nextInstallmentRemaining($schedule, $paidSoFar)
    {
        $next = $schedule->firstWhere('is_next', true);

        if (!$next) {
            return 0;
        }

        $cumulativeThroughNext = $schedule
            ->where('installment_no', '<=', $next['installment_no'])
            ->sum('amount');

        return max(0, $cumulativeThroughNext - $paidSoFar);
    }

    /**
     * Default suggested payment for an invoice with no payment plan yet. For a
     * not-yet-enrolled student's own enrollment invoice, that's the remaining down
     * payment (the actual threshold that flips them to "enrolled" - see
     * FeesExtendedController::markStudentEnrolledIfPending()), not the invoice's
     * full balance - a student paying a down payment shouldn't be nudged into
     * paying the whole semester up front. Everything else (store invoices, an
     * enrollment invoice for an already-enrolled student topping it up) still
     * defaults to "pay it all".
     */
    protected function suggestedAmountForInvoice(FmFeesInvoice $invoice, $invoiceDetails)
    {
        $totalDue = (float) $invoiceDetails->sum('due_amount');

        if ($invoice->type !== 'fees') {
            return $totalDue;
        }

        $student = SmStudent::find($invoice->student_id);

        // The invoice names the record it was raised against, so the standing that
        // matters is that year's, not whatever the student's latest year says.
        $record = $invoice->record_id ? StudentRecord::find($invoice->record_id) : null;

        if (!$student || optional($record)->enrollment_status === 'enrolled') {
            return $totalDue;
        }

        $downPayment = $this->balanceBreakdownFor($student)['downPayment'];
        $downPaymentRemaining = max(0, $downPayment - $this->tuitionPaidOn($invoice));

        return min($downPaymentRemaining, $totalDue);
    }

    /**
     * The active plan (if any) on a specific invoice, plus how much is due this
     * cycle - used by the generic Fees payment-collection screen, which only has
     * an invoice id to work with, not a student's full balance breakdown.
     */
    protected function activePlanForInvoice($invoiceId)
    {
        $assign = PaymentPlanAssign::where('fm_fees_invoice_id', $invoiceId)
            ->where('active_status', 1)
            ->with('planType', 'installments', 'invoice')
            ->first();

        if (!$assign) {
            return null;
        }

        $schedule = $this->installmentSchedule($assign);
        $paidSoFar = $this->installmentPaidSoFar($assign);

        return [
            'assign' => $assign,
            'schedule' => $schedule,
            'dueThisCycle' => $this->nextInstallmentRemaining($schedule, $paidSoFar),
        ];
    }

    /**
     * Whether this invoice has an active tuition payment plan that's seen any
     * payment past its baseline - the alternate route to enrollment alongside the
     * down-payment threshold (see FeesExtendedController::markStudentEnrolledIfPending()).
     * A school using "assign a plan instead of a down payment" has no down-payment
     * figure to hit, so enrollment instead follows the first payment landing on
     * the plan, however small - baseline_paid_amount already snapshots whatever
     * was paid before the plan existed, so this only fires on payment made after.
     */
    protected function hasPaymentPlanProgress(FmFeesInvoice $invoice)
    {
        $assign = PaymentPlanAssign::where('fm_fees_invoice_id', $invoice->id)
            ->where('active_status', 1)
            ->where('context', 'tuition')
            ->first();

        if (!$assign) {
            return false;
        }

        return (float) $invoice->Tpaidamount > (float) $assign->baseline_paid_amount + 0.001;
    }

    /**
     * Spread an amount (e.g. this cycle's installment) across an invoice's lines,
     * oldest line first, capped at each line's own due_amount - a starting
     * suggestion for the payment-collection screen, not a hard split; the cashier
     * can still edit any line or pay more/less than what's pre-filled.
     */
    protected function allocateAcrossLines($invoiceDetails, $amount)
    {
        $remaining = round((float) $amount, 2);
        $allocation = [];

        foreach ($invoiceDetails->sortBy('id') as $detail) {
            $due = max(0, (float) $detail->due_amount);
            $take = $remaining > 0 ? min($remaining, $due) : 0;
            $allocation[$detail->id] = round($take, 2);
            $remaining = round($remaining - $take, 2);
        }

        return $allocation;
    }

    private function activePaymentPlanFor(SmStudent $student)
    {
        /* Scoped to the year. A plan is a schedule for settling one year's invoice, and
           payment_plan_assigns records which year it was raised for - but this never read
           it, so last year's finished plan was still being reported as this year's, with
           its installments already "paid". */
        $assign = PaymentPlanAssign::where('school_id', $student->school_id)
            ->where('student_id', $student->id)
            ->where('course_id', $student->course_id)
            ->where('context', 'tuition')
            ->where('academic_id', getAcademicId())
            ->where('active_status', 1)
            ->with('planType', 'installments', 'invoice')
            ->latest()
            ->first();

        if (!$assign) {
            return null;
        }

        $schedule = $this->installmentSchedule($assign);

        return [
            'name' => optional($assign->planType)->name,
            'total' => $assign->installments->count(),
            'paid' => $schedule->where('status', 'paid')->count(),
            'schedule' => $schedule,
            'paidSoFar' => $this->installmentPaidSoFar($assign),
        ];
    }

    /**
     * How much has landed on the plan's invoice since the plan was created - the
     * invoice's real lines are already fully billed (tuition/misc, or items) before
     * any plan exists, so we don't add a synthetic "installment" line to track
     * against. Instead we snapshot what was already paid at plan-creation time
     * (baseline_paid_amount) and everything paid past that baseline is progress
     * against the schedule, however the payment happens to be split across lines.
     */
    private function installmentPaidSoFar(PaymentPlanAssign $assign)
    {
        if (!$assign->invoice) {
            return 0;
        }

        return max(0, (float) $assign->invoice->Tpaidamount - (float) $assign->baseline_paid_amount);
    }

    /**
     * Waterfall a plan's due-date schedule against paidSoFar (see
     * installmentPaidSoFar()) - installment N is "paid" once cumulative payments
     * reach the sum of installments 1..N, "partial" if that cumulative amount only
     * partly covers it, "unpaid" otherwise.
     */
    protected function installmentSchedule(PaymentPlanAssign $assign)
    {
        $paidSoFar = $this->installmentPaidSoFar($assign);

        $runningTotal = 0;
        $nextFound = false;

        return $assign->installments->values()->map(function ($installment) use (&$runningTotal, &$nextFound, $paidSoFar) {
            $before = $runningTotal;
            $runningTotal = round($runningTotal + (float) $installment->amount, 2);

            if ($paidSoFar >= $runningTotal - 0.01) {
                $status = 'paid';
            } elseif ($paidSoFar > $before) {
                $status = 'partial';
            } else {
                $status = 'unpaid';
            }

            $isNext = false;
            if (!$nextFound && $status !== 'paid') {
                $isNext = true;
                $nextFound = true;
            }

            // How much of paidSoFar actually landed inside this installment's own
            // bucket (before, runningTotal] - lets a partial installment show what's
            // still actually owed for it, not just its flat scheduled amount.
            $appliedToThis = max(0, min($paidSoFar, $runningTotal) - $before);
            $remaining = round((float) $installment->amount - $appliedToThis, 2);

            return [
                'id' => $installment->id,
                'installment_no' => $installment->installment_no,
                'amount' => (float) $installment->amount,
                'remaining' => $remaining,
                'due_date' => $installment->due_date,
                'status' => $status,
                'is_next' => $isNext,
            ];
        });
    }

    /**
     * Everything billed/paid/still due across a student's invoices, plus every
     * individual payment/receipt across them, chronologically - the combined
     * statement the per-invoice pages don't show.
     *
     * Invoices are only reliably tagged with the academic session they were
     * created in (academic_id - e.g. "2026 [1st Term]"); semester_id is never
     * stamped, so filtering happens on sessions instead:
     *   'semester'   - one session ($value = sm_academic_years.id)
     *   'year'       - every session in a year ($value = sm_academic_years.year)
     *   'whole_stay' - everything the student has ever been billed
     * AcademicSchoolScope (current session only) is lifted in every case - the
     * student is always filtered explicitly - so past sessions actually load,
     * including their eager-loaded payment lines.
     */
    protected function ledgerFor(SmStudent $student, $scope = 'semester', $value = null)
    {
        $invoiceQuery = FmFeesInvoice::withoutGlobalScope(AcademicSchoolScope::class)
            ->where('student_id', $student->id)
            ->where('school_id', $student->school_id);

        if ($scope === 'semester') {
            $invoiceQuery->where('academic_id', $value);
        } elseif ($scope === 'year') {
            $invoiceQuery->whereIn('academic_id', SmAcademicYear::where('school_id', $student->school_id)
                ->where('year', $value)
                ->pluck('id'));
        }

        /* The fee type is pinned to the current academic year by a global scope,
           but a charge raised in an earlier year points at that year's type. Left
           scoped, the lookup misses and withDefault() hands back a nameless model,
           so an older charge loses its description and reads as blank. The invoice
           query above already crosses years; the names have to as well. */
        $invoices = $invoiceQuery
            ->with([
                'invoiceDetails.feesType' => function ($q) {
                    $q->withoutGlobalScope(AcademicSchoolScope::class);
                },
                'invoiceDetails.item',
            ])
            ->orderBy('create_date')
            ->orderBy('id')
            ->get();

        $invoiceIds = $invoices->pluck('id');

        $transactions = FmFeesTransaction::withoutGlobalScope(AcademicSchoolScope::class)
            ->whereIn('fees_invoice_id', $invoiceIds)
            ->with([
                'transcationDetails' => function ($q) {
                    $q->withoutGlobalScope(AcademicSchoolScope::class)
                        ->with(['transcationFeesType' => function ($q) {
                            // Same reason as the charge lines above.
                            $q->withoutGlobalScope(AcademicSchoolScope::class);
                        }]);
                },
                'feesInvoiceInfo' => function ($q) {
                    $q->withoutGlobalScope(AcademicSchoolScope::class);
                },
            ])
            ->orderBy('created_at')
            ->get();

        $allDetails = $invoices->flatMap->invoiceDetails;

        return [
            'invoices' => $invoices,
            'transactions' => $transactions,
            'totalBilled' => (float) $allDetails->sum('amount'),
            'totalPaid' => (float) $allDetails->sum('paid_amount'),
            'totalDue' => (float) $allDetails->sum('due_amount'),
        ];
    }

    /**
     * Everything the shared transactionLedger view needs for one student:
     * reads ?scope= (semester|year|whole_stay) plus ?session_id= / ?year= from
     * the request, falls back to the student's current session/year, and only
     * offers sessions/years the student actually has invoices in (plus the
     * current one), so the dropdowns never list terms from before they enrolled.
     */
    protected function ledgerPageData(SmStudent $student, $request)
    {
        $usedSessionIds = FmFeesInvoice::withoutGlobalScope(AcademicSchoolScope::class)
            ->where('student_id', $student->id)
            ->where('school_id', $student->school_id)
            ->distinct()
            ->pluck('academic_id')
            ->push(getAcademicId());

        $sessions = SmAcademicYear::where('school_id', $student->school_id)
            ->whereIn('id', $usedSessionIds)
            ->orderBy('starting_date')
            ->get();
        $years = $sessions->pluck('year')->unique()->values();

        $scope = in_array($request->query('scope'), ['semester', 'year', 'whole_stay'], true)
            ? $request->query('scope')
            : 'semester';

        $currentSession = $sessions->firstWhere('id', getAcademicId()) ?: $sessions->last();
        $selectedSessionId = $sessions->firstWhere('id', (int) $request->query('session_id'))
            ? (int) $request->query('session_id')
            : optional($currentSession)->id;
        $selectedYear = $years->contains($request->query('year'))
            ? $request->query('year')
            : optional($currentSession)->year;

        $value = $scope === 'semester' ? $selectedSessionId : ($scope === 'year' ? $selectedYear : null);

        return array_merge($this->ledgerFor($student, $scope, $value), [
            'student' => $student,
            'scope' => $scope,
            'sessions' => $sessions,
            'years' => $years,
            'selectedSessionId' => $selectedSessionId,
            'selectedYear' => $selectedYear,
        ]);
    }

    /**
     * Sum of everything still unpaid on invoices tied to a student's earlier
     * (already-promoted-away) StudentRecords - i.e. balance carried over from a
     * prior academic year, invisible to balanceBreakdownFor() because FmFeesInvoice
     * is globally scoped to the current academic_id.
     */
    protected function priorYearBalanceFor(SmStudent $student)
    {
        /* A record belongs to a past year either because the promote flow moved the
           student on (is_promote), or simply because its academic year started before
           the one being looked at. Only the first was checked, so a school that rolls
           over by creating the next academic year - rather than by promoting - carried
           no prior balance at all, and the arrears warning never once appeared. */
        $currentYear = SmAcademicYear::where('school_id', $student->school_id)
            ->find(getAcademicId());

        /* Earlier by start date, or - when two years carry the same one, which happens
           readily because the date is typed by hand and a year copied from another
           inherits its dates - by the order they were created in. Without the tie-break
           a school whose dates all read the same had no prior years at all. */
        $priorYearIds = $currentYear
            ? SmAcademicYear::where('school_id', $student->school_id)
                ->where('id', '!=', $currentYear->id)
                ->where(function ($q) use ($currentYear) {
                    $q->where('starting_date', '<', $currentYear->starting_date)
                        ->orWhere(function ($q2) use ($currentYear) {
                            $q2->where('starting_date', $currentYear->starting_date)
                                ->where('id', '<', $currentYear->id);
                        });
                })
                ->pluck('id')
            : collect();

        $priorRecordIds = StudentRecord::where('student_id', $student->id)
            ->where('school_id', $student->school_id)
            ->where(function ($q) use ($priorYearIds) {
                $q->where('is_promote', 1)
                    ->orWhereIn('academic_id', $priorYearIds);
            })
            ->pluck('id');

        if ($priorRecordIds->isEmpty()) {
            return 0;
        }

        $invoiceIds = FmFeesInvoice::withoutGlobalScope(AcademicSchoolScope::class)
            ->where('school_id', $student->school_id)
            ->whereIn('record_id', $priorRecordIds)
            ->pluck('id');

        if ($invoiceIds->isEmpty()) {
            return 0;
        }

        return (float) FmFeesInvoiceChield::where('school_id', $student->school_id)
            ->whereIn('fees_invoice_id', $invoiceIds)
            ->sum('due_amount');
    }

    /**
     * Sum of paid_amount across every chield on the student's current-course
     * invoices - tuition/misc lines and items alike.
     */
    private function totalAmountPaidFor(SmStudent $student, $invoiceIds)
    {
        return (float) FmFeesInvoiceChield::where('school_id', $student->school_id)
            ->whereIn('fees_invoice_id', $invoiceIds)
            ->sum('paid_amount');
    }
}
