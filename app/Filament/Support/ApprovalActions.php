<?php

namespace App\Filament\Support;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\RequestStatus;
use App\Models\ApprovalRequest;
use App\Models\PropertySubmission;
use App\Services\ApprovalService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/** "Review & decide" / staff "Intervene" actions for any record that has approvals(). Decisions by parties always go through the OTP page. */
class ApprovalActions
{
    public static function needsAdminPropertyReview(PropertySubmission $submission): bool
    {
        if (! auth()->user()?->isStaff() || $submission->status !== RequestStatus::Submitted
            || ! $submission->attachments()->where('collection', 'title_deed')->exists()) return false;

        $landlordAccepted = $submission->approvals()->where('type', ApprovalType::PropertySubmission->value)
            ->where('approver_id', $submission->landlord_id)->where('status', ApprovalStatus::Approved->value)->exists();
        if (! $landlordAccepted) return false;

        return ! $submission->approvals()->where('type', ApprovalType::PropertySubmission->value)
            ->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())
            ->whereHas('approver', fn ($q) => $q->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['admin', 'superadmin'])))->exists();
    }

    public static function canStartAdminPropertyReview(Model $record): bool
    {
        if ($record instanceof PropertySubmission) return static::needsAdminPropertyReview($record);
        if (! $record instanceof ApprovalRequest || $record->type !== ApprovalType::PropertySubmission
            || ! $record->subject instanceof PropertySubmission || $record->status !== ApprovalStatus::Approved
            || (int) $record->approver_id !== (int) $record->subject->landlord_id) return false;

        return static::needsAdminPropertyReview($record->subject);
    }

    public static function adminPropertyReview(): Action
    {
        return Action::make('adminPropertyReview')->label('Review & decide')->icon('heroicon-o-check-badge')->color('primary')
            ->visible(fn (Model $record) => static::canStartAdminPropertyReview($record))
            ->action(function (Model $record) {
                $actor = auth()->user();
                $submission = $record instanceof PropertySubmission ? $record : ($record instanceof ApprovalRequest ? $record->subject : null);
                abort_unless($actor && $submission instanceof PropertySubmission && static::canStartAdminPropertyReview($record), 403);
                $approval = app(ApprovalService::class)->request(
                    ApprovalType::PropertySubmission,
                    $submission,
                    $actor,
                    $submission->tenant,
                    "{$actor->name} is reviewing the title deed for {$submission->name}.",
                    false,
                );

                return redirect()->route('approvals.show', $approval);
            });
    }

    public static function canReviewAdminProperty(ApprovalRequest $approval): bool
    {
        return auth()->user()?->isStaff()
            && $approval->type === ApprovalType::PropertySubmission
            && $approval->subject instanceof PropertySubmission
            && $approval->subject->attachments()->where('collection', 'title_deed')->exists()
            && $approval->approver?->isStaff()
            && $approval->isPending();
    }

    public static function pending(Model $record, ?int $approverId = null): ?ApprovalRequest
    {
        return $record->approvals()->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())
            ->when($approverId, fn ($q) => $q->where('approver_id', $approverId))->latest('id')->first();
    }

    public static function review(): Action
    {
        return Action::make('review')->label('Review & decide')->icon('heroicon-o-check-badge')->color('primary')
            ->visible(function (Model $record) {
                $pending = static::pending($record, auth()->id()) ?? ($record instanceof PropertySubmission ? static::pending($record) : null);
                return $pending && ($pending->approver_id === auth()->id() || static::canReviewAdminProperty($pending));
            })
            ->url(fn (Model $record) => ($a = static::pending($record, auth()->id()) ?? ($record instanceof PropertySubmission ? static::pending($record) : null)) ? route('approvals.show', $a) : null)
            ->tooltip('Opens the secure approval page (you will confirm with a one-time code).');
    }

    public static function intervene(): Action
    {
        return Action::make('intervene')->label('Intervene')->icon('heroicon-o-hand-raised')->color('danger')
            ->visible(function (Model $record) {
                $a = static::pending($record);
                return $a && $a->type !== ApprovalType::AgreementSigning && $a->approver_id !== auth()->id()
                    && Viewer::can('approvals.intervene') && ! static::canReviewAdminProperty($a);
            })
            ->modalHeading('Intervene on behalf of the approver')
            ->modalDescription('You are deciding in place of the named approver. The reason is stored in the audit log.')
            ->schema([
                Select::make('decision')->label('Decision')->required()->options(['approved' => 'Accept', 'rejected' => 'Decline'])->live(),
                Textarea::make('comment')->label('Comment to the parties')->rows(3)->maxLength(2000)->minLength(5)
                    ->required(fn (Get $get) => $get('decision') === 'rejected'),
                Textarea::make('reason')->label('Reason for intervening')->required()->minLength(5)->maxLength(2000)->rows(3),
            ])
            ->action(function (Model $record, array $data) {
                $a = static::pending($record);
                if (! $a) return Service::run(fn () => throw \Illuminate\Validation\ValidationException::withMessages(['approval' => 'No pending approval found.']));
                return Service::run(fn () => app(ApprovalService::class)->decide($a, auth()->user(), $data['decision'], $data['comment'] ?? null, null, [], $data['reason']), 'Decision recorded');
            });
    }
}
