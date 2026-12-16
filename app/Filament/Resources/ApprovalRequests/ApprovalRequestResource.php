<?php

namespace App\Filament\Resources\ApprovalRequests;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Filament\Resources\ApprovalRequests\Pages\ListApprovalRequests;
use App\Filament\Support\Service;
use App\Filament\Support\Viewer;
use App\Models\ApprovalRequest;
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
        return $q->where(fn ($w) => $w->where('approver_id', $u->id)->orWhere('requested_by', $u->id));
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::myPendingQuery()->count();
        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): string|array|null { return 'warning'; }

    public static function myPendingQuery(): Builder
    {
        return ApprovalRequest::query()->where('approver_id', auth()->id())->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now());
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
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('expires_at')->label('Expires')->dateTime('d M Y H:i')->sortable()
                    ->color(fn (ApprovalRequest $r) => $r->status === ApprovalStatus::Pending && $r->expires_at->isPast() ? 'danger' : null),
                TextColumn::make('delivery')->label('Notification delivery')->state(fn (ApprovalRequest $r) => $r->notifications
                    ->where('channel', '!=', 'in_app')->groupBy('channel')->map(fn ($g, $c) => strtoupper($c).': '.$g->last()->status)->values()->all() ?: ['in-app only'])
                    ->badge()->color(fn ($state) => str_contains($state, 'failed') ? 'danger' : (str_contains($state, 'sent') ? 'success' : 'gray')),
                TextColumn::make('decided_at')->label('Decided')->dateTime('d M Y H:i')->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(ApprovalType::options()),
                SelectFilter::make('status')->options(ApprovalStatus::options()),
            ])
            ->recordActions([
                Action::make('review')->label('Review & decide')->icon('heroicon-o-check-badge')->color('primary')
                    ->visible(fn (ApprovalRequest $r) => $r->approver_id === auth()->id() && $r->isPending())
                    ->url(fn (ApprovalRequest $r) => route('approvals.show', $r)),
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
                && $r->approver_id !== auth()->id() && Viewer::can('approvals.intervene'))
            ->modalHeading('Intervene on behalf of the approver')
            ->modalDescription('You are deciding in place of the named approver. The reason is stored in the audit log and shown to the parties.')
            ->schema([
                Select::make('decision')->label('Decision')->required()->options(['approved' => 'Approve', 'rejected' => 'Reject', 'info_requested' => 'Request more information'])->live(),
                Textarea::make('comment')->label('Comment to the requester')->rows(3)->maxLength(2000)
                    ->required(fn (Get $get) => in_array($get('decision'), ['rejected', 'info_requested'], true))->minLength(5),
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
}
