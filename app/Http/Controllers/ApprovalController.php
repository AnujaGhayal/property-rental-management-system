<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalType;
use App\Models\ApprovalRequest;
use App\Services\ApprovalService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovalController extends Controller
{
    public function __construct(private ApprovalService $service) {}

    public function byToken(string $token)
    {
        $approval = $this->service->findByToken($token) ?? abort(404);
        return redirect()->route('approvals.show', $approval);
    }

    public function show(ApprovalRequest $approval)
    {
        Gate::authorize('view', $approval);
        $user = auth()->user();
        $approval->load('subject', 'approver', 'requester', 'decider', 'notifications');
        return view('approvals.show', [
            'approval' => $approval, 'lines' => $this->lines($approval),
            'isApprover' => $user->id === $approval->approver_id,
            'otpRequired' => $this->service->otpRequired(),
            'landlords' => ($approval->subject instanceof \App\Models\PropertySubmission && ! $approval->subject->landlord_id) ? \App\Models\User::role('landlord')->where('status', 'active')->orderBy('name')->pluck('name', 'id') : null,
            'canIntervene' => $user->id !== $approval->approver_id && $approval->type !== ApprovalType::AgreementSigning && ($user->isSuperadmin() || ($user->isAdmin() && $user->can('approvals.intervene'))),
            'pending' => $approval->isPending(),
        ]);
    }

    public function sendCode(ApprovalRequest $approval)
    {
        Gate::authorize('decide', $approval);
        $this->service->sendChallenge($approval, auth()->user());
        return back()->with('status', 'A one-time code was sent to your registered contact.');
    }

    public function decide(Request $request, ApprovalRequest $approval)
    {
        Gate::authorize('view', $approval);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected,info_requested'], 'comment' => ['nullable', 'string', 'max:2000'],
            'code' => ['nullable', 'digits:6'], 'signature_name' => ['nullable', 'string', 'max:160'], 'intervention_reason' => ['nullable', 'string', 'max:2000'], 'landlord_id' => ['nullable', 'integer'],
        ], ['decision.required' => 'Choose a decision.', 'code.digits' => 'The code must be 6 digits.']);

        try {
            $this->service->decide($approval, $request->user(), $data['decision'], $data['comment'] ?? null, $data['code'] ?? null,
                ['signature_name' => $data['signature_name'] ?? null, 'landlord_id' => $data['landlord_id'] ?? null], $data['intervention_reason'] ?? null);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }
        return redirect()->route('approvals.show', $approval)->with('status', 'Your decision has been recorded.');
    }

    public function resend(ApprovalRequest $approval)
    {
        Gate::authorize('resend', $approval);
        $this->service->resend($approval, auth()->user());
        return back()->with('status', 'The approval request was re-sent to '.$approval->approver->name.'.');
    }

    /** Human-readable facts about the thing being approved. */
    private function lines(ApprovalRequest $a): array
    {
        $s = $a->subject;
        $d = fn ($v) => $v?->format('d M Y');
        return match (true) {
            $s instanceof \App\Models\LandlordDetail => ['Landlord' => $s->user->name, 'Ownership' => ucfirst($s->ownership_type), 'Company' => $s->company_name ?: '—', 'Trade licence' => $s->trade_license_number ?: '—', 'ID number' => $s->user->profile?->id_number ?: '—'],
            $s instanceof \App\Models\Property => ['Property' => $s->name, 'Type' => $s->type->getLabel(), 'Address' => $s->address_line.', '.$s->city, 'Owner' => $s->owner->name, 'Units' => $s->units()->count()],
            $s instanceof \App\Models\RentalApplication => ['Unit' => $s->unit->full_label, 'Applicant' => $s->tenant->name, 'Start date' => $d($s->desired_start_date), 'Duration' => $s->duration_months.' months (ends '.$s->desired_start_date->copy()->addMonthsNoOverflow((int) $s->duration_months)->subDay()->format('d M Y').')', 'Payment plan' => \App\Services\InstalmentCalculator::planLabel((int) $s->instalment_count, (int) $s->duration_months),
                'Annual rent' => Money::format($s->unit->annual_rent), 'Occupants' => $s->occupants_count, 'Monthly income' => $s->monthly_income ? Money::format($s->monthly_income) : '—', 'Message' => $s->message ?: '—', 'Tenant reply' => $s->info_response ?: null],
            $s instanceof \App\Models\RenewalRequest => ['Unit' => $s->rental->unit->full_label, 'Tenant' => $s->tenant->name, 'Current term ends' => $d($s->rental->end_date), 'Proposed start' => $d($s->proposed_start_date), 'Proposed end' => $d($s->proposed_end_date),
                'Proposed annual rent' => Money::format($s->proposed_annual_rent), 'Current annual rent' => Money::format($s->rental->annual_rent), 'Proposed deposit' => Money::format($s->proposed_security_deposit), 'Payment plan' => \App\Services\InstalmentCalculator::planLabel((int) $s->proposed_instalment_count, (int) $s->duration_months), 'Message' => $s->message ?: '—'],
            $s instanceof \App\Models\MidTermRequest => ['Unit' => $s->rental->unit->full_label, 'Tenant' => $s->tenant->name, 'Request' => $s->type->getLabel(), 'Effective date' => $d($s->effective_date), 'Details' => $s->details],
            $s instanceof \App\Models\PropertySubmission => ['Submitted by' => $s->tenant->name, 'Landlord (owner)' => $s->landlord?->name ?? ($s->landlord_name.' — not registered'), 'Relationship' => $s->relationship, 'Property' => $s->name, 'Type' => $s->type->getLabel(), 'Address' => $s->address_line.', '.$s->city,
                'Unit' => $s->unit_number.' · '.$s->bedrooms.' bed / '.$s->bathrooms.' bath', 'Annual rent' => Money::format($s->annual_rent), 'Deposit' => Money::format($s->security_deposit), 'Message' => $s->message ?: '—'],
            $s instanceof \App\Models\Agreement => ['Agreement' => $s->title, 'Reference' => $s->reference, 'Version' => $s->version, 'Term' => $d($s->start_date).' – '.$d($s->end_date), 'Tenant signed' => $s->tenant_signed_at?->format('d M Y H:i') ?? 'Not yet', 'Landlord signed' => $s->landlord_signed_at?->format('d M Y H:i') ?? 'Not yet'],
            default => [],
        };
    }
}
