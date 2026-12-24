<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Payment;
use App\Models\PaymentSetting;
use App\Models\RefundRequest;
use App\Models\Registration;
use App\Models\Training;
use App\Support\PaymentService;
use App\Support\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The collecting officer's queues, ported from v1's
 * `admin/hrd/pending-payments.php` and `refund-mgmt.php`.
 */
class PaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString();
        $method = $request->string('method')->toString();
        $search = $request->string('search')->toString();

        $officeId = $request->user()->scopedFieldOfficeId();

        /*
         * A field office's collecting officer sees its own money and nobody
         * else's.
         *
         * This screen is reached through EnsureUserCollectsPayments rather than
         * a role list precisely because a field office's officer is a
         * field-office user — the middleware's own comment says they "keep
         * their office scoping while taking payments" — and record() beside
         * this has always re-resolved its registration that way. The list did
         * not, which made it the one payment surface that showed the region.
         *
         * Applied as closures because it has to reach six queries: the rows,
         * the status chips, the three money tallies and both refund queries. A
         * scoped list above unscoped counts would be worse than either, since
         * the totals would then describe work the officer cannot open.
         */
        $scopePayments = fn ($query) => $query->when($officeId !== null, fn ($inner) => $inner->whereHas(
            'user.profile',
            fn ($profile) => $profile->where('field_office_id', $officeId)
        ));

        $scopeRefunds = fn ($query) => $query->when($officeId !== null, fn ($inner) => $inner->whereHas(
            'payment.user.profile',
            fn ($profile) => $profile->where('field_office_id', $officeId)
        ));

        $payments = Payment::with(['user', 'training', 'verifier', 'collectingOfficer', 'registration'])
            ->where($scopePayments)
            // The verification queue defaults to the work in front of the
            // officer; every other status has to be asked for.
            ->when($status ?: PaymentStatus::Pending->value, fn ($query, $s) => $query->where('status', $s))
            ->when($method, fn ($query, $m) => $query->where('payment_method', $m))
            ->when($search, fn ($query, $s) => $query->where(function ($inner) use ($s) {
                $inner->whereHas('user', fn ($user) => $user->where('name', 'like', "%{$s}%"))
                    ->orWhere('or_number', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%")
                    ->orWhereHas('training', fn ($training) => $training->where('title', 'like', "%{$s}%"));
            }))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        // The chips and the summary keep counting the whole queue while the
        // rows below narrow — a chip whose count shrank as the officer typed
        // would read as "work disappeared".
        //
        // Both come out of one grouped query. They used to be seven: a
        // GROUP BY for the chips, and then a count and a sum per status for
        // the summary, which asked the database for the chip totals a second
        // time. The figures are per-status either way, so grouping once and
        // reading both columns off the same rows is the same answer in one
        // round trip. `toBase()` keeps `status` a raw string — the cast would
        // hand back enum instances and the array below is keyed by value.
        $paymentTotals = Payment::query()
            ->where($scopePayments)
            ->toBase()
            ->selectRaw('status, count(*) as total, COALESCE(sum(amount), 0) as amount')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $paymentCounts = $paymentTotals->map(fn ($row) => (int) $row->total);

        // A status nobody has used yet has no row, and the screen still has to
        // show it as zero rather than as an absence.
        $tallyStatus = fn (PaymentStatus $status): array => [
            'count' => (int) ($paymentTotals[$status->value]->total ?? 0),
            'amount' => (float) ($paymentTotals[$status->value]->amount ?? 0),
        ];

        $summary = [
            'pending' => $tallyStatus(PaymentStatus::Pending),
            'verified' => $tallyStatus(PaymentStatus::Verified),
            'rejected' => $tallyStatus(PaymentStatus::Rejected),
            // Everything still moving, not just the untouched ones — a claim
            // parked at MSD is as much outstanding money as one nobody has
            // looked at yet.
            'open_refunds' => $this->tally(RefundRequest::where($scopeRefunds)->whereNotIn('status', [
                RefundStatus::Refunded->value, RefundStatus::Rejected->value,
            ])),
        ];

        $refundStatus = $request->string('refund_status')->toString();

        $refundCounts = RefundRequest::query()
            ->where($scopeRefunds)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        // Open claims first: a refund sitting mid-pipeline is work, a settled
        // one is history, and mixing them buries the former under the latter.
        $refunds = RefundRequest::with([
            'payment.user', 'payment.training', 'reviewer', 'statusLogs.actor',
        ])
            ->where($scopeRefunds)
            ->when($refundStatus, fn ($query, $s) => $query->where('status', $s))
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END', [
                RefundStatus::Refunded->value, RefundStatus::Rejected->value,
            ])
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Admin/Payments/Index', [
            'payments' => $payments->through(fn (Payment $payment) => [
                'id' => $payment->id,
                'participant' => $payment->user->name,
                'training' => $payment->training->title,
                'amount' => $payment->amount,
                // The discount block. `gross` is derived from the stored pair,
                // never re-read off the training, so a later fee change cannot
                // move a figure on a closed payment.
                'prime_hrm_discount' => $payment->prime_hrm_discount,
                'discount_amount' => $payment->discount_amount,
                'gross_amount' => $payment->grossAmount(),
                'method' => $payment->payment_method->label(),
                // The machine-readable half of the line above. A batch may only
                // clear promissory notes — see bulk() — and the page has to know
                // which rows those are without matching on a display label.
                'is_promissory' => $payment->payment_method === PaymentMethod::Promissory,
                'reference_number' => $payment->reference_number,
                'payment_date' => $payment->payment_date->format('d M Y'),
                'payment_date_ts' => $payment->payment_date->timestamp,
                'status' => $payment->status->value,
                'status_label' => $payment->statusLabel(),
                'rejection_reason' => $payment->rejection_reason,
                // The officer's own notes, recorded at verification or the
                // counter — and the trail of a refund riding on this payment.
                'remarks' => $payment->remarks,
                'verified_by' => $payment->verifier?->name,
                'or_number' => $payment->or_number,
                'or_date' => $payment->or_date?->format('d M Y'),
                'collecting_officer' => $payment->collectingOfficer?->name,
                // What the fee is billed to, carried from the registration —
                // an agency charge is receipted to the agency, not the person.
                'charge_to' => $payment->registration?->charge_to?->label(),
                'proof_url' => $payment->proof_path ? route('payments.proof', $payment) : null,
                /*
                 * A payment that should have come with a document and did not.
                 *
                 * The participant's form accepts an online transfer with no
                 * slip rather than turning them away, so the gap has to surface
                 * somewhere a person will act on it — here, next to the verify
                 * button. Only for methods that expect one: cash has a counter
                 * receipt and a promissory note is itself the document, so
                 * neither is ever missing anything.
                 */
                'proof_missing' => $payment->proof_path === null
                    && $payment->payment_method->expectsProof(),
            ]),
            'paymentCounts' => $paymentCounts,
            'summary' => $summary,
            'filters' => [
                'status' => $status,
                'method' => $method,
                'search' => $search,
                'refund_status' => $refundStatus,
            ],
            'statuses' => PaymentStatus::options(),
            'methods' => PaymentMethod::options(),
            'refunds' => $refunds->through(fn (RefundRequest $refund) => [
                'id' => $refund->id,
                'request_code' => $refund->request_code,
                'participant' => $refund->payment->user->name,
                'training' => $refund->payment->training->title,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'status' => $refund->status->value,
                'status_label' => $refund->status->label(),
                // The payee block. Only staff who handle payments see the full
                // account number — see accountNumberFor().
                'account_name' => $refund->account_name,
                'bank_name' => $refund->bank_name,
                'account_number' => $this->accountNumberFor($refund, $request),
                'proof_url' => $refund->proof_path
                    ? route('payments.refund-proof', $refund)
                    : null,
                'rejection_reason' => $refund->rejection_reason,
                'reviewed_by' => $refund->reviewer?->name,
                'submitted_at' => $refund->created_at->format('d M Y'),
                // Exactly one forward move is ever offered, so the screen
                // cannot put the pipeline out of order.
                'next_stage' => $refund->status->next() === null ? null : [
                    'value' => $refund->status->next()->value,
                    'label' => $refund->status->next()->label(),
                ],
                'can_act' => $refund->status->isOpen(),
                'trail' => $refund->statusLogs->map(fn ($log) => [
                    'to' => $log->to_status->label(),
                    'notes' => $log->notes,
                    'actor' => $log->actor?->name ?? 'Participant',
                    'at' => $log->changed_at->format('d M Y, g:i A'),
                ])->all(),
            ]),
            'refundCounts' => $refundCounts,
            'refundStatuses' => RefundStatus::options(),
            // The ordered stages, so the screen can draw the pipeline without
            // hardcoding a second copy of it.
            'refundPipeline' => collect(RefundStatus::pipeline())
                ->map(fn (RefundStatus $stage) => ['value' => $stage->value, 'label' => $stage->label()])
                ->all(),
            // The bank account participants are told to deposit training fees
            // into. Editing this row updates every approval notification and
            // every payment prompt at once.
            'paymentSettings' => PaymentSetting::current()->only([
                'bank_name', 'account_name', 'account_number', 'instructions',
            ]),
            // HRD's to edit; the Field Office verifies payments but does not
            // move the region's account. The button follows the route gate.
            'canEditPaymentSettings' => $request->user()->managesPaymentSettings(),
        ]);
    }

    /**
     * Count and value of a payment or refund bucket, for the stats strip.
     *
     * @return array{count: int, amount: int|float}
     */
    /**
     * Re-resolve a route-bound payment inside the officer's own field office.
     *
     * Route model binding resolves by id alone, so without this a scoped
     * officer could act on another office's payment simply by posting its id —
     * the screen would never offer it, which is exactly why the guard cannot
     * live on the screen. record() has always done this for its registration;
     * the review endpoints had not.
     *
     * Not-found rather than forbidden, so the answer does not confirm that a
     * payment with that id exists.
     */
    private function scopedPayment(Request $request, Payment $payment): Payment
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        return Payment::whereKey($payment->getKey())
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->firstOr(fn () => abort(404));
    }

    private function tally($query): array
    {
        return [
            'count' => (clone $query)->count(),
            'amount' => (float) (clone $query)->sum('amount'),
        ];
    }

    public function review(Request $request, Payment $payment): RedirectResponse
    {
        $payment = $this->scopedPayment($request, $payment);

        /*
         * Verifying money issues the official receipt, so the OR number and
         * its date are part of the decision rather than an afterthought. Both
         * used to be optional here — the only exception they needed to serve
         * was a promissory note — which let a fee be marked paid with no
         * receipt behind it, the one record finance reconciles on. A note is
         * still verified without them: no money has arrived, so no receipt
         * exists yet. Rejecting needs neither.
         */
        $issuesReceipt = fn () => $request->input('decision') === PaymentStatus::Verified->value
            && $payment->payment_method->isSettlement();

        $validated = $request->validate([
            'decision' => ['required', Rule::in([PaymentStatus::Verified->value, PaymentStatus::Rejected->value])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            // Not unique: one official receipt often covers several
            // participants — an agency paying for a group — so the same
            // number legitimately stands on several payments.
            'or_number' => [
                Rule::requiredIf($issuesReceipt),
                'nullable', 'string', 'max:32',
            ],
            'or_date' => [Rule::requiredIf($issuesReceipt), 'nullable', 'date', 'before_or_equal:today'],
            // Officer-only, by design: the discount is an entitlement CSC
            // verifies, so it is never something the participant ticks on the
            // way in.
            'prime_hrm_discount' => ['boolean'],
        ]);

        if ($validated['decision'] === PaymentStatus::Verified->value) {
            PaymentService::verify(
                $payment,
                $request->user(),
                $validated['remarks'] ?? null,
                [
                    'or_number' => $validated['or_number'] ?? null,
                    'or_date' => $validated['or_date'] ?? null,
                ],
                (bool) ($validated['prime_hrm_discount'] ?? false),
            );
        } else {
            PaymentService::reject($payment, $request->user(), (string) ($validated['remarks'] ?? ''));
        }

        return back()->with('success', 'Payment reviewed.');
    }

    /**
     * Verify a batch of promissory notes in one action.
     *
     * A thousand-seat event admits walk-ins on notes all morning, and clearing
     * them one dialog at a time is the queue this exists to remove.
     *
     * Notes only, and that is the whole design rather than a first cut.
     * Verifying real money issues an official receipt, and finance reconciles
     * on it — so a batch could only
     * verify cash by leaving every receipt blank, which is precisely the
     * control the OR exists to be. A promissory note is the one payment
     * verified *without* a receipt, because no money has arrived yet; there is
     * nothing for a batch to skip over. Anything else in the selection is
     * counted and reported rather than silently passed by.
     *
     * No undo, deliberately. The roster's bulk actions offer one because a
     * review is an opinion; a verified note has approved a registration and
     * mailed the participant about it. Taking money decisions back is a
     * reversal with its own trail, not a thirty-second window.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $officeId = $request->user()->scopedFieldOfficeId();

        /*
         * Re-resolved under the office scope rather than taken on trust, the
         * same way the counter payment re-resolves its registration: a list of
         * ids posted from a page must never become a way to act on a payment
         * the officer cannot see.
         */
        $payments = Payment::with(['registration.training', 'user'])
            ->whereIn('id', $validated['ids'])
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->get();

        $verified = 0;
        $skipped = 0;

        foreach ($payments as $payment) {
            if ($payment->status !== PaymentStatus::Pending
                || $payment->payment_method !== PaymentMethod::Promissory) {
                $skipped++;

                continue;
            }

            PaymentService::verify($payment, $request->user(), $validated['remarks'] ?? null);
            $verified++;
        }

        // Ids that resolved to nothing are counted too. Silence there would
        // hide an office-scope mismatch behind a cheerful total.
        $skipped += count($validated['ids']) - $payments->count();

        $message = "{$verified} promissory note(s) verified.";

        return back()->with('success', $skipped === 0
            ? $message
            : "{$message} {$skipped} skipped (not a pending promissory note — verify those individually).");
    }

    /**
     * Record money taken at the counter, ported from v1's `payment-actions.php`.

     *
     * The participant paid cash at the desk and left with the receipt, so there
     * is no upload to review — the officer enters what is on the OR stub. The
     * registration is re-resolved against the field-office scope first, exactly
     * as the roster is, so a scoped officer cannot record a payment against
     * another office's participant by posting its id.
     */
    public function record(Request $request, Registration $registration): RedirectResponse
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        $registration = Registration::whereKey($registration->getKey())
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->firstOr(fn () => abort(404));

        $registration->loadMissing('training');

        $method = PaymentMethod::tryFrom((string) $request->input('payment_method'));

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'payment_method' => [
                'required',
                // A promissory note is only on offer where the training was
                // published as accepting one. One rule, shared with the
                // participant's own form — see PaymentMethod::rule().
                PaymentMethod::rule($registration->training->accepts_promissory),
            ],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            /*
             * Recorded when the officer has it, never demanded. The OR below is
             * this door's receipt; the transfer or cheque number is finance's
             * cross-reference, and it is often still on a document sitting with
             * the agency when the money is already in the till. Blocking the
             * entry on it would hold up a payment that has demonstrably
             * happened — see PaymentMethod::collectsReference(), which decides
             * whether the form offers the field at all.
             */
            'reference_number' => ['nullable', 'string', 'max:64'],
            // The receipt is the whole point of recording it here, so the OR
            // number and date are mandatory — the same rule review() applies —
            // except for a promissory note, where no receipt has been issued
            // because no money arrived. Not unique, for the reason review()
            // gives: one receipt can cover a group of participants.
            'or_number' => [
                'nullable', 'string', 'max:32',
                Rule::requiredIf(fn () => $method?->isSettlement() ?? false),
            ],
            'or_date' => [
                Rule::requiredIf(fn () => $method?->isSettlement() ?? false),
                'nullable', 'date', 'before_or_equal:today',
            ],
            // Whoever actually took the money, when HRD is entering it on a
            // field office's behalf. Defaults to the officer doing the entry.
            'collecting_officer_id' => [
                'nullable', 'integer',
                Rule::exists('users', 'id')->where('is_active', true),
            ],
            'remarks' => ['nullable', 'string', 'max:1000'],
            // The 20% PRIME-HRM incentive. The posted amount is ignored when
            // this is set — the service computes what is owed, so the figure
            // cannot be steered from the browser.
            'prime_hrm_discount' => ['boolean'],
        ]);

        PaymentService::recordAtCounter($registration, $request->user(), $validated);

        return back()->with(
            'success',
            'Payment recorded and verified against '.$registration->user->name.'.'
        );
    }

    /**
     * One payment for several participants of one training, from the roster.
     *
     * The same fields as record(), entered once — an agency's LDDAP for ten
     * employees, or one OR issued to a delegation. Each participant still
     * gets their own payment; see PaymentService::recordForGroup().
     *
     * The ids are re-resolved under this training and the viewer's office
     * scope, so a Field Office cannot record against another office's
     * participant by adding an id to the post. Ids that do not resolve are
     * not reported by name, because naming them would confirm they exist.
     * The PRIME-HRM discount is not offered here: it is an entitlement per
     * participant, and a group is rarely uniform in it.
     */
    public function recordGroup(Request $request, Training $training): RedirectResponse
    {
        abort_unless($training->payment_required, 404);

        $method = PaymentMethod::tryFrom((string) $request->input('payment_method'));

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'payment_method' => ['required', PaymentMethod::rule($training->accepts_promissory)],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'reference_number' => ['nullable', 'string', 'max:64'],
            'or_number' => [
                'nullable', 'string', 'max:32',
                Rule::requiredIf(fn () => $method?->isSettlement() ?? false),
            ],
            'or_date' => [
                Rule::requiredIf(fn () => $method?->isSettlement() ?? false),
                'nullable', 'date', 'before_or_equal:today',
            ],
            'collecting_officer_id' => [
                'nullable', 'integer',
                Rule::exists('users', 'id')->where('is_active', true),
            ],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $officeId = $request->user()->scopedFieldOfficeId();

        $registrations = Registration::with(['training', 'payments', 'user'])
            ->where('training_id', $training->getKey())
            ->whereIn('id', $validated['ids'])
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->orderBy('registered_at')
            ->orderBy('id')
            ->get();

        $data = collect($validated)->except('ids')->all();
        $result = PaymentService::recordForGroup($registrations, $request->user(), $data);

        $recorded = count($result['recorded']);
        $message = $recorded === 0
            ? 'No payment was recorded.'
            : sprintf(
                'Recorded %d payment(s)%s.',
                $recorded,
                filled($validated['or_number'] ?? null) ? ' under OR '.$validated['or_number'] : '',
            );

        if ($result['skipped'] !== []) {
            $message .= ' Skipped: '.collect($result['skipped'])
                ->map(fn (string $reason, string $name) => "{$name} ({$reason})")
                ->implode('; ').'.';
        }

        return back()->with($recorded === 0 ? 'error' : 'success', $message);
    }

    /** Change an accepted fee back to unpaid or to a promissory note — see PaymentService::override(). */
    public function override(Request $request, Registration $registration): RedirectResponse
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        $registration = Registration::whereKey($registration->getKey())
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->firstOr(fn () => abort(404));

        $validated = $request->validate([
            'status' => ['required', Rule::in(['unpaid', 'promissory'])],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        PaymentService::override($registration, $validated['status'], $request->user(), $validated['reason']);

        return back()->with('success', "{$registration->user->name}'s payment status was changed.");
    }

    /**
     * Everything that has happened to one participant's fee, oldest first.
     *
     * OTRS showed this as a timeline beside each row, and the Field Office
     * used it to answer "who marked this paid, and when". The entries come
     * from the audit trail, which only the superadmin can open whole; this
     * reads the slice about one registration's payments, under the same
     * office scope as every other money endpoint.
     *
     * Payments entered before submissions were logged have no first entry,
     * so one is made up from the row itself rather than leaving the history
     * starting at "Marked as paid" with nothing before it.
     */
    public function history(Request $request, Registration $registration): JsonResponse
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        $registration = Registration::whereKey($registration->getKey())
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->firstOr(fn () => abort(404));

        $payments = $registration->payments()->orderBy('id')->get();

        $logs = ActivityLog::query()
            ->where('subject_type', (new Payment)->getMorphClass())
            ->whereIn('subject_id', $payments->modelKeys())
            ->where('action', 'like', 'payment.%')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $labels = [
            'payment.submitted' => 'Proof submitted',
            'payment.recorded' => 'Recorded at the counter',
            'payment.verified' => 'Marked as paid',
            'payment.rejected' => 'Returned to participant',
            'payment.resubmitted' => 'Corrected and resubmitted',
            'payment.voided' => 'Status changed, payment voided',
        ];

        $events = collect();

        foreach ($payments as $payment) {
            $paymentLogs = $logs->where('subject_id', $payment->getKey());

            if (! $paymentLogs->contains(fn (ActivityLog $log) => in_array($log->action, ['payment.submitted', 'payment.recorded'], true))) {
                $events->push([
                    'at' => $payment->created_at,
                    'label' => 'Payment entered',
                    'by' => null,
                    'detail' => sprintf('₱%s · %s', number_format((float) $payment->amount, 2), $payment->payment_method->label()),
                    'tone' => 'neutral',
                ]);
            }

            foreach ($paymentLogs as $log) {
                $properties = $log->properties ?? [];
                $isNote = $log->action === 'payment.verified' && ! $payment->payment_method->isSettlement();

                $events->push([
                    'at' => $log->created_at,
                    'label' => $isNote ? 'Promissory note accepted' : ($labels[$log->action] ?? $log->action),
                    'by' => $log->causer_name,
                    'detail' => match ($log->action) {
                        'payment.verified' => filled($properties['or_number'] ?? null)
                            ? 'OR '.$properties['or_number'].($payment->or_date ? ' · '.$payment->or_date->format('d M Y') : '')
                            : null,
                        'payment.rejected' => $properties['reason'] ?? null,
                        'payment.voided' => (filled($properties['or_number'] ?? null) ? 'OR '.$properties['or_number'].' · ' : '')
                            .($properties['reason'] ?? ''),
                        default => isset($properties['amount'])
                            ? sprintf('₱%s · %s', number_format((float) $properties['amount'], 2), $payment->payment_method->label())
                            : null,
                    },
                    'tone' => match ($log->action) {
                        'payment.verified' => 'success',
                        'payment.rejected', 'payment.voided' => 'danger',
                        default => 'neutral',
                    },
                ]);
            }
        }

        return response()->json([
            'name' => $registration->user->name,
            'events' => $events
                ->sortBy(fn (array $event) => $event['at']?->getTimestamp() ?? 0)
                ->values()
                ->map(fn (array $event) => [...$event, 'at' => $event['at']?->format('d M Y, g:i A')])
                ->all(),
        ]);
    }

    /**
     * Save the bank-deposit details participants are told to pay into.
     *
     * The one place these live is the settings row, so updating it is updating
     * every approval notification and payment prompt in one move.
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'account_name' => ['required', 'string', 'max:255'],
            'account_number' => ['required', 'string', 'max:64'],
            'instructions' => ['nullable', 'string', 'max:2000'],
        ]);

        $setting = PaymentSetting::current();

        $setting->forceFill([
            'bank_name' => $validated['bank_name'],
            'account_name' => $validated['account_name'],
            'account_number' => $validated['account_number'],
            'instructions' => $validated['instructions'] ?? null,
            'updated_by' => $request->user()->getKey(),
        ])->save();

        return back()->with('success', 'Bank deposit details updated.');
    }

    /**
     * The full account number goes only to the roles that actually disburse.
     * Everyone else gets the last four, which is enough to match a claim
     * against a bank advice without the whole number sitting on screen.
     */
    private function accountNumberFor(RefundRequest $refund, Request $request): ?string
    {
        return $request->user()->seesBankDetails()
            ? $refund->account_number
            : $refund->maskedAccountNumber();
    }

    /**
     * Move a refund one stage along, or decline it.
     *
     * The two are one endpoint because the screen presents them as one
     * decision, but they take different paths in the service: advancing is
     * forward-only and validated against the pipeline, declining needs a
     * reason and is reachable from anywhere.
     */
    public function reviewRefund(Request $request, RefundRequest $refundRequest): RedirectResponse
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        $refundRequest = RefundRequest::whereKey($refundRequest->getKey())
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'payment.user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->firstOr(fn () => abort(404));

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['advance', 'reject'])],
            // Required only when advancing: the screen sends the stage it
            // displayed, and RefundService checks it against the live one.
            'target' => [
                Rule::requiredIf(fn () => $request->input('decision') === 'advance'),
                Rule::enum(RefundStatus::class),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
            'rejection_reason' => [
                Rule::requiredIf(fn () => $request->input('decision') === 'reject'),
                'nullable', 'string', 'max:1000',
            ],
        ]);

        if ($validated['decision'] === 'advance') {
            $refund = RefundService::advance(
                $refundRequest,
                RefundStatus::from($validated['target']),
                $request->user(),
                $validated['notes'] ?? null,
            );

            return back()->with('success', "{$refund->request_code} moved to {$refund->status->label()}.");
        }

        RefundService::reject($refundRequest, $request->user(), $validated['rejection_reason']);

        return back()->with('success', 'Refund request declined.');
    }
}
