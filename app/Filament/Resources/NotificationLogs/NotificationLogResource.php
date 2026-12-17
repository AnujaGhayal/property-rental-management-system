<?php

namespace App\Filament\Resources\NotificationLogs;

use App\Filament\Resources\NotificationLogs\Pages\ListNotificationLogs;
use App\Filament\Support\Service;
use App\Filament\Support\Viewer;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\NotificationService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class NotificationLogResource extends Resource
{
    protected static ?string $model = NotificationLog::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;
    protected static ?string $navigationLabel = 'Notifications';
    protected static ?string $modelLabel = 'notification';
    protected static ?string $slug = 'notifications';
    protected static ?string $pluralModelLabel = 'Notifications';
    protected static ?int $navigationSort = 90;

    /** Reached through the bell in the top bar, not the sidebar. */
    public static function shouldRegisterNavigation(): bool { return false; }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $n = static::unreadCount();
        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): string|array|null { return 'danger'; }

    public static function unreadCount(): int
    {
        return auth()->check() ? NotificationLog::where('user_id', auth()->id())->where('channel', 'in_app')->whereNull('read_at')->count() : 0;
    }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        return match (true) {
            ! $u => $q->whereRaw('1 = 0'),
            $u->isSuperadmin() => $q->where('type', '!=', 'otp'),
            $u->isStaff() => $q->where('user_id', $u->id)->where('type', '!=', 'otp'),
            default => $q->where('user_id', $u->id)->where('channel', 'in_app'),
        };
    }

    private static function open(NotificationLog $n)
    {
        if ($n->user_id === auth()->id() && ! $n->read_at && $n->channel === 'in_app') $n->update(['read_at' => now()]);
        return $n->url ? redirect()->to($n->url) : null;
    }

    public static function table(Table $table): Table
    {
        $isStaff = fn () => Viewer::is('staff');
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('subject')->searchable()->weight(fn (NotificationLog $n) => $n->channel === 'in_app' && ! $n->read_at ? 'bold' : null)
                    ->description(fn (NotificationLog $n) => \Illuminate\Support\Str::limit($n->body, 140))->wrap(),
                TextColumn::make('user.name')->label('Recipient')->visible(fn () => Viewer::is('superadmin')),
                TextColumn::make('channel')->badge()->formatStateUsing(fn ($state) => ['in_app' => 'In-app', 'email' => 'E-mail', 'sms' => 'SMS'][$state] ?? $state)->visible($isStaff),
                TextColumn::make('status')->label('Delivery')->badge()->color(fn ($state) => ['sent' => 'success', 'failed' => 'danger', 'queued' => 'warning'][$state] ?? 'gray')->visible($isStaff)
                    ->tooltip(fn (NotificationLog $n) => $n->error),
                TextColumn::make('read_at')->label('Read')->state(fn (NotificationLog $n) => $n->channel !== 'in_app' ? null : ($n->read_at ? 'Read' : 'Unread'))->badge()
                    ->color(fn ($state) => $state === 'Unread' ? 'warning' : 'gray')->placeholder('—'),
                TextColumn::make('created_at')->label('Received')->dateTime('d M Y H:i')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('unread')->label('Unread only')->queries(true: fn (Builder $query) => $query->where('channel', 'in_app')->whereNull('read_at'), false: fn (Builder $query) => $query, blank: fn (Builder $query) => $query)
                    ->trueLabel('Unread')->falseLabel('All')->placeholder('All'),
                SelectFilter::make('channel')->options(['in_app' => 'In-app', 'email' => 'E-mail', 'sms' => 'SMS'])->visible($isStaff),
                SelectFilter::make('status')->label('Delivery status')->options(['sent' => 'Sent', 'failed' => 'Failed', 'queued' => 'Queued'])->visible($isStaff),
                SelectFilter::make('user_id')->label('User')->visible(fn () => Viewer::is('superadmin'))->searchable()
                    ->getSearchResultsUsing(fn (string $search) => User::where('name', 'like', "%$search%")->orWhere('email', 'like', "%$search%")->limit(30)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => User::find($value)?->name),
            ])
            ->recordActions([
                Action::make('open')->label('Open')->icon('heroicon-o-arrow-top-right-on-square')->visible(fn (NotificationLog $n) => (bool) $n->url && $n->channel === 'in_app')
                    ->action(fn (NotificationLog $n) => static::open($n)),
                Action::make('read')->label('Mark as read')->icon('heroicon-o-check')->color('gray')
                    ->visible(fn (NotificationLog $n) => $n->channel === 'in_app' && ! $n->read_at && $n->user_id === auth()->id())
                    ->action(fn (NotificationLog $n) => $n->update(['read_at' => now()])),
                Action::make('resend')->label('Resend')->icon('heroicon-o-paper-airplane')->color('warning')
                    ->visible(fn (NotificationLog $n) => Viewer::is('staff') && $n->status === 'failed' && in_array($n->channel, ['email', 'sms'], true) && $n->type !== 'otp')
                    ->requiresConfirmation()->modalDescription('Try delivering this message again.')
                    ->action(function (NotificationLog $n) {
                        $log = app(NotificationService::class)->send($n);
                        $log->status === 'sent'
                            ? \Filament\Notifications\Notification::make()->success()->title('Message delivered')->send()
                            : \Filament\Notifications\Notification::make()->danger()->title('Delivery failed again')->body((string) $log->error)->send();
                    }),
            ])
            ->emptyStateHeading('You have no notifications');
    }

    public static function getPages(): array
    {
        return ['index' => ListNotificationLogs::route('/')];
    }
}
