<?php

namespace App\Filament\Resources\ApprovalRequests;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Filament\Resources\ApprovalRequests\Pages\ListApprovalRequests;
use App\Filament\Support\Service;
use App\Filament\Support\Viewer;
use App\Models\ApprovalRequest;
use App\Models\PropertySubmission;
use App\Models\User;
use App\Services\ApprovalService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ApprovalRequestResource extends Resource
{
    protected static ?string $model = ApprovalRequest::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;
    protected static string|\UnitEnum|null $navigationGroup = 'Approvals';
    protected static ?string $navigationLabel = 'Approvals';
    protected static ?string $modelLabel = 'approval';
    protected static ?string $slug = 'approvals';
    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        if (! $u) return $q->whereRaw('1 = 0');
        if (Viewer::can('approvals.intervene')) return $q;

        return $q->where(function (Builder $visible) use ($u): void {
            $visible->where('requested_by', $u->id)
                ->orWhere(function (Builder $assigned) use ($u): void {
                    $assigned->where('approver_id', $u->id);
                    if (! $u->isAdmin()) return;

                    $adminReviewTypes = [ApprovalType::LandlordVerification->value, ApprovalType::PropertyVerification->value, ApprovalType::PropertySubmission->value];
                    $permittedTypes = collect([ApprovalType::LandlordVerification, ApprovalType::PropertyVerification, ApprovalType::PropertySubmission])
                        ->filter(fn (ApprovalType $type) => $u->can((string) $type->reviewPermission()))
                        ->map(fn (ApprovalType $type) => $type->value)->all();

                    $assigned->where(function (Builder $allowed) use ($u, $adminReviewTypes, $permittedTypes): void {
                        $allowed->whereNotIn('type', $adminReviewTypes);
                        if ($permittedTypes !== []) $allowed->orWhereIn('type', $permittedTypes);
                        $allowed->orWhere(fn (Builder $landlordStage) => $landlordStage->where('type', ApprovalType::PropertySubmission->value)
                            ->whereDoesntHaveMorph('subject', [PropertySubmission::class], fn (Builder $subject) => $subject->whereHas('attachments', fn (Builder $attachments) => $attachments->where('collection', 'title_deed'))));
                    });
                });
        });
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::myPendingQuery()->count();
        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): string|array|null { return 'warning'; }

    public static function myPendingQuery(): Builder
    {
        return static::getEloquentQuery()->where('approver_id', auth()->id())->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['approver', 'requester', 'notifications', 'subject']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('request_message')->label('Subject')->limit(80)->wrap()->tooltip(fn ($record) => $record->request_message)
                    ->description(fn (ApprovalRequest $r) => $r->subject ? class_basename($r->subject_type).' #'.$r->subject_id : null),
                TextColumn::make('requester.name')->label('Requester')->placeholder('System'),
                TextColumn::make('approver.name')->label('Approver'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (ApprovalStatus $state, ApprovalRequest $record) => static::statusLabel($record))
                    ->color(fn (ApprovalStatus $state) => $state->getColor())->sortable(),
                TextColumn::make('expires_at')->label('Expires')->dateTime('d M Y H:i')->sortable()
                    ->color(fn (ApprovalRequest $r) => $r->status === ApprovalStatus::Pending && $r->expires_at->isPast() ? 'danger' : null),
                TextColumn::make('delivery')->label('Notification delivery')->state(fn (ApprovalRequest $r) => $r->notifications
                    ->where('channel', '!=', 'in_app')->groupBy('channel')->map(fn ($g, $c) => strtoupper($c).': '.$g->last()->status)->values()->all() ?: ['in-app only'])
                    ->badge()->color(fn ($state) => str_contains($state, 'failed') ? 'danger' : (str_contains($state, 'sent') ? 'success' : 'gray')),
                TextColumn::make('decided_at')->label('Decided')->dateTime('d M Y H:i')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(ApprovalType::options()),
                SelectFilter::make('status')->options(fn () => static::statusFilterOptions())->query(function (Builder $query, array $data) {
                    return match ($data['value'] ?? null) {
                        'pending_you' => $query->where(function (Builder $open) {
                            $open->where(function (Builder $pending) {
                                $pending->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])
                                    ->where('expires_at', '>', now())->where(function (Builder $who) {
                                        $who->where('approver_id', auth()->id());
                                        if (auth()->user()?->isStaff()) {
                                            $who->orWhere(function (Builder $adminStage) {
                                                $adminStage->where('type', ApprovalType::PropertySubmission->value)
                                                    ->whereHasMorph('subject', [PropertySubmission::class], fn ($s) => $s->whereHas('attachments', fn ($a) => $a->where('collection', 'title_deed')))
                                                    ->whereHas('approver', fn (Builder $u) => $u->whereHas('roles', fn (Builder $r) => $r->whereIn('name', ['admin', 'superadmin'])));
                                            });
                                        }
                                    });
                            });
                            if (auth()->user()?->isStaff()) {
                                $open->orWhere(fn (Builder $landlordAccepted) => $landlordAccepted->where('type', ApprovalType::PropertySubmission->value)->where('status', ApprovalStatus::Approved->value)
                                    ->whereHasMorph('subject', [PropertySubmission::class], fn ($s) => $s->where('status', \App\Enums\RequestStatus::Submitted->value)->whereColumn('approval_requests.approver_id', 'property_submissions.landlord_id')));
                            }
                        }),
                        'pending_landlord' => $query->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])->where('expires_at', '>', now())->where('approver_id', '!=', auth()->id())->whereHas('approver', fn (Builder $q) => $q->role(\App\Enums\Role::Landlord->value)),
                        'pending_admin' => $query->where(function (Builder $q) {
                            $q->where(fn (Builder $pending) => $pending->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])->where('expires_at', '>', now())->where('approver_id', '!=', auth()->id())->whereHas('approver', fn (Builder $user) => $user->role([\App\Enums\Role::Admin->value, \App\Enums\Role::Superadmin->value])))
                                ->orWhere(fn (Builder $landlordAccepted) => $landlordAccepted->where('type', ApprovalType::PropertySubmission->value)->where('status', ApprovalStatus::Approved->value)->whereHasMorph('subject', [PropertySubmission::class], fn ($s) => $s->where('status', \App\Enums\RequestStatus::Submitted->value)->whereColumn('approval_requests.approver_id', 'property_submissions.landlord_id')));
                        }),
                        'accepted' => $query->where(function (Builder $q) {
                            $q->where(function (Builder $approved) {
                                $approved->where('status', ApprovalStatus::Approved->value)->where(function (Builder $approval) {
                                    $approval->where('type', '!=', ApprovalType::PropertySubmission->value)->orWhereHasMorph('subject', [PropertySubmission::class], fn ($s) => $s->where('status', \App\Enums\RequestStatus::Accepted->value));
                                });
                            });
                            $q->orWhere(fn (Builder $cancelled) => $cancelled->where('status', ApprovalStatus::Cancelled->value)->whereExists(function ($winner) {
                                $winner->selectRaw('1')->from('approval_requests as decided_approval')
                                    ->whereColumn('decided_approval.subject_type', 'approval_requests.subject_type')
                                    ->whereColumn('decided_approval.subject_id', 'approval_requests.subject_id')
                                    ->whereColumn('decided_approval.type', 'approval_requests.type')
                                    ->where('decided_approval.status', ApprovalStatus::Approved->value);
                            }));
                        }),
                        'rejected' => $query->where(function (Builder $q) {
                            $q->where('status', ApprovalStatus::Rejected->value)->orWhereHasMorph('subject', [PropertySubmission::class], fn ($s) => $s->where('status', \App\Enums\RequestStatus::Rejected->value));
                            $q->orWhere(fn (Builder $cancelled) => $cancelled->where('status', ApprovalStatus::Cancelled->value)->whereExists(function ($winner) {
                                $winner->selectRaw('1')->from('approval_requests as decided_approval')
                                    ->whereColumn('decided_approval.subject_type', 'approval_requests.subject_type')
                                    ->whereColumn('decided_approval.subject_id', 'approval_requests.subject_id')
                                    ->whereColumn('decided_approval.type', 'approval_requests.type')
                                    ->where('decided_approval.status', ApprovalStatus::Rejected->value);
                            }));
                        }),
                        'expired' => $query->where(function (Builder $q) {
                            $q->where('status', ApprovalStatus::Expired->value)
                                ->orWhere(fn (Builder $pending) => $pending->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])->where('expires_at', '<=', now()));
                        }),
                        default => $query,
                    };
                }),
            ])
            ->recordActions([
                Action::make('review')->label('Review & decide')->icon('heroicon-o-check-badge')->color('primary')
                    ->visible(fn (ApprovalRequest $r) => ($r->approver_id === auth()->id() && $r->isPending()) || \App\Filament\Support\ApprovalActions::canReviewAdminProperty($r))
                    ->url(fn (ApprovalRequest $r) => route('approvals.show', $r)),
                \App\Filament\Support\ApprovalActions::adminPropertyReview(),
                Action::make('resend')->label('Resend notification')->icon('heroicon-o-paper-airplane')->color('gray')
                    ->visible(fn (ApprovalRequest $r) => $r->status === ApprovalStatus::Pending && auth()->user()?->can('resend', $r))
                    ->requiresConfirmation()->modalDescription('A new secure link will be sent to the approver.')
                    ->action(fn (ApprovalRequest $r) => Service::run(fn () => app(ApprovalService::class)->resend($r, auth()->user()), 'Notification re-sent')),
                static::interveneAction(),
            ])
            ->emptyStateHeading('No approvals')
            ->emptyStateDescription('Requests that need your decision, or that you started, appear here.');
    }

    public static function interveneAction(): Action
    {
        return Action::make('intervene')->label('Intervene')->icon('heroicon-o-hand-raised')->color('danger')
            ->visible(fn (ApprovalRequest $r) => $r->status === ApprovalStatus::Pending && $r->type !== ApprovalType::AgreementSigning
                && ! ($r->type === ApprovalType::PropertySubmission && $r->approver?->holdsRole(\App\Enums\Role::Landlord))
                && $r->approver_id !== auth()->id() && Viewer::can('approvals.intervene') && ! \App\Filament\Support\ApprovalActions::canReviewAdminProperty($r))
            ->modalHeading('Intervene on behalf of the approver')
            ->modalDescription('You are deciding in place of the named approver. The reason is stored in the audit log and shown to the parties.')
            ->schema([
                Select::make('decision')->label('Decision')->required()->options(['approved' => 'Approve', 'rejected' => 'Reject'])->live(),
                Textarea::make('comment')->label('Comment to the requester')->rows(3)->maxLength(2000)
                    ->required(fn (Get $get) => $get('decision') === 'rejected')->minLength(5),
                Textarea::make('reason')->label('Reason for intervening')->required()->minLength(5)->maxLength(2000)->rows(3),
            ])
            ->modalSubmitActionLabel('Record decision')
            ->action(function (ApprovalRequest $r, array $data) {
                Service::run(fn () => app(ApprovalService::class)->decide($r, auth()->user(), $data['decision'], $data['comment'] ?? null, null, [], $data['reason']), 'Decision recorded');
            });
    }

    public static function getPages(): array
    {
        return ['index' => ListApprovalRequests::route('/')];
    }

    public static function statusLabel(ApprovalRequest $approval): string
    {
        $landlordStep = $approval->type === ApprovalType::PropertySubmission
            && $approval->subject instanceof PropertySubmission
            && (int) $approval->approver_id === (int) $approval->subject->landlord_id;

        if ($approval->subject instanceof PropertySubmission && $approval->subject->status === \App\Enums\RequestStatus::Rejected) return 'Rejected';
        if ($approval->subject instanceof PropertySubmission && $approval->subject->status === \App\Enums\RequestStatus::Accepted) return 'Accepted';

        return match ($approval->status) {
            ApprovalStatus::Pending, ApprovalStatus::InfoRequested, ApprovalStatus::Counteroffered => $approval->expires_at->isPast() ? 'Expired' : ($approval->approver_id === auth()->id() || \App\Filament\Support\ApprovalActions::canReviewAdminProperty($approval) ? 'Pending from you' : ($approval->approver?->holdsRole(\App\Enums\Role::Landlord) ? 'Pending from landlord' : 'Pending from admin')),
            ApprovalStatus::Approved => $landlordStep ? (auth()->user()?->isStaff() ? 'Pending from you' : 'Pending from admin') : 'Accepted',
            ApprovalStatus::Rejected => 'Rejected',
            ApprovalStatus::Expired => 'Expired',
            ApprovalStatus::Cancelled => static::cancelledDecisionLabel($approval),
        };
    }

    public static function statusFilterOptions(): array
    {
        $pending = match (true) {
            Viewer::is('landlord') => ['pending_you' => 'Pending from you', 'pending_admin' => 'Pending from admin'],
            Viewer::is('tenant') => ['pending_landlord' => 'Pending from landlord', 'pending_admin' => 'Pending from admin'],
            Viewer::is('staff') => ['pending_you' => 'Pending from you', 'pending_landlord' => 'Pending from landlord'],
            default => ['pending_you' => 'Pending from you', 'pending_landlord' => 'Pending from landlord', 'pending_admin' => 'Pending from admin'],
        };

        return $pending + ['accepted' => 'Accepted', 'rejected' => 'Rejected', 'expired' => 'Expired'];
    }

    private static function cancelledDecisionLabel(ApprovalRequest $approval): string
    {
        $decision = ApprovalRequest::query()->where('subject_type', $approval->subject_type)->where('subject_id', $approval->subject_id)->where('type', $approval->type->value)
            ->whereIn('status', [ApprovalStatus::Approved->value, ApprovalStatus::Rejected->value])->latest('id')->value('status');

        return $decision === ApprovalStatus::Approved->value ? 'Accepted' : ($decision === ApprovalStatus::Rejected->value ? 'Rejected' : 'Expired');
    }
}
