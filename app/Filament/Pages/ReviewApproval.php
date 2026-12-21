<?php

namespace App\Filament\Pages;

use App\Enums\ApprovalType;
use App\Http\Controllers\ApprovalController;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;

class ReviewApproval extends Page
{
    protected static ?string $slug = 'approvals/review';
    protected static ?string $title = 'Review approval';
    protected string $view = 'filament.pages.review-approval';

    public ?ApprovalRequest $approval = null;
    public array $lines = [];
    public bool $isApprover = false;
    public bool $otpRequired = false;
    public ?array $landlords = null;
    public bool $canIntervene = false;
    public bool $pending = false;

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getTitle(): string
    {
        if ($this->approval?->type === ApprovalType::AgreementSigning
            && $this->approval->subject instanceof \App\Models\Agreement
            && $this->approval->subject->tenant_signed_at
            && $this->approval->subject->landlord_signed_at) {
            return 'Agreement fully signed';
        }

        return 'Review approval';
    }

    public function mount(): void
    {
        $approval = ApprovalRequest::findOrFail(request()->query('approval'));
        Gate::authorize('view', $approval);

        $user = auth()->user();
        $approval->load('subject', 'approver', 'requester', 'decider', 'notifications');
        $this->approval = $approval;
        $this->lines = app(ApprovalController::class)->lines($approval);
        $this->isApprover = $user->id === $approval->approver_id;
        $this->otpRequired = app(ApprovalService::class)->otpRequired();
        $this->landlords = ($approval->subject instanceof \App\Models\PropertySubmission && ! $approval->subject->landlord_id)
            ? User::role('landlord')->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all()
            : null;
        $this->canIntervene = $user->id !== $approval->approver_id
            && $approval->type !== ApprovalType::AgreementSigning
            && ! ($approval->type === ApprovalType::PropertySubmission && $approval->approver?->holdsRole(\App\Enums\Role::Landlord))
            && ($user->isSuperadmin() || ($user->isAdmin() && $user->can('approvals.intervene'))
                || ($user->isStaff() && $approval->type === ApprovalType::PropertySubmission
                    && $approval->subject instanceof \App\Models\PropertySubmission
                    && $approval->subject->attachments()->where('collection', 'title_deed')->exists()
                    && $approval->approver?->isStaff()));
        $this->pending = $approval->isPending();
    }
}
