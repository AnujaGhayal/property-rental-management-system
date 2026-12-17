<?php

namespace App\Filament\Support;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\VerificationStatus;
use App\Models\ApprovalRequest;
use App\Models\LandlordDetail;
use App\Models\Property;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\VerificationService;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Staff verification actions (approve / reject / request info) for landlord profiles and properties.
 *
 *  - If the acting admin holds a pending approval request of their own, the decision must be taken on the secure
 *    approval page (one-time code step-up) — the action only links there.
 *  - Otherwise, if another approver still has a pending request, staff intervene through ApprovalService::decide() with a reason.
 *  - Otherwise (no approval request exists) the decision is applied through VerificationService and written to the audit log with a reason.
 */
final class DecisionActions
{
    /** @return array<int, Action> */
    public static function landlord(): array
    {
        return self::build(
            'landlords.verify',
            ApprovalType::LandlordVerification,
            fn (Model $record) => $record->landlordDetail,
            fn (LandlordDetail $d) => in_array($d->verification_status, [VerificationStatus::Pending, VerificationStatus::InfoRequested, VerificationStatus::Rejected], true),
            fn (LandlordDetail $d, string $decision, ?string $comment, User $actor) => app(VerificationService::class)->applyLandlordDecision($d, $decision, $comment, $actor),
            'landlord verification',
            fn (Model $record, $actor) => $record->holdsRole(\App\Enums\Role::Landlord) && ! $record->is($actor) && app(\App\Policies\UserPolicy::class)->manages($actor, $record), // nobody verifies their own landlord profile
        );
    }

    /** @return array<int, Action> */
    public static function property(): array
    {
        return self::build(
            'properties.verify',
            ApprovalType::PropertyVerification,
            fn (Model $record) => $record,
            fn (Property $p) => $p->status === PropertyStatus::PendingVerification,
            fn (Property $p, string $decision, ?string $comment, User $actor) => app(VerificationService::class)->applyPropertyDecision($p, $decision, $comment, $actor),
            'property verification',
            fn (Model $record, $actor) => $actor->can('verify', $record),
        );
    }

    public static function pendingFor(Model $subject, ApprovalType $type, ?User $approver = null): ?ApprovalRequest
    {
        return ApprovalRequest::query()
            ->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where('type', $type->value)->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())
            ->when($approver, fn ($q) => $q->where('approver_id', $approver->id))
            ->latest('id')->first();
    }

    private static function build(string $permission, ApprovalType $type, \Closure $subjectOf, \Closure $decidable, \Closure $apply, string $noun, \Closure $authorised): array
    {
        $visible = function (Model $record) use ($permission, $subjectOf, $decidable, $authorised, $type): bool {
            $actor = auth()->user();
            $subject = $subjectOf($record);

            return $actor && $subject && ToolsKit::can($permission, $actor) && $authorised($record, $actor)
                && $decidable($subject) && ! self::pendingFor($subject, $type, $actor);
        };

        $make = function (string $name, string $label, string $decision, string $color, string $icon) use ($visible, $subjectOf, $type, $apply, $noun, $permission): Action {
            $needsComment = $decision !== 'approved';

            return Action::make($name)->label($label)->color($color)->icon($icon)
                ->visible($visible)
                ->modalHeading($label)
                ->modalDescription('Your decision is recorded in the audit log and the user is notified.')
                ->schema([
                    Textarea::make('comment')->label($needsComment ? 'Comment to the '.($noun === 'landlord verification' ? 'landlord' : 'owner').' (required)' : 'Comment (optional)')
                        ->required($needsComment)->minLength($needsComment ? 5 : null)->maxLength(2000)->rows(3),
                    Textarea::make('reason')->label('Reason for acting on behalf of the workflow (audit log)')
                        ->required()->minLength(5)->maxLength(1000)->rows(2)
                        ->helperText('Required: staff decisions are always recorded with a reason.'),
                ])
                ->requiresConfirmation()
                ->action(function (Model $record, array $data) use ($subjectOf, $type, $apply, $decision, $permission, $noun): void {
                    $actor = auth()->user();
                    $subject = $subjectOf($record);
                    if (! $actor || ! $subject || ! ToolsKit::can($permission, $actor)) {
                        Notification::make()->danger()->title('You are not allowed to do this.')->send();

                        return;
                    }
                    try {
                        $comment = filled($data['comment'] ?? null) ? trim($data['comment']) : null;
                        if ($decision !== 'approved' && mb_strlen((string) $comment) < 5) {
                            throw ValidationException::withMessages(['comment' => 'Please explain your decision (at least 5 characters).']);
                        }
                        if ($own = self::pendingFor($subject, $type, $actor)) {
                            Notification::make()->warning()->title('Use the secure approval page')->body('You have a pending request for this — decide it with a one-time code.')->send();

                            return;
                        }
                        if ($pending = self::pendingFor($subject, $type)) {
                            app(ApprovalService::class)->decide($pending, $actor, $decision, $comment, null, [], $data['reason']);
                        } else {
                            $old = ['status' => ($subject->verification_status ?? $subject->status)?->value];
                            $apply($subject, $decision, $comment, $actor);
                            $subject->refresh();
                            Audit::log($noun === 'landlord verification' ? 'landlord.verification_decided' : 'property.verification_decided', $subject, $old,
                                ['decision' => $decision, 'status' => ($subject->verification_status ?? $subject->status)?->value, 'comment' => $comment], $data['reason'], $actor);
                        }
                        Notification::make()->success()->title('Decision recorded')->send();
                    } catch (ValidationException $e) {
                        ToolsKit::notifyInvalid($e);
                    } catch (AuthorizationException $e) {
                        Notification::make()->danger()->title('Not allowed')->body($e->getMessage())->send();
                    }
                });
        };

        $review = Action::make('reviewApproval')->label('Review & decide (secure page)')->icon('heroicon-o-shield-check')->color('primary')
            ->visible(function (Model $record) use ($subjectOf, $type, $permission): bool {
                $actor = auth()->user();
                $subject = $subjectOf($record);

                return $actor && $subject && ToolsKit::can($permission, $actor) && self::pendingFor($subject, $type, $actor) !== null;
            })
            ->url(function (Model $record) use ($subjectOf, $type): ?string {
                $a = ($s = $subjectOf($record)) ? self::pendingFor($s, $type, auth()->user()) : null;

                return $a ? route('approvals.show', $a) : null;
            });

        return [
            $review,
            $make('approve', $noun === 'landlord verification' ? 'Verify landlord' : 'Approve', 'approved', 'success', 'heroicon-o-check-circle'),
            $make('requestInfo', $noun === 'landlord verification' ? 'Request landlord info' : 'Request info', 'info_requested', 'info', 'heroicon-o-question-mark-circle'),
            $make('reject', $noun === 'landlord verification' ? 'Reject landlord' : 'Reject', 'rejected', 'danger', 'heroicon-o-x-circle'),
        ];
    }
}
