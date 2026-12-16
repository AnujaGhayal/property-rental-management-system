<?php

namespace App\Filament\Support;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Models\ApprovalRequest;
use App\Services\ApprovalService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/** "Review & decide" / staff "Intervene" actions for any record that has approvals(). Decisions by parties always go through the OTP page. */
class ApprovalActions
{
    public static function pending(Model $record, ?int $approverId = null): ?ApprovalRequest
    {
        return $record->approvals()->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())
            ->when($approverId, fn ($q) => $q->where('approver_id', $approverId))->latest('id')->first();
    }

    public static function review(): Action
    {
        return Action::make('review')->label('Review & decide')->icon('heroicon-o-check-badge')->color('primary')
            ->visible(fn (Model $record) => (bool) static::pending($record, auth()->id()))
            ->url(fn (Model $record) => ($a = static::pending($record, auth()->id())) ? route('approvals.show', $a) : null)
            ->tooltip('Opens the secure approval page (you will confirm with a one-time code).');
    }

    public static function intervene(): Action
    {
        return Action::make('intervene')->label('Intervene')->icon('heroicon-o-hand-raised')->color('danger')
            ->visible(function (Model $record) {
                if (! Viewer::can('approvals.intervene')) return false;
                $a = static::pending($record);
                return $a && $a->type !== ApprovalType::AgreementSigning && $a->approver_id !== auth()->id();
            })
            ->modalHeading('Intervene on behalf of the approver')
            ->modalDescription('You are deciding in place of the named approver. The reason is stored in the audit log.')
            ->schema([
                Select::make('decision')->label('Decision')->required()->options(['approved' => 'Approve', 'rejected' => 'Reject', 'info_requested' => 'Request more information'])->live(),
                Textarea::make('comment')->label('Comment to the parties')->rows(3)->maxLength(2000)->minLength(5)
                    ->required(fn (Get $get) => in_array($get('decision'), ['rejected', 'info_requested'], true)),
                Textarea::make('reason')->label('Reason for intervening')->required()->minLength(5)->maxLength(2000)->rows(3),
            ])
            ->action(function (Model $record, array $data) {
                $a = static::pending($record);
                if (! $a) return Service::run(fn () => throw \Illuminate\Validation\ValidationException::withMessages(['approval' => 'No pending approval found.']));
                return Service::run(fn () => app(ApprovalService::class)->decide($a, auth()->user(), $data['decision'], $data['comment'] ?? null, null, [], $data['reason']), 'Decision recorded');
            });
    }
}
