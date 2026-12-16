<?php

namespace App\Filament\RelationManagers;

use App\Filament\Support\ToolsKit;
use App\Models\Property;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/** Read-only change history (audit log entries) of a record that uses the Auditable trait. */
class AuditHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'auditLogs';

    protected static ?string $title = 'History';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $u = auth()->user();
        if (! $u) return false;
        if (ToolsKit::can('audit.view') || ToolsKit::can('properties.manage')) return true;

        return $ownerRecord instanceof Property && $u->isLandlord() && $ownerRecord->owner_id === $u->id;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $show = fn (?array $v) => new HtmlString($v ? '<pre class="text-xs whitespace-pre-wrap">'.e(json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre>' : '—');

        return $table
            ->recordTitleAttribute('action')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('user.name')->label('By')->placeholder('System'),
                TextColumn::make('reason')->placeholder('—')->wrap()->limit(80),
                TextColumn::make('old_values')->label('Before')->html()->formatStateUsing($show)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('new_values')->label('After')->html()->formatStateUsing($show)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->paginated([10, 25]);
    }
}
