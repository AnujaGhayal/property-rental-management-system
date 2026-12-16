<?php

namespace App\Services;

use App\Enums\AgreementStatus;
use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\ApprovalRequest;
use App\Models\Rental;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AgreementService
{
    public const DEFAULT_BODY = <<<'HTML'
<h2 style="text-align:center">TENANCY AGREEMENT</h2>
<p style="text-align:center">Reference {{reference}} · Version {{version}} · Dated {{date}}</p>
<p><strong>Landlord:</strong> {{landlord_name}}<br><strong>Tenant:</strong> {{tenant_name}}</p>
<p><strong>Premises:</strong> {{unit}} ({{property_name}}, {{property_address}})</p>
<h3>1. Term</h3><p>The tenancy runs from <strong>{{start_date}}</strong> to <strong>{{end_date}}</strong> ({{duration}}).</p>
<h3>2. Rent</h3><p>Annual rent: <strong>{{annual_rent}}</strong>. Contract total for the term: <strong>{{contract_total}}</strong>.</p>
<h3>3. Payment schedule</h3>{{instalment_table}}
<h3>4. Security deposit</h3><p>The tenant shall provide a refundable security deposit of <strong>{{security_deposit}}</strong>.</p>
<h3>5. Occupants</h3>{{occupants}}
{{amendment_summary}}
<h3>6. General</h3><p>The tenant shall use the premises for lawful residential purposes, maintain them in good condition and not sublet without the landlord's written consent. This agreement is governed by the laws applicable in the Emirate where the property is located.</p>
<p style="font-size:12px;color:#6b7280">Signature acknowledgement: each party records agreement by confirming with a one-time code and typing their full name. This is a recorded acknowledgement inside this system and is not a certified/qualified electronic signature.</p>
HTML;

    public function __construct(private NotificationService $notifier, private ApprovalService $approvals) {}

    /** Build a new agreement version (draft). Never modifies an existing one. */
    public function generate(Rental $rental, string $kind = 'original', ?Agreement $parent = null, array $extraTerms = [], ?string $amendmentSummary = null, ?User $by = null): Agreement
    {
        $rental->loadMissing(['unit.building', 'property', 'landlord', 'tenant', 'occupants']);
        $instalments = $rental->instalments()->where('status', '!=', 'cancelled')->get();
        $terms = array_merge([
            'landlord' => ['id' => $rental->landlord_id, 'name' => $rental->landlord->name],
            'tenant' => ['id' => $rental->tenant_id, 'name' => $rental->tenant->name],
            'property' => $rental->property->name, 'unit' => $rental->unit->full_label,
            'start_date' => $rental->start_date->toDateString(), 'end_date' => $rental->end_date->toDateString(),
            'duration_months' => $rental->duration_months, 'annual_rent' => (string) $rental->annual_rent, 'security_deposit' => (string) $rental->security_deposit,
            'currency' => app(SettingsService::class)->currency(), 'instalment_count' => $instalments->count(),
            'instalments' => $instalments->map(fn ($i) => ['sequence' => $i->sequence, 'due_date' => $i->due_date->toDateString(), 'amount' => (string) $i->amount])->all(),
            'occupants' => $rental->occupants->whereNull('moved_out_on')->map(fn ($o) => ['name' => $o->full_name, 'relationship' => $o->relationship])->values()->all(),
        ], $extraTerms);

        return DB::transaction(function () use ($rental, $kind, $parent, $terms, $amendmentSummary, $by) {
            $version = (int) Agreement::withTrashed()->where('rental_id', $rental->id)->max('version') + 1;
            $template = AgreementTemplate::where('type', $kind === 'amendment' ? 'amendment' : 'standard')->where('is_default', true)->first()
                ?? AgreementTemplate::where('is_default', true)->first();
            $agreement = Agreement::create([
                'rental_id' => $rental->id, 'parent_agreement_id' => $parent?->id, 'template_id' => $template?->id,
                'reference' => 'TMP-'.uniqid(), 'kind' => $kind, 'version' => $version, 'status' => AgreementStatus::Draft,
                'title' => match ($kind) { 'renewal' => 'Renewal Tenancy Agreement', 'amendment' => 'Amendment to Tenancy Agreement', default => 'Tenancy Agreement' }.' — '.$rental->unit->full_label,
                'body' => '', 'terms' => $terms, 'start_date' => $rental->start_date, 'end_date' => $rental->end_date, 'created_by' => $by?->id ?? auth()->id(),
            ]);
            $agreement->reference = sprintf('AGR-%s-%06d', now()->format('Y'), $agreement->id);
            $agreement->body = $this->render($template?->body ?? self::DEFAULT_BODY, $agreement, $rental, $amendmentSummary);
            $agreement->save();
            return $agreement;
        });
    }

    private function render(string $tpl, Agreement $a, Rental $rental, ?string $amendmentSummary): string
    {
        $t = $a->terms;
        $cur = $t['currency'];
        $table = '<table style="width:100%;border-collapse:collapse" border="1" cellpadding="6"><tr><th>#</th><th>Due date</th><th>Amount</th></tr>'
            .collect($t['instalments'])->map(fn ($i) => '<tr><td>'.e($i['sequence']).'</td><td>'.e(\Carbon\Carbon::parse($i['due_date'])->format('d M Y')).'</td><td>'.e(Money::format($i['amount'], $cur)).'</td></tr>')->implode('')
            .'</table>';
        $occ = $t['occupants'] ? '<ul>'.collect($t['occupants'])->map(fn ($o) => '<li>'.e($o['name']).' ('.e($o['relationship']).')</li>')->implode('').'</ul>' : '<p>Tenant only.</p>';
        $contract = Money::format(Money::fromCents(collect($t['instalments'])->sum(fn ($i) => Money::toCents($i['amount']))), $cur);
        $map = [
            'reference' => e($a->reference), 'version' => (string) $a->version, 'date' => now()->format('d M Y'),
            'landlord_name' => e($t['landlord']['name']), 'tenant_name' => e($t['tenant']['name']), 'unit' => e($t['unit']), 'property_name' => e($t['property']),
            'property_address' => e($rental->property->address_line.', '.$rental->property->city), 'start_date' => e(\Carbon\Carbon::parse($t['start_date'])->format('d M Y')),
            'end_date' => e(\Carbon\Carbon::parse($t['end_date'])->format('d M Y')), 'duration' => e($t['duration_months'].' months'),
            'annual_rent' => e(Money::format($t['annual_rent'], $cur)), 'contract_total' => e($contract), 'security_deposit' => e(Money::format($t['security_deposit'], $cur)),
            'instalment_table' => $table, 'occupants' => $occ,
            'amendment_summary' => $amendmentSummary ? '<h3>Amendment</h3><p>'.e($amendmentSummary).'</p>' : '',
        ];
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => $map[$m[1]] ?? '', $tpl);
    }

    /** Open the agreement for signature and ask both parties (each via the secure approval flow). */
    public function requestSignatures(Agreement $agreement, ?User $by = null): void
    {
        if (in_array($agreement->status, [AgreementStatus::Signed, AgreementStatus::Superseded, AgreementStatus::Void], true)) {
            throw ValidationException::withMessages(['agreement' => 'This agreement is not open for signature.']);
        }
        if ($agreement->status === AgreementStatus::Draft) $agreement->update(['status' => AgreementStatus::PendingSignatures]);
        $rental = $agreement->rental;
        foreach ([['tenant', $rental->tenant, $agreement->tenant_signed_at], ['landlord', $rental->landlord, $agreement->landlord_signed_at]] as [$role, $user, $signedAt]) {
            if ($signedAt) continue;
            $pending = $agreement->approvals()->where('approver_id', $user->id)->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->exists();
            if ($pending) continue;
            $this->approvals->request(ApprovalType::AgreementSigning, $agreement, $user, $by, "Please review and sign {$agreement->title} (ref {$agreement->reference}).");
        }
    }

    public function applySigningDecision(Agreement $agreement, ApprovalRequest $approval, string $decision, ?string $comment, User $actor, array $extra): void
    {
        $other = $actor->id === $agreement->rental->tenant_id ? $agreement->rental->landlord : $agreement->rental->tenant;
        if ($decision === 'approved') {
            $this->sign($agreement, $actor, (string) ($extra['signature_name'] ?? ''));
        } elseif ($decision === 'rejected') {
            if (! $agreement->isLocked()) $agreement->update(['status' => AgreementStatus::Void]);
            $this->notifier->notify($other, 'agreement_declined', 'Agreement not signed', "{$actor->name} declined to sign {$agreement->reference}: {$comment}");
            Audit::log('agreement.declined', $agreement, null, ['by' => $actor->id], $comment, $actor);
        } else {
            $this->notifier->notify($other, 'agreement_info_requested', 'Change requested on agreement', "{$actor->name} requested clarification on {$agreement->reference}: {$comment}");
        }
    }

    /** Record a party's signature acknowledgement. The first signature locks the document and fixes its content hash. */
    public function sign(Agreement $agreement, User $signer, string $typedName): Agreement
    {
        $typedName = trim($typedName);
        if (mb_strlen($typedName) < 3) throw ValidationException::withMessages(['signature_name' => 'Type your full name to sign.']);

        return DB::transaction(function () use ($agreement, $signer, $typedName) {
            $agreement = Agreement::whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            $rental = $agreement->rental;
            if ($agreement->status !== AgreementStatus::PendingSignatures) throw ValidationException::withMessages(['agreement' => 'This agreement is not open for signature.']);

            $party = match ($signer->id) { $rental->tenant_id => 'tenant', $rental->landlord_id => 'landlord', default => throw new \Illuminate\Auth\Access\AuthorizationException('You are not a party to this agreement.') };
            if ($agreement->{$party.'_signed_at'}) throw ValidationException::withMessages(['agreement' => 'You have already signed this agreement.']);
            if (strcasecmp($typedName, $signer->name) !== 0) throw ValidationException::withMessages(['signature_name' => 'The typed name must match your registered name ('.$signer->name.').']);

            $hash = hash('sha256', $agreement->body.json_encode($agreement->terms));
            if ($agreement->content_hash && $agreement->content_hash !== $hash) throw new \DomainException('Agreement content changed after signing began.');

            $agreement->forceFill([
                $party.'_signed_at' => now(), $party.'_signed_ip' => request()->ip(), $party.'_signature_name' => $typedName,
                'content_hash' => $hash, 'locked_at' => $agreement->locked_at ?? now(),
            ]);
            if ($agreement->tenant_signed_at && $agreement->landlord_signed_at) $agreement->status = AgreementStatus::Signed;
            $agreement->save();
            Audit::log('agreement.signed', $agreement, null, ['party' => $party, 'hash' => $hash], null, $signer);

            $counter = $party === 'tenant' ? $rental->landlord : $rental->tenant;
            if ($agreement->status === AgreementStatus::Signed) {
                foreach ([$rental->tenant, $rental->landlord] as $u) {
                    $this->notifier->notify($u, 'agreement_signed', 'Agreement fully signed', "{$agreement->title} ({$agreement->reference}) is now signed by both parties.");
                }
                app(RentalLifecycleService::class)->onAgreementSigned($agreement);
            } else {
                $this->notifier->notify($counter, 'agreement_partially_signed', 'Agreement signed by '.$signer->name, "{$signer->name} has signed {$agreement->reference}. Your signature is still required.");
            }
            return $agreement;
        });
    }
}
