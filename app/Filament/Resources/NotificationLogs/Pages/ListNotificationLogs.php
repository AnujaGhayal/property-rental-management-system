<?php

namespace App\Filament\Resources\NotificationLogs\Pages;

use App\Filament\Resources\NotificationLogs\NotificationLogResource;
use App\Models\NotificationLog;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListNotificationLogs extends ListRecords
{
    protected static string $resource = NotificationLogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mark_all')->label('Mark all as read')->icon('heroicon-o-check-circle')
                ->visible(fn () => NotificationLogResource::unreadCount() > 0)
                ->action(function () {
                    NotificationLog::where('user_id', auth()->id())->where('channel', 'in_app')->whereNull('read_at')->update(['read_at' => now()]);
                    Notification::make()->success()->title('All notifications marked as read')->send();
                }),
        ];
    }
}
