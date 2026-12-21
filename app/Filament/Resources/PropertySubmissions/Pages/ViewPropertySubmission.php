<?php

namespace App\Filament\Resources\PropertySubmissions\Pages;

use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use App\Filament\Support\ApprovalActions;
use Filament\Resources\Pages\ViewRecord;

class ViewPropertySubmission extends ViewRecord
{
    protected static string $resource = PropertySubmissionResource::class;
    public function getSubheading(): ?string
    {
        $r = $this->getRecord();
        $t = 'Status: '.$r->status->getLabel();
        if ($r->decided_at) $t .= ' on '.$r->decided_at->format('d M Y H:i').($r->decider ? ' by '.$r->decider->name : '');
        if ($r->decision_notes) $t .= ' — message: “'.$r->decision_notes.'”';
        return $t;
    }

    protected function getHeaderActions(): array { return [
            \Filament\Actions\Action::make('resendInvite')->label('Resend invitation to owner')->icon('heroicon-o-envelope')->requiresConfirmation()
                ->visible(fn () => auth()->id() === $this->getRecord()->tenant_id && ! $this->getRecord()->landlord_id && $this->getRecord()->status === \App\Enums\RequestStatus::Submitted)
                ->action(function () {
                    $ok = app(\App\Services\PropertySubmissionService::class)->resendInvite($this->getRecord(), auth()->user());
                    \Filament\Notifications\Notification::make()->title($ok ? 'Invitation sent' : 'Could not send the email, try again later')->{$ok ? 'success' : 'danger'}()->send();
                }),
            ApprovalActions::review(), ApprovalActions::adminPropertyReview(), ApprovalActions::intervene()]; }
}
