<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Employees request and withdraw their own leave. Off unless HR enables leave_requests_enabled. */
class MyLeaveController extends Controller
{
    public function index(Request $request, LeaveService $service)
    {
        $this->allow($request);
        $user = $request->user();

        return view('leaves.mine', [
            'leaves' => Leave::where('user_id', $user->id)->latest('start_date')->paginate(20),
            'typeChoices' => LeaveType::choices(),
            'typeLabels' => LeaveType::labels(),
            'balance' => $service->balance($user),
            'companies' => config('attendance.leave.companies'),
            'colleagues' => self::keyHolders($user),
        ]);
    }

    /** The office key holders (config attendance.leave.key_holders, matched on name), without the applicant. */
    public static function keyHolders(User $me)
    {
        return User::active()->where('id', '!=', $me->id)
            ->where(fn ($q) => collect(config('attendance.leave.key_holders'))->each(fn ($n) => $q->orWhere('name', 'like', '%'.$n.'%')))
            ->orderBy('name')->get(['id', 'name', 'employee_id']);
    }

    public function store(Request $request, LeaveService $service)
    {
        $this->allow($request);
        $mb = intdiv((int) config('attendance.leave.proof_max_kb'), 1024);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(LeaveType::choices()))],
            // Sick leave is often asked for afterwards; same look-back as corrections.
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->subDays((int) config('attendance.corrections.max_days_back'))->toDateString()],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:'.today()->addYear()->toDateString()],
            'note' => ['required', 'string', 'max:1000'],
            'company' => ['required', Rule::in(config('attendance.leave.companies'))],
            'key_holder_id' => ['nullable', 'integer', Rule::notIn([$request->user()->id]),
                Rule::in(self::keyHolders($request->user())->pluck('id')->all())],
            // Drawn on the signature pad; checked again (a real PNG, small) when it is saved.
            'signature' => ['required', 'string', 'starts_with:data:image/png;base64', 'max:'.(int) (LeaveService::SIGNATURE_MAX_BYTES * 1.4)],
            // Proof for the types the paper form marks "(attached document)", except sick leave (MC may follow: addProofs).
            // Emergency Leave for today (leaving early, R23): the document may follow, like the MC.
            'proofs' => [Rule::requiredIf(in_array($request->input('type'), array_diff(Leave::PROOF_TYPES, Leave::PROOF_LATER_TYPES), true)
                && ! ($request->input('type') === 'emergency' && $request->input('start_date') === today()->toDateString())),
                'array', 'max:'.Leave::MAX_PROOFS],
            'proofs.*' => $this->proofRules(),
        ], [
            'note.required' => 'Please give a reason.',
            'proofs.required' => 'This leave type needs a document: attach a photo or PDF.',
            'signature.required' => 'Please sign the form.',
            'company.required' => 'Please choose your company.',
            'key_holder_id.not_in' => 'The key holder must be someone else.',
            'key_holder_id.in' => 'Please choose one of the office key holders.',
        ] + $this->proofMessages($mb));

        $leave = $service->request($request->user(), $data, $request->file('proofs', []));
        $byEmail = \App\Models\LeaveApprovalToken::where('leave_id', $leave->id)->exists();

        return redirect()->route('leaves.mine')->with('status', $byEmail
            ? 'Leave requested. It was emailed for approval (HOD first, then management). You get an email when it is decided.'
            : 'Leave requested. HR will decide.');
    }

    /** "Add document" on My leave: e.g. the MC after sick leave was sent. HR and Super Admin see it on Leave records. */
    public function addProofs(Request $request, Leave $leave, LeaveService $service)
    {
        $this->allow($request);
        abort_unless((int) $leave->user_id === (int) $request->user()->id, 404);
        $request->validate([
            'proofs' => ['required', 'array', 'max:'.Leave::MAX_PROOFS],
            'proofs.*' => $this->proofRules(),
        ], ['proofs.required' => 'Choose a photo or PDF to add.'] + $this->proofMessages(intdiv((int) config('attendance.leave.proof_max_kb'), 1024)));

        $service->addProofs($leave, $request->user(), $request->file('proofs'));

        return redirect()->route('leaves.mine')->with('status', 'Document added. HR can see it now.');
    }

    /** mimes checks the content (not the name); mimetypes too. */
    private function proofRules(): array
    {
        return ['required', 'file', 'max:'.(int) config('attendance.leave.proof_max_kb'),
            'mimes:jpg,jpeg,png,pdf', 'mimetypes:image/jpeg,image/png,application/pdf'];
    }

    private function proofMessages(int $mb): array
    {
        return [
            'proofs.max' => 'Attach at most '.Leave::MAX_PROOFS.' files.',
            'proofs.*.max' => 'Each file must be '.$mb.' MB or smaller.',
            'proofs.*.mimes' => 'Only JPG, PNG or PDF files are allowed.',
            'proofs.*.mimetypes' => 'Only JPG, PNG or PDF files are allowed.',
            'proofs.*.uploaded' => 'A file could not be uploaded (too large?). Each file must be '.$mb.' MB or smaller.',
        ];
    }

    /** Live check while the form is filled in: working days, notice, balance, key holder away. Same rules as store(); never blocks. */
    public function preview(Request $request, LeaveService $service)
    {
        $this->allow($request);
        $f = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:'.today()->addYear()->toDateString()],
            'type' => ['nullable', 'string', 'max:50'],
            'key_holder_id' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $days = $service->workingDays($user, $f['start_date'], $f['end_date']);
        $draft = new Leave(['type' => $f['type'] ?? null, 'start_date' => $f['start_date']]);
        $box = $service->balance($user, (int) substr($f['start_date'], 0, 4));
        $balance = $box['balance'];
        $holder = ! empty($f['key_holder_id']) ? User::active()->find($f['key_holder_id']) : null;

        return response()->json([
            'days' => $days,
            'short_notice' => $draft->shortNotice(),
            'over_balance' => in_array($draft->type, Leave::ANNUAL_TYPES, true) && $balance !== null && $days > $balance,
            'balance' => $balance,
            'not_eligible' => $draft->type === 'annual' && ! $box['eligible'],
            // Only "away or not": the colleague's leave type and reason stay private.
            'key_holder_away' => $holder && Leave::where('user_id', $holder->id)->whereIn('status', ['pending', 'approved'])
                ->whereDate('start_date', '<=', $f['end_date'])->whereDate('end_date', '>=', $f['start_date'])->exists()
                ? $holder->name : null,
        ]);
    }

    public function cancel(Request $request, Leave $leave, LeaveService $service)
    {
        $this->allow($request);
        abort_unless((int) $leave->user_id === (int) $request->user()->id, 404);

        $service->cancelOwn($leave, $request->user());

        return redirect()->route('leaves.mine')->with('status', 'Request withdrawn.');
    }

    private function allow(Request $request): void
    {
        abort_unless(Setting::get('leave_requests_enabled'), 404);
        abort_unless($request->user()->can('use-attendance'), 403);
    }
}
