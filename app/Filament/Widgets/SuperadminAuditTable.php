<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Viewer;
use App\Models\AuditLog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class SuperadminAuditTable extends TableWidget
{
    protected static ?int $sort = 2;
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('superadmin'); }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Latest audit log entries')
            ->query(fn () => AuditLog::query()->with('user')->latest('id'))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y H:i'),
                TextColumn::make('user.name')->label('Who')->default('System'),
                TextColumn::make('action')->badge(),
                TextColumn::make('subject_type')->label('Subject')->formatStateUsing(fn ($state, $record) => $state ? class_basename($state).' #'.$record->subject_id : '—'),
                TextColumn::make('reason')->limit(60)->placeholder('—'),
            ])
            ->paginated([5, 10])->defaultPaginationPageOption(5);
    }
}
