<?php

namespace App\Filament\Resources\AuditLogs;

use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogs\Pages\ViewAuditLog;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 30;

    protected static ?string $modelLabel = 'audit log entry';

    protected static ?string $pluralModelLabel = 'audit log';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user');
    }

    private static function json(?array $v): HtmlString
    {
        return new HtmlString($v ? '<pre class="text-xs whitespace-pre-wrap break-all">'.e(json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre>' : '<span class="text-gray-500">—</span>');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Entry')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('created_at')->label('When')->dateTime('d M Y H:i:s'),
                TextEntry::make('action')->badge(),
                TextEntry::make('user.name')->label('By')->placeholder('System'),
                TextEntry::make('subject_type')->label('Subject')->formatStateUsing(fn ($state, AuditLog $r) => $state ? class_basename($state).' #'.$r->subject_id : '—'),
                TextEntry::make('ip_address')->label('IP address')->placeholder('—'),
                TextEntry::make('user_agent')->label('User agent')->placeholder('—'),
                TextEntry::make('reason')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Changes')->columns(['default' => 1, 'md' => 2])->schema([
                TextEntry::make('old_values')->label('Old values')->state(fn (AuditLog $r) => static::json($r->old_values))->html(),
                TextEntry::make('new_values')->label('New values')->state(fn (AuditLog $r) => static::json($r->new_values))->html(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('user.name')->label('By')->placeholder('System')->searchable(),
                TextColumn::make('subject_type')->label('Subject')->formatStateUsing(fn ($state, AuditLog $r) => $state ? class_basename($state).' #'.$r->subject_id : '—'),
                TextColumn::make('reason')->limit(60)->placeholder('—')->toggleable(),
                TextColumn::make('ip_address')->label('IP')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')->searchable()->options(fn () => AuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
                SelectFilter::make('user_id')->label('User')->searchable()
                    ->options(fn () => User::whereIn('id', AuditLog::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('subject_type')->label('Subject type')
                    ->options(fn () => AuditLog::query()->whereNotNull('subject_type')->distinct()->pluck('subject_type')->mapWithKeys(fn ($t) => [$t => class_basename($t)])->all()),
                Filter::make('created')->label('Date range')->schema([
                    DatePicker::make('from')->label('From')->native(false),
                    DatePicker::make('until')->label('Until')->native(false),
                ])->columns(2)->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                    ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditLogs::route('/'),
            'view' => ViewAuditLog::route('/{record}'),
        ];
    }
}
